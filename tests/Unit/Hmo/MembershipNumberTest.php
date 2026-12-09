<?php

use App\Modules\Hmo\ValueObjects\MembershipNumber;
use App\Shared\Exceptions\InvalidValue;

// Synthetic numbers only.

it('normalizes spacing, hyphens and case before hashing', function () {
    $a = MembershipNumber::from('zx 90-12 3456');
    $b = MembershipNumber::from('ZX-9012-3456');

    expect($a->reveal())->toBe('ZX90123456')
        ->and($a->blindIndex())->toBe($b->blindIndex())
        ->and($a->blindIndex())->toMatch('/^[0-9a-f]{64}$/')
        ->and($a->blindIndex())->not->toContain('ZX90123456')
        ->and($a->blindIndexes()[0])->toBe($a->blindIndex())
        ->and($a->last4())->toBe('3456')
        ->and((string) $a->masked())->toBe('•••• 3456');
});

it('shows nothing of a number too short to mask', function () {
    expect(MembershipNumber::from('ZX901234')->last4())->toBeNull();
});

it('hides the number from debug output', function () {
    expect(json_encode(MembershipNumber::from('ZX90123456')->__debugInfo()))->not->toContain('9012');
});

it('rejects a number that is not 4 to 40 letters or digits', function (string $raw) {
    MembershipNumber::from($raw);
})->with(['', 'ZX9', 'ZX/9012', str_repeat('9', 41)])->throws(InvalidValue::class);

it('hashes differently under a different key', function () {
    $before = MembershipNumber::from('ZX90123456')->blindIndex();
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    expect(MembershipNumber::from('ZX90123456')->blindIndex())->not->toBe($before);
});
