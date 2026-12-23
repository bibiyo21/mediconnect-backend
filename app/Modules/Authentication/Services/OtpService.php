<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Authentication\Enums\OtpPurpose;
use App\Modules\Authentication\Enums\OtpStatus;
use App\Modules\Authentication\Exceptions\AuthFailure;
use App\Modules\Authentication\Models\OtpChallenge;
use App\Modules\Notifications\Contracts\SendsOneTimeMessages;
use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;
use App\Shared\Services\Fingerprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * One-time codes (§4.1). The code is generated server-side, kept only as a
 * keyed hash in Redis (`otp:{challenge}`) and expires after a few minutes.
 * A correct code yields a short-lived, single-use verification token that the
 * follow-up action (register, reset password, verify contact) consumes.
 *
 * Wrong codes are capped per destination as well as per code. Issue and verify
 * take the same advisory lock per destination, so parallel requests cannot
 * overrun the cap or leave two live codes. Reaching the cap starts a lock that
 * rises with repeats (otp_destination_locks: 1 h, then 6 h, then 24 h by config;
 * a quiet period resets it), sends the address one notice naming the pause, and
 * answers 429 until it ends. Nothing in the lock depends on whether an account exists.
 */
final class OtpService
{
    /** Advisory lock namespace, next to WalkIns LockWait 5501 to 5504. */
    public const DESTINATION_LOCK = 5505;

    /** The pause is the same for known and unknown addresses, so naming its length reveals nothing. */
    public static function lockNotice(int $minutes): string
    {
        $hours = (int) round($minutes / 60);
        $length = $minutes >= 60 ? $hours.($hours === 1 ? ' hour' : ' hours') : $minutes.($minutes === 1 ? ' minute' : ' minutes');

        return "Several wrong codes were entered for this address or number, so MediConnect codes for it are paused for about {$length}. If this wasn't you, nothing has changed.";
    }

    public function __construct(
        private readonly SendsOneTimeMessages $messages,
        private readonly RecordsSecurityEvents $securityEvents,
    ) {}

    /**
     * Creates a challenge. When $deliverCode is false (for example the account
     * does not exist, or already exists for registration), the challenge looks
     * identical to the caller but no code exists, so it can never be verified.
     */
    public function issue(OtpPurpose $purpose, Destination $destination, ?string $userId, bool $deliverCode, ?string $notice = null): OtpChallenge
    {
        $this->throttleDestination($destination);

        $config = config('authentication.otp');
        $challenge = DB::transaction(function () use ($purpose, $destination, $userId, $config) {
            $this->lockDestination($destination->hash());

            // Only the newest code stays usable. Scoped to the same user so one account cannot cancel another's.
            OtpChallenge::where('destination_hash', $destination->hash())
                ->where('purpose', $purpose)
                ->where('user_id', $userId)
                ->where('status', OtpStatus::Pending)
                ->update(['status' => OtpStatus::Failed]);

            return OtpChallenge::create([
                'public_id' => (string) Str::uuid7(),
                'user_id' => $userId,
                'channel' => $destination->channel,
                'purpose' => $purpose,
                'destination_hash' => $destination->hash(),
                'destination_masked' => $destination->masked(),
                'status' => OtpStatus::Pending,
                'expires_at' => now()->addMinutes($config['ttl_minutes']),
            ]);
        });

        // For the lock notice: the table keeps no address. Stored for every challenge, account or not.
        Cache::put($this->addressKey($challenge), Crypt::encryptString($destination->value), now()->addMinutes($config['ttl_minutes']));

        if ($deliverCode) {
            $code = $this->generateCode((int) $config['length']);
            Cache::put($this->cacheKey($challenge), $this->codeHash($challenge, $code), now()->addMinutes($config['ttl_minutes']));
            $this->messages->sendCode($destination->channel, $destination->value, $code, (int) $config['ttl_minutes']);
        } elseif ($notice !== null) {
            $this->messages->sendNotice($destination->channel, $destination->value, $notice);
        }

        return $challenge;
    }

