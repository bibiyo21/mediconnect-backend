<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Payments\Http\Requests\DecideRefundRequest;
use App\Modules\Payments\Http\Requests\ListRefundsRequest;
use App\Modules\Payments\Http\Resources\RefundResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\RefundDecisions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use LogicException;

/** Refunds waiting for a person, for holders of `refunds.approve` (global scope in the matrix). */
final class AdminRefundsController
{
    public function __construct(private readonly RefundDecisions $decisions, private readonly PayableAppointments $appointments) {}

    /** List refunds of one status (default REQUESTED), oldest first. */
    public function index(ListRefundsRequest $request): JsonResponse
    {
        $page = Refund::query()->where('status', (string) ($request->validated('status') ?? 'REQUESTED'))
            ->orderBy('created_at')->orderBy('id')->paginate((int) ($request->validated('per_page') ?? 25));
        $payments = Payment::query()->whereIn('id', array_map(fn (Refund $r) => $r->payment_id, $page->items()))->get()->keyBy('id');
        $user = $this->user($request);
        $facts = $this->appointments->cancellationFacts(array_values($payments->map(fn (Payment $p) => $p->payable_id)->all()));

        return ApiResponse::success(
            RefundResource::collection(array_map(fn (Refund $r) => $this->view($r, $payments->get($r->payment_id) ?? throw new LogicException('A refund always has its payment.'), $user, $facts), $page->items())),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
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

    private function respond(Refund $refund, DecideRefundRequest $request): JsonResponse
    {
        $refund->refresh();

        $payment = Payment::query()->findOrFail($refund->payment_id);

        return ApiResponse::success(new RefundResource($this->view($refund, $payment, $this->user($request), $this->appointments->cancellationFacts([$payment->payable_id]))));
    }

    /**
     * @param  array<string, CancellationFacts>  $facts
     * @return array{refund: Refund, payment: Payment, appointment_id: string, cancellation: CancellationFacts|null, refund_percent: int|null, can_decide: bool}
     */
    private function view(Refund $refund, Payment $payment, User $user, array $facts): array
    {
        $cancellation = $facts[$payment->payable_id] ?? null;

        return [
            'refund' => $refund,
            'payment' => $payment,
            'appointment_id' => $payment->payable_id,
            'cancellation' => $cancellation,
            // Only a doctor cancellation is refunded by a percentage of the captured money; a patient's is full or nothing.
            'refund_percent' => $refund->reason_code === 'DOCTOR_CANCELLATION' ? $cancellation?->doctorCancelRefundPercent : null,
            'can_decide' => $refund->status === 'REQUESTED' && $refund->decidable()
                && ! $this->decisions->conflicted($refund, $payment, $user),
        ];
    }

    private function user(ListRefundsRequest|DecideRefundRequest $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
