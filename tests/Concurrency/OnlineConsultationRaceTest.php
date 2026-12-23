<?php

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Consultations\DTOs\AppointmentVisit;
use App\Modules\Consultations\Models\Consultation;
use App\Modules\Consultations\Services\ConsultationLifecycle;
use App\Modules\Users\Models\User;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Increment 8-2: forked processes on committed data, one online appointment. Whatever the order, the appointment is completed at most once
 * (that row starts the doctor's payout wait) and the appointment and its consultation never disagree.
 */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    $this->seed(SpecialtySeeder::class);
    fake_messages();
    pin_walkin_clock();
    $this->w = walkin_world();
    $this->doctorUser = User::query()->findOrFail($this->w['doctor']->user_id);
    // The online lifecycle reads the real clock. Already started by it, so an end is allowed.
    $this->startsAt = CarbonImmutable::now('UTC')->subMinutes(5);
    wi_appointment($this->w, $this->startsAt, $this->startsAt->addMinutes(20), location: null);
    $row = DB::table('appointments')->first();
    DB::transaction(fn () => app(AppointmentConsultations::class)->confirmed(new AppointmentVisit($row->id, $row->doctor_profile_id, $row->patient_profile_id, 'ONLINE', $this->startsAt, $this->startsAt->addMinutes(20))));
    $this->appointment = (string) $row->id;
    $this->consultation = (string) DB::table('consultations')->value('id');
});

afterEach(fn () => fresh_test_database());

function oc_move(string $action): Closure
{
    [$id, $doctor] = [test()->consultation, test()->doctorUser];

    return function () use ($action, $id, $doctor) {
        try {
            return app(ConsultationLifecycle::class)->{$action}($doctor, Consultation::query()->findOrFail($id))->status->value;
        } catch (Throwable $e) {
            return $e instanceof DomainException ? $e::class.' '.$e->reasonCode() : $e::class;
        }
    };
}

function oc_state(): array
{
    return [(string) DB::table('appointments')->value('status'), (string) DB::table('consultations')->value('status'),
        DB::table('appointment_status_history')->where('to_status', 'COMPLETED')->count()];
}

it('starts once when two starts race', function () {
    $results = wi_race([oc_move('start'), oc_move('start')]);

    expect(array_column($results, 'ok'))->toBe(['IN_PROGRESS', 'IN_PROGRESS'])->and(oc_state())->toBe(['IN_PROGRESS', 'IN_PROGRESS', 0])
        ->and(DB::table('audit_logs')->where('action', 'consultations.started')->count())->toBe(1);
});

it('completes the appointment once when two ends race', function () {
    expect(oc_move('start')())->toBe('IN_PROGRESS');

    $results = wi_race([oc_move('end'), oc_move('end')]);

    expect(array_column($results, 'ok'))->toBe(['COMPLETED', 'COMPLETED'])->and(oc_state())->toBe(['COMPLETED', 'COMPLETED', 1]);
});

it('keeps both records together when an interrupt races an end', function () {
    expect(oc_move('start')())->toBe('IN_PROGRESS');

    wi_race([oc_move('end'), oc_move('interrupt')]);

    expect(oc_state())->toBe(['COMPLETED', 'COMPLETED', 1]);
});

it('lets either a cancel or a start win, never both', function () {
    [$id, $doctor] = [$this->appointment, $this->doctorUser];
    $cancel = function () use ($id, $doctor) {
        try {
            return app(AppointmentActions::class)->cancel($id, $doctor, CancellationReason::DoctorUnavailable)->status;
        } catch (Throwable $e) {
            return $e::class;
        }
    };

    $results = wi_race([$cancel, oc_move('start')]);

    [$appointment, $consultation] = oc_state();
    expect([$appointment, $consultation])->toBeIn([['CANCELLED', 'CANCELLED'], ['IN_PROGRESS', 'IN_PROGRESS']])
        ->and(array_column($results, 'error'))->toBe([]);
});
