<?php

/* The contract of the hold terms: money is integer centavos and lists are typed, as on the other money resources. */

it('types the hold terms as integers, a boolean and a typed list of ways to pay', function () {
    $doc = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);
    $terms = $doc['components']['schemas']['HoldTermsResource']['properties'];
    $money = fn (array $schema) => [$schema['properties']['amount']['type'] ?? null, $schema['properties']['currency']['type'] ?? null];

    foreach (['consultation_fee', 'reservation_fee', 'total_due'] as $name) {
        expect($money($terms[$name]))->toBe(['integer', 'string'], $name);
    }
    $option = $terms['payment_options']['items'];
    expect($terms['reservation_fee_deductible']['type'])->toBe('boolean')
        ->and($terms['payment_options']['type'])->toBe('array')
        ->and($option['properties']['choice']['enum'])->toBe(['CLINIC', 'RESERVATION_FEE', 'FULL_ONLINE'])
        ->and($money($option['properties']['online_due']))->toBe(['integer', 'string'])
        ->and($money($option['properties']['at_clinic_due']))->toBe(['integer', 'string'])
        ->and($terms['approval_mode']['enum'])->toBe(['AUTO', 'MANUAL'])
        ->and($terms['cancellation']['properties']['free_cancellation_hours']['type'])->toBe('integer');
});

it('says that the total of an HMO visit is not money the patient owes', function () {
    $doc = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);

    expect($doc['components']['schemas']['HoldTermsResource']['properties']['total_due']['description'] ?? '')->toContain('HMO')->toContain('not money the patient owes');
});