    /**
     * Checks a code. Returns the plain verification token (shown once).
     */
    public function verify(string $challengeId, string $code): string
    {
        $config = config('authentication.otp');

        $lockedBy = null;
        $lockMinutes = 0;
        $result = DB::transaction(function () use ($challengeId, $code, $config, &$lockedBy, &$lockMinutes) {
            // Destination lock before the row lock: issue() takes them in this order too.
            $destinationHash = OtpChallenge::where('public_id', $challengeId)->value('destination_hash');

            if (! is_string($destinationHash)) {
                return null;
            }

            $this->lockDestination($destinationHash);

            // Same answer for every code of a locked destination, account or not.
            if ($this->isLocked($destinationHash)) {
                throw AuthFailure::codesPaused();
            }

            $challenge = OtpChallenge::where('public_id', $challengeId)->lockForUpdate()->first();

            if ($challenge === null || $challenge->status !== OtpStatus::Pending || $challenge->expires_at->isPast()) {
                return null;
            }

            $stored = Cache::get($this->cacheKey($challenge));

            if (! is_string($stored) || ! hash_equals($stored, $this->codeHash($challenge, $code))) {
                $challenge->attempts++;

                if ($challenge->attempts >= $config['max_attempts']) {
                    $challenge->status = OtpStatus::Failed;
                    Cache::forget($this->cacheKey($challenge));
                    $this->securityEvents->record(SecurityEventType::OtpLocked, $challenge->user_id, ['purpose' => $challenge->purpose->value]);
                }

                $challenge->save();

                // Starts the lock once: further guesses are refused above without being counted, and the count restarts after it.
                if ($this->failureCount($destinationHash) >= (int) $config['per_destination_max_failures']) {
                    $lockMinutes = $this->startLock($destinationHash);
                    $this->securityEvents->record(SecurityEventType::OtpLocked, $challenge->user_id, ['purpose' => $challenge->purpose->value, 'scope' => 'destination']);
                    $lockedBy = $challenge;
                }

                return null;
            }

            $token = Str::random(64);
            $challenge->forceFill([
                'status' => OtpStatus::Verified,
                'verified_at' => now(),
                'verification_token_hash' => hash('sha256', $token),
                'verification_token_expires_at' => now()->addMinutes($config['verification_token_minutes']),
            ])->save();
            Cache::forget($this->cacheKey($challenge));

            return $token;
        });

        if ($lockedBy !== null) {
            $this->sendLockNotice($lockedBy, $lockMinutes);
        }

        return $result ?? throw AuthFailure::invalidCode();
    }

    /**
     * Uses up a verification token for the given purpose and destination.
     * Must be called inside the caller's transaction.
     */
    public function consume(string $verificationToken, OtpPurpose $purpose, Destination $destination): OtpChallenge
    {
        $challenge = OtpChallenge::where('verification_token_hash', hash('sha256', $verificationToken))->lockForUpdate()->first();

        $valid = $challenge !== null
            && $challenge->status === OtpStatus::Verified
            && $challenge->purpose === $purpose
            && $challenge->channel === $destination->channel
            && hash_equals($challenge->destination_hash, $destination->hash())
            && $challenge->verification_token_expires_at?->isFuture();

        if (! $valid) {
            throw AuthFailure::invalidVerificationToken();
        }

        $challenge->forceFill(['status' => OtpStatus::Consumed, 'consumed_at' => now()])->save();

        return $challenge;
    }

