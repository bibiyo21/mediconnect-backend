<?php

namespace App\Shared\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Removes secrets and sensitive personal data from log records (§29, §32.6):
 * passwords, tokens, OTP codes, membership and licence numbers, clinical text.
 *
 * Keys are matched case-insensitively at any depth of context and extra.
 * Messages are scrubbed for bearer tokens and "key=value" pairs of the same
 * keys. This is a safety net: code must still avoid logging such data.
 */
final class RedactSensitiveData implements ProcessorInterface
{
    public const REDACTED = '[REDACTED]';

    /**
     * Normalized key fragments. A key is redacted when, lowercased with
     * '-' and ' ' turned into '_', it equals or ends with one of these.
     */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password',
        'token', 'access_token', 'refresh_token', 'remember_token', 'api_key', 'secret',
        'client_secret', 'authorization', 'cookie', 'set_cookie', 'x_xsrf_token', 'xsrf_token',
        'otp', 'otp_code', 'code', 'recovery_code', 'recovery_codes', 'totp',
        'membership_number', 'prc_license_number', 'license_number', 'account_number',
        'card_number', 'cvv', 'cvc', 'tin',
        'chief_complaint', 'diagnosis', 'assessment', 'treatment_plan', 'medical_notes', 'notes',
        'body', 'message_body',
        // The account a window believes is signed in (X-Account-Id), and the value that answers for a deletion request (6P-2).
        'x_account_id', 'receipt', 'deletion_receipt_hash',
        // Walk-in guests and registration (increment 5.5a): a guest's name and phone, the HMO name as typed, and priority or triage notes.
        'guest', 'guest_name', 'guest_phone', 'guest_name_encrypted', 'guest_phone_encrypted', 'guest_phone_hash',
        'hmo_card_name_text', 'hmo_card_name_encrypted', 'priority_note', 'triage_note', 'triage_note_encrypted',
        // Payout destination accounts (increment 6.4): number, holder name, and their stored forms.
        'account_name', 'account_number_encrypted', 'account_number_hash', 'account_name_encrypted',
        // HMO memberships (Phase 7A): the number's stored forms and the member's name as printed on the card.
        'membership_number_encrypted', 'membership_number_hash', 'member_name', 'member_name_encrypted',
        // The HMO's approval (LOA) reference and its stored form (7B-1).
        'loa_reference', 'loa_reference_encrypted',
        // HMO submissions (Phase 7A): patient-typed HMO text (may hold a member number or a name) and the reviewer's note.
        'submitted_name', 'original_input', 'review_note',
        // The walk-in dedupe search term: a phone number or a name.
        'term',
        // Typed search and HMO text in a URL query, under the names Sentry and HTTP clients give it, and console arguments.
        'q', 'query', 'search', 'http.query', 'url.query', 'http.fragment', 'url.fragment', 'input',
    ];

    /** Keys whose value is a name or a sentence: in free text everything up to the next separator is redacted, not one word. */
    private const FREE_TEXT_KEYS = [
        'chief_complaint', 'diagnosis', 'assessment', 'treatment_plan', 'medical_notes', 'message_body',
        'guest_name', 'guest_name_encrypted', 'hmo_card_name_text', 'hmo_card_name_encrypted', 'priority_note', 'triage_note', 'triage_note_encrypted',
        'account_name', 'account_name_encrypted', 'member_name', 'member_name_encrypted', 'submitted_name', 'original_input', 'review_note',
    ];

    /** Keys whose string value is a URL or a path: the query string and fragment are cut off. */
    private const URL_KEYS = ['url', 'url.full', 'http.url', 'referer', 'referrer', 'from', 'to'];

    /** The only query parameters that may be kept, and only with a short numeric value. */
    private const SAFE_QUERY_PARAMS = ['page', 'per_page', 'limit'];

    /**
     * Generic words that are sensitive only as the whole key: "code" (OTP) but
     * not "error_code" or "status_code". Not applied to free-text messages.
     */
    private const EXACT_ONLY_KEYS = [
        'code', 'body', 'notes', 'tin', 'guest', 'term',
        'q', 'query', 'search', 'http.query', 'url.query', 'http.fragment', 'url.fragment', 'input',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::scrubMessage($record->message),
            context: self::scrubArray(self::flattenThrowables($record->context)),
            extra: self::scrubArray($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function scrubArray(array $data, bool $urls = false, bool $contacts = true): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $data[$key] = self::REDACTED;

                continue;
            }

            // A header is a list of strings under its name, so "this is a URL" is inherited by the children.
            $isUrl = is_string($key) ? in_array(strtolower($key), self::URL_KEYS, true) : $urls;

            if (is_array($value)) {
                $data[$key] = self::scrubArray($value, $isUrl, $contacts);
            } elseif (is_string($value)) {
                $data[$key] = self::scrubMessage($isUrl ? self::scrubUrl($value) : $value, $contacts);
            }
        }

        return $data;
    }

    /**
     * Every pattern goes through here: when the engine gives up, the whole text goes, never the unscrubbed one.
     *
     * @param  string|callable(array<int|string, string>): string  $with
     */
    private static function replace(string $pattern, string|callable $with, string $subject, int $limit = -1): string
    {
        $result = is_string($with) ? preg_replace($pattern, $with, $subject, $limit) : preg_replace_callback($pattern, $with, $subject, $limit);

        return $result ?? self::REDACTED;
    }

    /** Email addresses and Philippine mobile numbers, whatever text they sit in: a mail server or a library repeats them. */
    private static function redactContacts(string $text): string
    {
        $part = '[^\s<>()\[\]{}",;:@\/\\\\?&=#|]';
        $label = '[^\s<>()\[\]{}",;:\'@\/\\\\?&=#|.]';
        // The lookbehind and possessive quantifiers keep this linear on long text without an "@".
        $text = self::replace('/(?<!'.$part.')'.$part.'++@'.$label.'++(?:\.'.$label.'++)+/', self::REDACTED, $text);

        return self::replace('/(?<![A-Za-z0-9])(?<![0-9a-f]{4}-[0-9a-f]{4}-)(?:\+?63|0)[ .\-]?9\d{2}[ .\-]?\d{3}[ .\-]?\d{4}(?![A-Za-z0-9])/', self::REDACTED, $text);
    }

    /**
     * A QueryException message carries the SQL with its bindings inlined ("... SQL: insert ... values
     * (jane@example.com, ...)") and PostgreSQL's DETAIL line (the offending values). Neither may reach a
     * log or Sentry: keep the SQLSTATE and the error text, drop the connection, DETAIL and bindings.
     * With $sql (the statement with ? placeholders, from QueryException::getSql()) the shape is
     * "SQLSTATE[..]: ... (SQL: select ... where id = ?)".
     */
    public static function scrubQueryMessage(string $message, ?string $sql = null, bool $contacts = true): string
    {
        // First, whatever the error is: Laravel wraps any exception thrown during a query, not only database errors, and
        // the connection text after it holds the statement (with the bound values unless the connection masks them).
        $cut = strpos($message, '(Connection:');
        if ($cut !== false) {
            $message = rtrim(substr($message, 0, $cut));
        }
        if (str_contains($message, 'SQLSTATE[')) {
            $message = self::replace('/\R\s*(?:DETAIL|CONTEXT|HINT|LINE \d+):.*$/s', '', $message);
            // "invalid input syntax for type uuid: "<user input>"" repeats the input.
            $message = self::replace('/(invalid input syntax for type [a-z0-9 ]+):.*$/si', '$1', $message);
            // 'value "<user input>" is out of range for type integer': no colon before the quote.
            $message = self::replace('/\bvalue ".*" is out of range/s', 'value "'.self::REDACTED.'" is out of range', $message);
            // Any quoted value after a colon in the error text ("...for enum x: "value"") is user data. The value may
            // itself hold quotes or line breaks, so everything from there on goes.
            $at = strpos($message, 'ERROR:');
            if ($at !== false) {
                $message = substr($message, 0, $at + 6).self::replace('/:\s*".*$/s', ': "'.self::REDACTED.'"', substr($message, $at + 6));
            }
        }
        $message = rtrim($contacts ? self::redactContacts($message) : $message);

        return $sql === null ? $message : $message.' (SQL: '.$sql.')';
    }

    /**
     * Replaces every Throwable in a log context (at any depth) by a scrubbed, argument-free description, because
     * the log formatter would otherwise serialize the raw message (a QueryException has its bindings inlined) and
     * the trace with its call arguments (phone numbers, tokens, clinical text passed to the failing function).
     * The causes (getPrevious) are walked too, so a RuntimeException wrapping a QueryException is just as safe.
     *
     * @param  array<mixed>  $context
     * @return array<mixed>
     */
    private static function flattenThrowables(array $context): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof \Throwable) {
                $context[$key] = self::describeThrowable($value);
            } elseif (is_array($value)) {
                $context[$key] = self::flattenThrowables($value);
            }
        }

        return $context;
    }

    /** @return array<string, mixed> */
    private static function describeThrowable(\Throwable $e, int $depth = 0): array
    {
        $message = $e instanceof QueryException ? self::scrubQueryMessage($e->getMessage(), $e->getSql()) : self::scrubMessage($e->getMessage());

        return [
            'class' => $e::class,
            'message' => $message,
            'code' => $e->getCode(),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => self::traceWithoutArguments($e),
            // A cause chain is bounded: a cycle cannot loop and a long chain cannot flood the log.
            'previous' => $e->getPrevious() !== null && $depth < 10 ? self::describeThrowable($e->getPrevious(), $depth + 1) : null,
        ];
    }

    /**
     * "file:line Class::function" per frame and nothing else, as Monolog's normalizer does: never getTraceAsString,
     * which prints argument values. (zend.exception_ignore_args=On is set in the PHP images as a second layer.)
     */
    private static function traceWithoutArguments(\Throwable $e): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, 30) as $i => $frame) {
            $lines[] = '#'.$i.' '.($frame['file'] ?? '[internal]').':'.($frame['line'] ?? '?').' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
        }

        return implode("\n", $lines);
    }

    /** A value known to be a URL or path: everything after "?" or "#" goes, except the safe parameters. */
    public static function scrubUrl(string $url): string
    {
        $at = strcspn($url, '?#');
        if ($at === strlen($url)) {
            return $url;
        }

        $query = $url[$at] === '?' ? self::safeQueryString(explode('#', substr($url, $at + 1), 2)[0]) : '';

        return substr($url, 0, $at).($query === '' ? '' : '?'.$query);
    }

    /** The allow-listed pairs of a query string; everything else (typed search and HMO text) is dropped. */
    public static function safeQueryString(string $query): string
    {
        $safe = array_filter(explode('&', $query), function (string $pair): bool {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];

            return in_array($name, self::SAFE_QUERY_PARAMS, true) && preg_match('/^\d{1,6}$/D', $value) === 1;
        });

        return implode('&', $safe);
    }

    public static function scrubMessage(string $message, bool $contacts = true): string
    {
        $message = self::scrubQueryMessage($message, contacts: $contacts);
        // Query strings of URLs and paths inside free text. A "?" after a space, "(", "=" or "," is an SQL placeholder.
        $message = self::replace(
            '~(?<=[\w/%.\-\]}])\?[^\s"\'<>)]+~',
            fn (array $m): string => ($safe = self::safeQueryString(substr($m[0], 1))) === '' ? '' : '?'.$safe,
            $message,
        );
        $message = self::replace('/\b(Bearer|Basic)\s+[A-Za-z0-9\-\._~\+\/=|]+/i', '$1 '.self::REDACTED, $message);

        $messageKeys = array_diff(self::SENSITIVE_KEYS, self::EXACT_ONLY_KEYS);
        $message = self::replaceValues(array_intersect($messageKeys, self::FREE_TEXT_KEYS), '[^,;&}\r\n]+', $message);

        // The lookahead leaves "Authorization: Bearer [REDACTED]" to the rule above.
        return self::replaceValues(array_diff($messageKeys, self::FREE_TEXT_KEYS), '[^\s,&;}]+', $message);
    }

    /**
     * "key=value" and "key: value" for these keys; `$unquoted` says how far a value without quotes runs.
     *
     * @param  array<string>  $keys
     */
    private static function replaceValues(array $keys, string $unquoted, string $message): string
    {
        $keys = implode('|', array_map(fn (string $k) => preg_quote($k, '/'), $keys));

        return self::replace('/(["\']?\b(?:'.$keys.')\b["\']?\s*[:=]\s*+)(?!(?:Bearer|Basic)\s)("[^"]*"|\'[^\']*\'|'.$unquoted.')/i', '$1'.self::REDACTED, $message);
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive) {
                return true;
            }

            if (! in_array($sensitive, self::EXACT_ONLY_KEYS, true) && str_ends_with($normalized, '_'.$sensitive)) {
                return true;
            }
        }

        return false;
    }
}
