<?php

namespace App\Modules\Hmo\Contracts;

/** The caller's own HMO names still waiting for review, for the signed-in autocomplete. Never anybody else's text. */
interface OwnPendingSubmissions
{
    /** @return list<array{id: string, submitted_name: string}> newest first, filtered by part of the caller's own text */
    public function pendingFor(string $userId, string $text, int $limit): array;
}
