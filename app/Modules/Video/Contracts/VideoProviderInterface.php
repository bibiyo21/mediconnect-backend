<?php

namespace App\Modules\Video\Contracts;

use App\Modules\Video\DTOs\CreateRoomData;
use App\Modules\Video\DTOs\ParticipantData;
use App\Modules\Video\DTOs\ParticipantToken;
use App\Modules\Video\DTOs\VideoEvent;
use App\Modules\Video\DTOs\VideoRoomRef;
use App\Modules\Video\DTOs\VideoSessionStatus;
use App\Modules\Video\DTOs\WebhookPayload;
use App\Modules\Video\Exceptions\InvalidVideoSignature;
use App\Modules\Video\Exceptions\VideoUnavailable;

/**
 * A video provider adapter (CLAUDE.md §16.1, architecture.md §14). Rooms are private and bounded in time; a token is for one person in one
 * room and short-lived. No provider SDK is used outside an adapter. Every call may throw VideoUnavailable.
 */
interface VideoProviderInterface
{
    /** The adapter key stored on rooms and used in the webhook URL. */
    public function key(): string;

    /** Idempotent on the room name: a retried creation returns the same room. */
    public function createRoom(CreateRoomData $data): VideoRoomRef;

    /** Refused for a removed person, an ended room or a room past its closing time. The token is never stored or logged. */
    public function generateParticipantToken(VideoRoomRef $room, ParticipantData $participant): ParticipantToken;

    /** Removes the person and makes their token useless. Safe to repeat. */
    public function revokeParticipantAccess(VideoRoomRef $room, string $participantId): void;

    /** Safe to repeat. */
    public function endRoom(VideoRoomRef $room): void;

    public function getSessionStatus(VideoRoomRef $room): VideoSessionStatus;

    /**
     * Checks the signature over the raw body, then reads the event.
     *
     * @throws InvalidVideoSignature
     */
    public function handleWebhook(WebhookPayload $payload): VideoEvent;
}
