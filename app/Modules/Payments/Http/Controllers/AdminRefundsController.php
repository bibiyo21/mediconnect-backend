<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Payments\Http\Requests\DecideRefundRequest;
use App\Modules\Payments\Http\Requests\ListRefundsRequest;
use App\Modules\Payments\Http\Requests\RequestRefundActionRequest;
use App\Modules\Payments\Http\Resources\RefundResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\FinanceActions;
use App\Modules\Payments\Services\RefundDecisions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Refunds waiting for a person, for holders of `refunds.approve` (global scope in the matrix). */
final class AdminRefundsController
{
    public function __construct(private readonly RefundDecisions $decisions, private readonly PayableAppointments $appointments, private readonly FinanceActions $actions) {}

    /**
     * List refunds of one status (default REQUESTED), oldest first, or with `needs_review` those waiting for a look. `meta.needs_review_count`
     * counts all of them. `outside_books` lists those that explain a difference to the provider's statement, handled or not (D-10g).
     */
    public function index(ListRefundsRequest $request): JsonResponse
    {
        $review = $request->boolean('needs_review');
        $outside = $request->boolean('outside_books');
        $status = $request->validated('status') ?? ($review || $outside ? null : 'REQUESTED');
        $page = Refund::query()->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($outside, fn (Builder $q) => $q->where(fn (Builder $o) => $o->whereNotNull('handled_outside_at')->orWhere('review_reason', Refund::RETURNED_TWICE)
                ->orWhere(fn (Builder $z) => $z->where('amount', 0)->whereNotNull('reported_amount'))))
            ->when($review, fn (Builder $q) => $q->whereNotNull('needs_review_at')->orderBy('needs_review_at'))
            ->orderBy('created_at')->orderBy('id')->paginate((int) ($request->validated('per_page') ?? 25));
        $payments = Payment::query()->whereIn('id', array_map(fn (Refund $r) => $r->payment_id, $page->items()))->get()->keyBy('id');
        $user = $this->user($request);
        $appointmentIds = array_values($payments->map(fn (Payment $p) => $p->payable_id)->all());
        $facts = $this->appointments->cancellationFacts($appointmentIds);
        $waivers = $this->appointments->feeWaivers($appointmentIds);

        $asked = $this->asked(array_values(array_map(fn (Refund $r) => $r->id, $page->items())));
        $rows = array_values(array_map(fn (Refund $r) => [$r, $payments->get($r->payment_id) ?? throw new LogicException('A refund always has its payment.')], $page->items()));
        $conflicted = $this->decisions->conflictedEach($rows, $user);

        return ApiResponse::success(
            RefundResource::collection(array_map(fn (array $row) => $this->view($row[0], $row[1], $user, $facts, $waivers, $asked[$row[0]->id] ?? [], $conflicted[$row[0]->id]), $rows)),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'needs_review_count' => Refund::query()->whereNotNull('needs_review_at')->count()],
        );
    }

    /**
     * Approve a refund.
     *
     * A cancellation refund, or money set aside for Finance (`system_note` `AMOUNT_MISMATCH` or `DUPLICATE_PAYMENT`), which returns the
     * full `amount` received. Needs a fresh step-up, a `reason` and an `Idempotency-Key`. Not for your own cancellation or money, or an
     * appointment you or your clinic provide. The refund is then sent to the payment provider; it is `SUCCEEDED` only when the provider
     * says so. A wrong-amount payment stays `under_review` until then.
     */
    public function approve(DecideRefundRequest $request, string $refundId): JsonResponse
    {
        return $this->respond($this->decisions->approve($refundId, $this->user($request), (string) $request->validated('reason')), $request);
    }

    /**
     * Reject a refund.
     *
     * For a cancellation refund this is final: no money moves. Money set aside (`system_note` not null) must go back in full, so it
     * cannot be dismissed: the reason is recorded, `needs_review_at` is set and it stays `REQUESTED`. Same conditions as approving.
     */
    public function reject(DecideRefundRequest $request, string $refundId): JsonResponse
    {
        return $this->respond($this->decisions->reject($refundId, $this->user($request), (string) $request->validated('reason')), $request);
    }

    /**
     * Ask for a two-person action.
     *
     * `CLOSE` an entry without a usable amount (`amount` 0) after checking with the provider; `RESEND` a return the provider
     * refused (`status` `FAILED`: set aside, cancellation or system refund); `MANUAL_RETURN` to record that it went back another way, with `method`, `reference`, `returned_on`
     * and `proof`; `HANDLED_OUTSIDE` for a refund flagged `RETURNED_TWICE` (not while a return is still on its way) or
     * `REPORTED_AFTER_HANDLED`, or an entry, open or closed, whose named amount cannot be booked, with the outside `reference` and `returned_on`
     * (nothing is posted and no money is sent; the patient of an open entry is told once that the check is complete). Nothing happens until a different person approves. Needs a fresh step-up and an `Idempotency-Key`. 409 `reason_code`:
     * `not_applicable`, `action_pending`, `amount_received`, `amount_reported`, `provider_has_refund`, `payment_not_refundable`, or
     * `doctor_already_paid` (a `MANUAL_RETURN` of a cancellation refund whose money may be in a payout).
     *
     * @throws NotFoundHttpException
     */
    public function requestAction(RequestRefundActionRequest $request, string $refundId): JsonResponse
    {
        /** @var array{action: string, reason: string, method?: string, reference?: string, returned_on?: string} $data */
        $data = $request->safe()->except('proof');

        return $this->respond($this->actions->request($refundId, $this->user($request), $data, $request->file('proof')), $request);
    }

    /**
     * Approve a two-person action.
     *
     * Not your own request. A manual return needs its proof `CLEAN`. The provider is asked again first. Needs a fresh step-up, a
     * `reason` and an `Idempotency-Key`. 409 `reason_code`: `already_decided`, `proof_not_available`, `not_applicable`,
     * `amount_received`, `amount_reported`, `amount_changed` (the provider names another amount than when a `HANDLED_OUTSIDE` request was made:
     * reject it and ask again), `provider_has_refund`, `payment_not_refundable` or `requester_not_eligible` (the maker was
     * suspended, lost the permission or got a part in the money: reject the request and ask again) or `new_return` (another return appeared
     * since a `HANDLED_OUTSIDE` request: reject it and ask again) or
     * `doctor_already_paid` (a `MANUAL_RETURN` of a cancellation refund whose money may be in a payout).
     *
     * @throws NotFoundHttpException
     */
    public function approveAction(DecideRefundRequest $request, string $refundId, string $actionId): JsonResponse
    {
        return $this->respond($this->actions->approve($refundId, $actionId, $this->user($request), (string) $request->validated('reason')), $request);
    }

    /**
     * Turn down a two-person action, or take back your own.
     *
     * @throws NotFoundHttpException
     */
    public function rejectAction(DecideRefundRequest $request, string $refundId, string $actionId): JsonResponse
    {
        return $this->respond($this->actions->reject($refundId, $actionId, $this->user($request), (string) $request->validated('reason')), $request);
    }

    /**
     * Download the proof of a manual return.
     *
     * Only after it passed the malware scan, and not for someone with a part in the booking or the money. Audited.
     *
     * @throws NotFoundHttpException
     */
    public function proof(Request $request, string $refundId, string $actionId): Response
    {
        /** @var User $user */
        $user = $request->user();
        $file = $this->actions->proof($refundId, $actionId, $user);

        return response($file['contents'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param  list<string>  $refundIds
     * @return array<string, list<\stdClass>>
     */
    private function asked(array $refundIds): array
    {
        $rows = [];
        foreach (DB::table('refund_actions')->whereIn('refund_id', $refundIds)->orderBy('created_at')->orderBy('id')->get() as $row) {
            $rows[(string) $row->refund_id][] = $row;
        }

        return $rows;
    }

    private function respond(Refund $refund, DecideRefundRequest|RequestRefundActionRequest $request): JsonResponse
    {
        $refund->refresh();

        $payment = Payment::query()->findOrFail($refund->payment_id);

        return ApiResponse::success(new RefundResource($this->view($refund, $payment, $this->user($request), $this->appointments->cancellationFacts([$payment->payable_id]), $this->appointments->feeWaivers([$payment->payable_id]), $this->asked([$refund->id])[$refund->id] ?? [], $this->decisions->conflicted($refund, $payment, $this->user($request)))));
    }

    /**
     * @param  array<string, CancellationFacts>  $facts
     * @param  array<string, array{source: string, reason_code: string, amount_waived: int}>  $waivers
     * @param  list<\stdClass>  $asked
     * @return array{refund: Refund, payment: Payment, appointment_id: string, cancellation: CancellationFacts|null, fee_waiver: array{source: string, reason_code: string, amount_waived: int}|null, refund_percent: int|null, can_decide: bool, actions: list<\stdClass>, available_actions: list<string>, user_id: string, conflicted: bool}
     */
    private function view(Refund $refund, Payment $payment, User $user, array $facts, array $waivers, array $asked, bool $conflicted): array
    {
        $cancellation = $facts[$payment->payable_id] ?? null;
        $waiting = array_filter($asked, fn (\stdClass $a) => $a->status === 'PENDING') !== [];

        return [
            'refund' => $refund,
            'payment' => $payment,
            'appointment_id' => $payment->payable_id,
            'cancellation' => $cancellation,
            'fee_waiver' => $waivers[$payment->payable_id] ?? null,
            // Only a doctor cancellation has a percentage; a patient's cancel or missed visit returns what the accepted terms leave.
            'refund_percent' => $refund->reason_code === 'DOCTOR_CANCELLATION' ? $cancellation?->doctorCancelRefundPercent : null,
            'can_decide' => $refund->status === 'REQUESTED' && $refund->decidable() && ! $conflicted,
            'actions' => $asked,
            'available_actions' => $conflicted || $waiting ? [] : FinanceActions::possible($refund),
            'user_id' => $user->id,
            'conflicted' => $conflicted,
        ];
    }

    private function user(ListRefundsRequest|DecideRefundRequest|RequestRefundActionRequest $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
