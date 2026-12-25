<?php

namespace App\Modules\Appointments\Contracts;

/** Answered by Payments: the money of a booking it holds for the visit. */
interface OnlinePayments
{
    /**
     * Money captured for the visit and not returned, in minor units. Money set aside to go back (late, wrong amount, second charge) is not
     * counted. One query for the whole page.
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, int> by appointment id; an appointment holding nothing is absent
     */
    public function held(array $appointmentIds): array;
}
