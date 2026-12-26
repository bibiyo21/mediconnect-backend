<?php

use App\Shared\Http\ApiResponse;

/*
 * The five kinds of wrong types the client mocks found in the published contract (docs/recaps/phase-7/increment-debt-12.md, "Contract
 * gaps"). Only the types were wrong: no answer changed. OpenApiContractTest keeps the committed file equal to what the code exports.
 */

/** @return array<string, mixed> */
function published_contract(): array
{
    return json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);
}

/** @return array<string, mixed> the schema of `data` in one success answer */
function published_data(string $path, string $method, int $status = 200): array
{
    return published_contract()['paths'][$path][$method]['responses'][$status]['content']['application/json']['schema']['properties']['data'];
}

/** @return array<string, array<string, mixed>> the `data` of every success answer, by "METHOD path status" */
function every_published_data(): array
{
    $all = [];
    foreach (published_contract()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            foreach ($operation['responses'] ?? [] as $status => $response) {
                $data = $response['content']['application/json']['schema']['properties']['data'] ?? null;
                if (str_starts_with((string) $status, '2') && $data !== null) {
                    $all[strtoupper($method)." {$path} {$status}"] = $data;
                }
            }
        }
    }

    return $all;
}

it('publishes an answer with no data as an empty object, and sends the same bytes as before', function () {
    expect(array_keys(array_filter(every_published_data(), fn (array $data) => ($data['type'] ?? null) === 'string')))->toBe([]);
    expect(published_data('/auth/logout', 'post')['type'])->toBe('object')
        ->and(published_data('/doctors/me/services/{serviceId}', 'delete')['type'])->toBe('object')
        ->and(ApiResponse::done('Signed out.')->getContent())->toBe(ApiResponse::success(message: 'Signed out.')->getContent())
        ->and(ApiResponse::done()->getContent())->toBe(ApiResponse::success()->getContent());
});

it('publishes lists, objects and booleans that were typed as strings with their real types', function () {
    $schemas = published_contract()['components']['schemas'];

    expect(published_data('/clinics/{clinicId}/doctors', 'get')['type'])->toBe('array')
        ->and(published_data('/clinics/{clinicId}/doctors', 'get')['items']['properties']['location_ids']['type'])->toBe('array')
        ->and(published_data('/doctors/{doctorId}/schedules', 'get')['type'])->toBe('array')
        ->and(published_data('/admin/users/{userId}/mfa-reset', 'post')['$ref'])->toBe('#/components/schemas/StaffMfaResetResource')
        ->and(published_data('/admin/users/{userId}/mfa-reset', 'post', 202)['$ref'])->toBe('#/components/schemas/StaffMfaResetResource')
        ->and($schemas['AdminHmoSubmissionResource']['properties']['candidates']['type'])->toBe('array')
        ->and($schemas['AdminHmoSubmissionResource']['properties']['candidates']['items']['properties']['hmo_id']['type'])->toBe('string')
        ->and($schemas['AdminHmoResource']['properties']['is_active']['type'])->toBe('boolean');
});

it('says what every listed item is', function () {
    expect(array_keys(array_filter(every_published_data(), fn (array $data) => ($data['type'] ?? null) === 'array' && ($data['items'] ?? null) === [])))->toBe([]);
    expect(published_data('/admin/search/zero-results', 'get')['items']['properties']['occurrences']['type'])->toBe('integer')
        ->and(published_data('/hmos', 'get')['items']['required'])->toContain('id', 'name')
        ->and(published_data('/schedules/{scheduleId}', 'delete')['properties']['affected_appointments']['items']['type'])->toBe('string')
        ->and(published_data('/schedule-exceptions', 'post', 201)['properties']['affected_appointments']['items']['type'])->toBe('string');
});

