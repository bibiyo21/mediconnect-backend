<?php

use App\Shared\OpenApi\DocumentsErrorEnvelope;
use Illuminate\Support\Facades\File;

/*
 * Every reason_code the Appointments module can send must be in the ErrorEnvelope enum the OpenAPI contract publishes (review book7 B-4),
 * so a generated client never meets a value its type does not list. Scans the module source for the literal reason strings it throws.
 */
it('lists every appointment reason_code in the ErrorEnvelope enum', function () {
    $allowed = (new ReflectionClassConstant(DocumentsErrorEnvelope::class, 'REASON_CODES'))->getValue();
    $patterns = [
        // new InvalidAppointmentTransition('A message.', 'the_code', ...)
        '/InvalidAppointmentTransition\(\s*(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*,\s*\'([a-z_]+)\'/',
        // return ['the_code', 'A message.']; (AppointmentRescheduling::refusal and its like)
        '/return \[\'([a-z]+(?:_[a-z]+)+)\',/',
        // A fallback: $refusal[0] ?? 'the_code'
        '/\[0\] \?\? \'([a-z_]+)\'/',
    ];

    $sent = [];
    foreach (File::allFiles(app_path('Modules/Appointments')) as $file) {
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, File::get($file->getPathname()), $found);
            foreach ($found[1] as $code) {
                $sent[$code] = $file->getFilename();
            }
        }
    }

    expect(array_keys($sent))->toContain('terms_changed', 'approval_deadline_passed', 'reschedule_needs_approval');
    expect(array_values(array_diff(array_keys($sent), $allowed)))->toBe([]);
});
