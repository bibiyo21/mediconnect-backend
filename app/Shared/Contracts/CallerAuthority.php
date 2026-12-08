<?php

namespace App\Shared\Contracts;

/** A fingerprint of everything that gives a user standing. A stored response is replayed only while it is unchanged (security.md L-2). */
interface CallerAuthority
{
    public function stamp(string $userId): string;
}
