<?php

namespace App\Modules\Video\Gateways;

use App\Modules\Video\Contracts\VideoProviderInterface;
use App\Modules\Video\DTOs\CreateRoomData;
use App\Modules\Video\DTOs\ParticipantData;
use App\Modules\Video\DTOs\ParticipantToken;
use App\Modules\Video\DTOs\VideoEvent;
use App\Modules\Video\DTOs\VideoRoomRef;
use App\Modules\Video\DTOs\VideoSessionStatus;
use App\Modules\Video\DTOs\WebhookPayload;
use App\Modules\Video\Exceptions\InvalidVideoSignature;
use App\Modules\Video\Exceptions\VideoUnavailable;

/** What runs while no provider is connected (D-06): there are no video calls. */
final class DisabledVideoProvider implements VideoProviderInterface
{
    public function key(): string
    {
        return 'disabled';
    }

    public function createRoom(CreateRoomData $data): VideoRoomRef
    {
        throw new VideoUnavailable;
    }

    public function generateParticipantToken(VideoRoomRef $room, ParticipantData $participant): ParticipantToken
    {
        throw new VideoUnavailable;
    }

    public function revokeParticipantAccess(VideoRoomRef $room, string $participantId): void
    {
        throw new VideoUnavailable;
    }

    public function endRoom(VideoRoomRef $room): void
    {
        throw new VideoUnavailable;
    }

    public function getSessionStatus(VideoRoomRef $room): VideoSessionStatus
    {
        throw new VideoUnavailable;
    }

    public function handleWebhook(WebhookPayload $payload): VideoEvent
    {
        throw new InvalidVideoSignature('No video provider is configured.');
    }
}