it('says which values can be null', function () {
    $schemas = published_contract()['components']['schemas'];
    $type = fn (string $resource, string $field) => $schemas[$resource]['properties'][$field]['type'] ?? null;
    $nullable = ['string', 'null'];

    foreach (['MembershipResource' => ['relationship_to_principal', 'principal_member_id'], 'AdminHmoResource' => ['ic_license_number', 'source_reference', 'merged_into_hmo_id'],
        'HmoResource' => ['redirected_from'], 'AdminHmoSubmissionResource' => ['reviewed_by']] as $resource => $fields) {
        foreach ($fields as $field) {
            expect($type($resource, $field))->toBe($nullable, "{$resource}.{$field}");
        }
    }
    foreach (['AdminDoctorResource', 'MyDoctorProfileResource'] as $resource) {
        $event = $schemas[$resource]['properties']['verification_history']['items']['properties'];
        expect($event['from_status']['type'])->toBe($nullable)->and($event['reason']['type'])->toBe($nullable);
    }
    $audit = published_data('/admin/audit-logs', 'get')['items']['properties'];
    foreach (['actor_user_id', 'actor_roles', 'request_id'] as $field) {
        expect($audit[$field]['type'])->toBe($nullable, $field);
    }
    expect(published_data('/admin/settings', 'get')['items']['properties']['updated_by']['type'])->toBe($nullable);
});

it('does not require sign-in tokens, which a web client with a cookie never gets', function () {
    foreach (['/auth/login', '/auth/mfa/verify', '/auth/refresh'] as $path) {
        $schema = published_contract()['paths'][$path]['post']['responses'][200]['content']['application/json']['schema'];
        // Sign-in answers one of two shapes; the signed-in one comes first.
        $data = ($schema['anyOf'][0] ?? $schema)['properties']['data'];
        expect($data['properties'])->toHaveKey('tokens')
            ->and($data['required'])->toContain('device_id', 'mfa')->not->toContain('tokens');
    }
});

it('types the walk-in board and its fixed lists (HAG-181)', function () {
    $schemas = published_contract()['components']['schemas'];
    $board = $schemas['QueueBoardResource']['properties'];

    expect($board['restricted']['type'])->toBe('boolean')
        ->and($board['queues']['items'])->toBe(['$ref' => '#/components/schemas/QueueBoardQueueResource'])
        ->and($schemas['QueueBoardQueueResource']['properties']['live_count']['type'])->toBe('integer')
        ->and($schemas['QueueBoardQueueResource']['properties']['entries']['items'])->toBe(['$ref' => '#/components/schemas/WalkInEntryResource'])
        ->and(array_keys($schemas['QueueBoardQueueResource']['properties']))->toContain(...array_keys($schemas['QueueResource']['properties']));

    $waits = ['ESTIMATED', 'NOT_AVAILABLE_YET', 'UNKNOWN'];
    $statuses = ['NOT_CHECKED', 'PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED', 'UNAVAILABLE'];
    $seen = 0;
    foreach ($schemas['WalkInEntryResource']['anyOf'] as $view) {
        foreach (['coverage' => ['status', $statuses], 'estimate' => ['wait_status', $waits]] as $field => [$name, $values]) {
            if (isset($view['properties'][$field])) {
                expect($view['properties'][$field]['properties'][$name]['enum'])->toEqualCanonicalizing($values);
                $seen++;
            }
        }
    }
    expect($seen)->toBe(4)
        ->and($schemas['JoinPreviewResource']['properties']['estimate']['properties']['wait_status']['enum'])->toBe($waits);
});

it('publishes the fields of a filled meta, also where an empty one is possible (review book12 B-1)', function () {
    $meta = fn (string $path) => published_contract()['paths'][$path]['get']['responses'][200]['content']['application/json']['schema']['properties']['meta'];

    expect($meta('/appointments'))->toHaveKey('properties.next_cursor')
        ->and($meta('/notifications'))->toHaveKey('properties.unread_count')
        ->and($meta('/admin/refunds'))->toHaveKey('properties.last_page');
});

it('reports a filled object that is published without any fields (review book12 B-1)', function () {
    expect(contract_check(['type' => 'object'], (object) ['next_cursor' => null], '$.meta'))->toBe(['$.meta.next_cursor is not published'])
        ->and(contract_check(['type' => 'object'], (object) [], '$.meta'))->toBe([])
        ->and(contract_check(['type' => 'object', 'additionalProperties' => true], (object) ['anything' => 1], '$.meta'))->toBe([]);
});

it('reports a value the published enum does not list, without repeating it', function () {
    $list = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['pay', 'cancel']]];

    expect(contract_check($list, ['pay', 'cancel'], '$'))->toBe([])
        ->and(contract_check($list, ['pay', 'waive_fee'], '$'))->toBe(['$[] is not one of the published values'])
        ->and(contract_check(['type' => ['string', 'null'], 'enum' => ['A']], null, '$'))->toBe([]);
});
