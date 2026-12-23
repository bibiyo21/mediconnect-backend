<?php

namespace App\Modules\Video\DTOs;

/** A room as the provider knows it. */
final readonly class VideoRoomRef
{
    public function __construct(public string $providerRoomId) {}
}