    /** Holds the account's open codes of one purpose until the transaction ends, in id order so two password changes cannot deadlock. */
    public function lockOpen(string $userId, OtpPurpose $purpose): void
    {
        OtpChallenge::where('user_id', $userId)->where('purpose', $purpose)->whereIn('status', [OtpStatus::Pending, OtpStatus::Verified])
            ->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /** A code or proof asked for before a password change must not set the password again (review 6P-2 s-2). */
    public function voidOpen(string $userId, OtpPurpose $purpose): void
    {
        $this->lockOpen($userId, $purpose);
        OtpChallenge::where('user_id', $userId)->where('purpose', $purpose)->whereIn('status', [OtpStatus::Pending, OtpStatus::Verified])
            ->update(['status' => OtpStatus::Failed]);
    }

    /** Once per lock: the lock row is written under the destination lock, so one request per lock gets here. Best effort. */
    private function sendLockNotice(OtpChallenge $challenge, int $minutes): void
    {
        $address = Cache::get($this->addressKey($challenge));

        if (! is_string($address)) {
            return;
        }

        try {
            $this->messages->sendNotice($challenge->channel, Crypt::decryptString($address), self::lockNotice($minutes));
        } catch (\Throwable $e) {
            // Provider exceptions can carry the recipient; log the class only, never the message.
            Log::warning('otp.lock_notice_failed', ['channel' => $challenge->channel->value, 'exception' => $e::class]);
        }
    }

    private function throttleDestination(Destination $destination): void
    {
        $config = config('authentication.otp');
        $key = 'otp-destination:'.$destination->hash();

        if ($this->isLocked($destination->hash())
            || RateLimiter::tooManyAttempts($key, (int) $config['per_destination_limit'])) {
            throw new class extends DomainException
            {
                public function errorCode(): ErrorCode
                {
                    return ErrorCode::RateLimited;
                }
            };
        }

        RateLimiter::hit($key, (int) $config['per_destination_window_minutes'] * 60);
    }

    /** From PostgreSQL, so a lock survives a Redis flush. */
    private function isLocked(string $destinationHash): bool
    {
        return DB::table('otp_destination_locks')->where('destination_hash', $destinationHash)->where('locked_until', '>', now())->exists();
    }

    /**
     * Wrong codes since the last lock began, within the window. Counted from PostgreSQL.
     *
     * @phpstan-impure
     */
    private function failureCount(string $destinationHash): int
    {
        $since = now()->subHours((int) config('authentication.otp.per_destination_failure_window_hours'));
        $lockedAt = DB::table('otp_destination_locks')->where('destination_hash', $destinationHash)->value('locked_at');

        if (is_string($lockedAt) && Carbon::parse($lockedAt)->greaterThan($since)) {
            $since = Carbon::parse($lockedAt);
        }

        return (int) OtpChallenge::where('destination_hash', $destinationHash)->where('created_at', '>', $since)->sum('attempts');
    }

    /**
     * Writes the next lock (caller holds the destination lock) and returns its length in minutes. A lock that follows the previous
     * one's end within the memory window takes the next step, the last step repeats; a quieter period starts again at the first.
     */
    private function startLock(string $destinationHash): int
    {
        // Fail closed: a lock is never shorter than a code's life, and a missing or bad list falls back to 24 h.
        // (A zero or negative length would break the CHECK and roll the failure back, letting guesses go uncounted.)
        $floor = max(1, (int) config('authentication.otp.ttl_minutes'));
        $steps = array_values(array_map(fn ($m) => max($floor, (int) $m), array_filter((array) config('authentication.otp.lock_minutes'), is_numeric(...))));
        $steps = $steps === [] ? [1440] : $steps;
        $memory = (int) config('authentication.otp.lock_memory_days');
        $previous = DB::table('otp_destination_locks')->where('destination_hash', $destinationHash)->first();

        $strikes = $previous !== null && Carbon::parse($previous->locked_until)->addDays($memory)->isFuture() ? (int) $previous->strikes + 1 : 1;
        $minutes = $steps[min($strikes, count($steps)) - 1];
        $now = now();

        DB::table('otp_destination_locks')->upsert(
            [['destination_hash' => $destinationHash, 'strikes' => $strikes, 'locked_at' => $now, 'locked_until' => $now->copy()->addMinutes($minutes), 'updated_at' => $now]],
            ['destination_hash'],
            ['strikes', 'locked_at', 'locked_until', 'updated_at'],
        );

        return $minutes;
    }

    /** Held until the surrounding transaction ends. */
    private function lockDestination(string $destinationHash): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::DESTINATION_LOCK, $destinationHash]);
    }

    private function generateCode(int $length): string
    {
        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }

    private function cacheKey(OtpChallenge $challenge): string
    {
        return 'otp:'.$challenge->public_id;
    }

    private function addressKey(OtpChallenge $challenge): string
    {
        return 'otp-address:'.$challenge->public_id;
    }

    private function codeHash(OtpChallenge $challenge, string $code): string
    {
        return Fingerprint::of('otp:'.$challenge->public_id.':'.$code);
    }
}
