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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * A pretend provider for local development and tests only: no media flows. Its "server side" lives in the cache; connect() plays the part
 * of a person joining. Refuses to exist in any other environment.
 */
final class FakeVideoProvider implements VideoProviderInterface
{
    public const SIGNATURE_HEADER = 'x-fake-signature';

    private const DAYS = 2;

    public function __construct(private readonly string $secret, private readonly int $toleranceSeconds)
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('The fake video provider is for local and testing environments only.');
        }
    }

    public function key(): string
    {
        return 'fake';
    }

    public function createRoom(CreateRoomData $data): VideoRoomRef
    {
        $id = 'fake_room_'.$data->name;
        Cache::add($this->cacheKey($id), ['closes_at' => $data->closesAt->getTimestamp(), 'ended' => false, 'revoked' => [], 'connected' => []], now()->addDays(self::DAYS));

        return new VideoRoomRef($id);
    }

    public function generateParticipantToken(VideoRoomRef $room, ParticipantData $participant): ParticipantToken
    {
        $state = $this->state($room);
        $now = CarbonImmutable::now();
        if ($state['ended'] || $state['closes_at'] <= $now->getTimestamp() || in_array($participant->participantId, $state['revoked'], true) || $participant->expiresAt->lte($now)) {
            throw new VideoUnavailable('No token for this person in this room.');
        }
        $expires = CarbonImmutable::createFromTimestamp(min($participant->expiresAt->getTimestamp(), $state['closes_at']), 'UTC');
        $claims = $room->providerRoomId.'|'.$participant->participantId.'|'.$participant->role.'|'.$expires->getTimestamp();

        return new ParticipantToken('fake_tok.'.base64_encode($claims).'.'.hash_hmac('sha256', $claims, $this->secret), $expires);
    }

    public function revokeParticipantAccess(VideoRoomRef $room, string $participantId): void
    {
        $state = $this->state($room);
        $state['revoked'] = array_values(array_unique([...$state['revoked'], $participantId]));
        $state['connected'] = array_values(array_diff($state['connected'], [$participantId]));
        $this->put($room, $state);
    }

    public function endRoom(VideoRoomRef $room): void
    {
        $this->put($room, ['ended' => true, 'connected' => []] + $this->state($room));
    }

    public function getSessionStatus(VideoRoomRef $room): VideoSessionStatus
    {
        $state = $this->state($room);

        return new VideoSessionStatus($state['ended'], $state['connected']);
    }

    public function handleWebhook(WebhookPayload $payload): VideoEvent
    {
        if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $payload->headers[self::SIGNATURE_HEADER] ?? '', $m) !== 1
            || abs(CarbonImmutable::now()->getTimestamp() - (int) $m[1]) > $this->toleranceSeconds
            || ! hash_equals($this->sign((int) $m[1], $payload->rawBody), $m[2])) {
            throw new InvalidVideoSignature('Invalid signature.');
        }
        $body = json_decode($payload->rawBody, true);
        $text = fn (mixed $v): ?string => is_string($v) && $v !== '' ? mb_substr($v, 0, 100) : null;
        $id = is_array($body) ? $text($body['id'] ?? null) : null;
        if (! is_array($body) || $id === null || ! is_int($body['occurred_at'] ?? null)) {
            throw new InvalidVideoSignature('Unreadable event.');
        }

        return new VideoEvent($id, mb_substr((string) $text($body['type'] ?? null), 0, 60), $text($body['room_id'] ?? null), $text($body['participant_id'] ?? null),
            CarbonImmutable::createFromTimestamp($body['occurred_at'], 'UTC'), $text($body['session_id'] ?? null));
    }

    /* Test and local controls. */

    /** A person joins with a token, as their device would; false when the provider would turn them away. */
    public function connect(string $token): bool
    {
        $parts = explode('.', $token);
        $claims = base64_decode($parts[1] ?? '', true);
        if (count($parts) !== 3 || $claims === false || ! hash_equals(hash_hmac('sha256', $claims, $this->secret), $parts[2])) {
            return false;
        }
        [$roomId, $participantId, , $expires] = explode('|', $claims);
        $room = new VideoRoomRef($roomId);
        $state = $this->state($room);
        if ($state['ended'] || (int) $expires <= CarbonImmutable::now()->getTimestamp() || in_array($participantId, $state['revoked'], true)) {
            return false;
        }
        $state['connected'] = array_values(array_unique([...$state['connected'], $participantId]));
        $this->put($room, $state);

        return true;
    }

    /** @return array{0: string, 1: array<string, string>} a signed webhook: raw body and headers */
    public function webhook(string $eventId, string $type, string $providerRoomId, ?string $participantId = null, ?string $sessionId = null): array
    {
        $time = CarbonImmutable::now()->getTimestamp();
        $body = (string) json_encode(['id' => $eventId, 'type' => $type, 'room_id' => $providerRoomId, 'participant_id' => $participantId, 'session_id' => $sessionId, 'occurred_at' => $time]);

        return [$body, [self::SIGNATURE_HEADER => "t={$time},v1=".$this->sign($time, $body)]];
    }

    private function sign(int $time, string $body): string
    {
        return hash_hmac('sha256', $time.'.'.$body, $this->secret);
    }

    /** @return array{closes_at: int, ended: bool, revoked: list<string>, connected: list<string>} */
    private function state(VideoRoomRef $room): array
    {
        return Cache::get($this->cacheKey($room->providerRoomId)) ?? throw new VideoUnavailable('Unknown room.');
    }

    /** @param array{closes_at: int, ended: bool, revoked: list<string>, connected: list<string>} $state */
    private function put(VideoRoomRef $room, array $state): void
    {
        Cache::put($this->cacheKey($room->providerRoomId), $state, now()->addDays(self::DAYS));
    }

    private function cacheKey(string $providerRoomId): string
    {
        return 'fake-video:'.$providerRoomId;
    }
}
