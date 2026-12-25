<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\OnlinePayments;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Held for the visit means captured and credited to the doctor, less what has been returned. */
final class HeldOnlinePayments implements OnlinePayments
{
    public function held(array $appointmentIds): array
    {
        $held = DB::table('payments as p')->where('p.payable_type', 'APPOINTMENT')->whereIn('p.payable_id', $appointmentIds)
            ->whereExists(fn (Builder $q) => $q->from('payment_transactions as t')->join('financial_ledger as l', 'l.payment_transaction_id', '=', 't.id')
                ->whereColumn('t.payment_id', 'p.id')->where('t.transaction_type', 'PAYMENT_CAPTURE')->where('l.account_type', 'DOCTOR_PAYABLE')->where('l.direction', 'C'))
            ->groupBy('p.payable_id')->selectRaw('p.payable_id, sum(p.amount - p.refunded_amount)::bigint AS held')->pluck('held', 'payable_id');

        return array_map('intval', $held->all());
    }
}
