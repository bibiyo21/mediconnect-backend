<?php

namespace App\Modules\Video\DTOs;

final readonly class WebhookPayload
{
    /** @param array<string, string> $headers lower-case header names */
    public function __construct(
        public string $rawBody,
        public array $headers,
    ) {}
}
