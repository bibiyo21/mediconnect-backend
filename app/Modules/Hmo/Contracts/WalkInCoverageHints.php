<?php

namespace App\Modules\Hmo\Contracts;

/** Tells open screens that a walk-in's coverage answer changed (implemented by WalkIns). A refetch hint only; nothing about the answer. */
interface WalkInCoverageHints
{
    /** Sent after the caller's transaction commits. */
    public function answered(string $entryId): void;
}
