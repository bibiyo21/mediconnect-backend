<?php

namespace App\Modules\Hmo\Rules;

use App\Modules\Hmo\ValueObjects\MembershipNumber;
use App\Shared\Exceptions\InvalidValue;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** The one membership number rule is {@see MembershipNumber::from()}; this only turns it into a field error, never echoing the value. */
final class MembershipNumberFormat implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            MembershipNumber::from(is_string($value) ? $value : '');
        } catch (InvalidValue $e) {
            $fail($e->getMessage());
        }
    }
}
