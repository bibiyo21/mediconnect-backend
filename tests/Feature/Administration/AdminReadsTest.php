<?php

use App\Modules\Rbac\Enums\Role;
use App\Shared\Contracts\MalwareScanner;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMalwareScanner;

/* T8: the six admin reads that no test called successfully: each answers the right role with its own record and refuses the others. */

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    Storage::fake((string) config('mediconnect.credentials.disk'));
    app()->instance(MalwareScanner::class, new FakeMalwareScanner);
});

it('answers the six admin reads for an administrator only', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$admin, $headers] = admin_session();
    [, $medical] = admin_session(Role::MedicalAdmin);
    [, $patient] = hmo_patient();
    [, $doctor] = verified_doctor(status: 'ACTIVE');

    $hmo = hmo_org('Bituin Health Plans');
    $other = hmo_org('Tala Care');
    $plan = hmo_call('POST', "admin/hmos/{$hmo}/plans", $headers, ['plan_name' => 'Gold'])->assertStatus(201)->json('data.id');
    hmo_call('POST', "admin/hmos/{$other}/plans", $headers, ['plan_name' => 'Silver'])->assertStatus(201);
    app('auth')->forgetGuards();
    $batch = $this->post('/api/v1/admin/hmos/imports', ['file' => UploadedFile::fake()->createWithContent('register.csv', "legal_name,trade_name,certificate_of_authority_no\nSinag Inc,,\n"), 'publication_date' => '2026-10-31'], [...$headers, 'Accept' => 'application/json'])->assertCreated()->json('data.id');
    $accreditation = hmo_call('POST', "clinics/{$clinic}/locations/{$location}/hmo-accreditations", $manager, ['hmo_id' => $hmo, 'effective_from' => now('Asia/Manila')->toDateString()])->assertStatus(201)->json('data.id');

    hmo_call('GET', 'admin/hmos', $headers)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonFragment(['id' => $hmo]);
    hmo_call('GET', "admin/hmos/{$hmo}/plans", $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $plan);
    hmo_call('GET', 'admin/hmos/imports', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $batch);
    hmo_call('GET', "admin/hmos/imports/{$batch}", $headers)->assertOk()->assertJsonPath('data.id', $batch);
    hmo_call('GET', "admin/hmo-reviews/accreditations/{$accreditation}", $headers)->assertOk()->assertJsonPath('data.id', $accreditation);
    hmo_call('GET', "admin/users/{$admin->id}", $headers)->assertOk()->assertJsonPath('data.id', $admin->id);

    $reads = ['admin/hmos', "admin/hmos/{$hmo}/plans", 'admin/hmos/imports', "admin/hmos/imports/{$batch}", "admin/hmo-reviews/accreditations/{$accreditation}", "admin/users/{$admin->id}"];
    // The medical administrator may read users (matrix: users.view), but nothing of the HMO directory.
    hmo_call('GET', "admin/users/{$admin->id}", $medical)->assertOk();
    foreach ($reads as $read) {
        // A clinic manager holds users.view in the matrix only for their own staff list; AdminUsersScopeTest asserts the refusal here.
        $others = str_starts_with($read, 'admin/users') ? [$doctor, $patient] : [$medical, $manager, $doctor, $patient];
        foreach ($others as $who) {
            hmo_call('GET', $read, $who)->assertForbidden();
        }
        hmo_call('GET', $read, [])->assertUnauthorized();
    }
});
