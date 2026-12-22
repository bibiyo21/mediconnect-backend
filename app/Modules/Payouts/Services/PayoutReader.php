<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Reads of payouts, narrowed to what the caller may see. A payout outside that scope does not exist for the caller (404). */
final class PayoutReader
{
    public function __construct(private readonly PayoutScope $scope) {}

    /** @return LengthAwarePaginator<int, DoctorPayout> */
    public function list(User $user, ?string $status, ?string $doctorProfileId, int $perPage): LengthAwarePaginator
    {
        $query = DoctorPayout::query();
        if (! $this->scope->isGlobal($user, 'payouts.view')) {
            $own = $this->scope->doctorId($user, 'payouts.view');
            abort_if($own === null, 403, 'You cannot view payouts.');
            $query->where('doctor_profile_id', $own);
        } elseif ($doctorProfileId !== null) {
            $query->where('doctor_profile_id', $doctorProfileId);
        }
        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    /** @return LengthAwarePaginator<int, DoctorPayout> one doctor's payouts, newest first */
    public function forDoctor(string $doctorProfileId, ?string $status, int $perPage): LengthAwarePaginator
    {
        return DoctorPayout::query()->where('doctor_profile_id', $doctorProfileId)
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    public function find(User $user, string $id): DoctorPayout
    {
        $payout = DoctorPayout::query()->find($id);
        abort_if($payout === null || ! Gate::forUser($user)->allows('view', $payout), 404, 'Payout not found.');

        return $payout;
    }

    /**
     * @param  iterable<DoctorPayout>  $payouts
     * @return array<string, PayoutAccount>
     */
    public function accountsFor(iterable $payouts): array
    {
        $ids = [];
        foreach ($payouts as $payout) {
            $ids[] = $payout->payout_account_id;
        }

        return PayoutAccount::query()->whereIn('id', array_values(array_unique($ids)))->get()->keyBy('id')->all();
    }

    /**
     * @param  iterable<DoctorPayout>  $payouts
     * @return array<string, array{name: string, user_id: string}> doctor profile id => display name and account
     */
    public function doctors(iterable $payouts): array
    {
        $ids = [];
        foreach ($payouts as $payout) {
            $ids[] = $payout->doctor_profile_id;
        }
        $rows = [];
        foreach (DB::table('doctor_profiles')->whereIn('id', array_values(array_unique($ids)))->get(['id', 'display_name', 'user_id']) as $row) {
            $rows[(string) $row->id] = ['name' => (string) $row->display_name, 'user_id' => (string) $row->user_id];
        }

        return $rows;
    }
}
