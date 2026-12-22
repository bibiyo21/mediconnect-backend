<?php

namespace App\Modules\Hmo\DTOs;

/**
 * The answer to "which organization is this name?". `exact` is true only when levels 1 to 3 found exactly one organization (the caller may
 * use it without asking). Otherwise `candidates` are only suggestions for the person or an administrator to confirm; none is ever merged or
 * chosen automatically (§13.4). No candidate at all is level 5: manual review as a new submission.
 */
final readonly class HmoMatchResult
{
    /** @param list<HmoMatchCandidate> $candidates */
    public function __construct(public NormalizedHmoName $normalized, public array $candidates, public bool $exact) {}

    public function exactCandidate(): ?HmoMatchCandidate
    {
        return $this->exact ? $this->candidates[0] : null;
    }
}
