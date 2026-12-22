<?php

namespace App\Modules\Hmo\DTOs;

/** One organization a typed name may mean (§13.2 to §13.4). `level` is the matching level that found it (1 to 4); `band` is EXACT, STRONG, POSSIBLE or WEAK. */
final readonly class HmoMatchCandidate
{
    public const EXACT = 'EXACT';

    public const STRONG = 'STRONG';

    public const POSSIBLE = 'POSSIBLE';

    public const WEAK = 'WEAK';

    public function __construct(
        public string $hmoId,
        public string $name,
        public int $level,
        public float $score,
        public string $band,
        public string $reason,
    ) {}

    /** @return array{hmo_id: string, name: string, level: int, score: float, band: string, reason: string} */
    public function toArray(): array
    {
        return ['hmo_id' => $this->hmoId, 'name' => $this->name, 'level' => $this->level, 'score' => round($this->score, 3), 'band' => $this->band, 'reason' => $this->reason];
    }
}
