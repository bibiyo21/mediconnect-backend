<?php

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Discovery\Jobs\IndexDoctorSearchDocument;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('asks for verified acceptance only when the doctor search is filtered by HMO', function () {
    seed_roles();
    $hmo = hmo_org();
    [$doctor] = verified_doctor('0123456', 'ACTIVE');

    expect(app(HmoEligibility::class)->doctorsAccepting($hmo, '2027-03-03'))->toBe([]);
    $this->getJson("/api/v1/search/doctors?hmo_id={$hmo}")->assertOk()->assertJsonPath('data', []);
    $this->getJson('/api/v1/search/doctors?hmo_id=nope')->assertStatus(422);
});

it('finds only the doctor whose acceptance is verified', function () {
    seed_roles();
    $this->seed(SpecialtySeeder::class);
    $location = directory_clinic();
    $accepts = directory_doctor('ACTIVE', 'Dr. Ana Santos', $location);
    $claims = directory_doctor('ACTIVE', 'Dr. Ben Reyes', $location);
    $hmo = hmo_org();
    $by = account(Role::Admin)->id;
    foreach ([[$accepts->id, 'VERIFIED'], [$claims->id, 'SELF_REPORTED']] as [$doctor, $status]) {
        DB::table('hmo_doctor_acceptance')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $doctor, 'hmo_id' => $hmo, 'clinic_location_id' => $location->id,
            'consultation_type' => 'IN_PERSON', 'effective_from' => '2020-01-01', 'verification_status' => $status, 'created_by' => $by,
            'verified_by' => $status === 'VERIFIED' ? $by : null, 'verified_at' => $status === 'VERIFIED' ? now() : null]);
    }
    IndexDoctorSearchDocument::dispatchSync($accepts->id);
    IndexDoctorSearchDocument::dispatchSync($claims->id);

    $response = $this->getJson("/api/v1/search/doctors?hmo_id={$hmo}")->assertOk();

    expect($response->json('meta.degraded'))->toBeFalse()->and(array_column($response->json('data'), 'doctor_id'))->toBe([$accepts->id])
        ->and(app(HmoEligibility::class)->doctorsAccepting($hmo, now('Asia/Manila')->toDateString()))->toBe([$accepts->id]);
});
