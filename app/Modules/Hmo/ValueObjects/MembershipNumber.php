<?php

namespace App\Modules\Hmo\ValueObjects;

use App\Shared\Exceptions\InvalidValue;
use App\Shared\Services\Fingerprint;
use App\Shared\ValueObjects\MaskedIdentifier;
use Normalizer;

/**
 * An HMO membership number (§12.7). Spaces and hyphens are dropped and letters uppercased, so the same card typed two ways gives the same
 * blind index. The value is never exposed by string conversion or debug output: store it through the encrypted cast, look it up by
 * {@see self::blindIndex()}, show it through {@see self::masked()}.
 */
final class MembershipNumber
{
    private const BLIND_INDEX_DOMAIN = 'hmo-membership-number:';

    private function __construct(private readonly string $value) {}

    public static function from(string $raw): self
    {
        $value = Normalizer::normalize($raw, Normalizer::FORM_KC);
        $value = strtoupper((string) preg_replace('/[\s\p{Pd}]+/u', '', $value === false ? '' : $value));
        if (preg_match('/^[A-Z0-9]{4,40}$/', $value) !== 1) {
            throw new InvalidValue('The membership number must be 4 to 40 letters or digits.');
        }

        return new self($value);
    }

    /** The normalized number, for the encrypted column only. */
    public function reveal(): string
    {
        return $this->value;
    }

    /** Keyed HMAC under the current APP_KEY: the value written to membership_number_hash. */
    public function blindIndex(): string
    {
        return Fingerprint::of(self::BLIND_INDEX_DOMAIN.$this->value);
    }

    /**
     * Digests under the current and previous keys, for lookups after a key rotation.
     *
     * @return list<string>
     */
    public function blindIndexes(): array
    {
        return Fingerprint::allOf(self::BLIND_INDEX_DOMAIN.$this->value);
    }

    /** The last four characters, or null when the number is too short to show any of it (MaskedIdentifier rule). */
    public function last4(): ?string
    {
        $suffix = MaskedIdentifier::from($this->value)->visibleSuffix;

        return $suffix === '' ? null : $suffix;
    }

    public function masked(): MaskedIdentifier
    {
        return MaskedIdentifier::from($this->value);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => (string) $this->masked()];
    }
}
