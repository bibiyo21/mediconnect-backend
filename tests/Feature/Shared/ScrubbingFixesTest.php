<?php

use App\Modules\Notifications\Services\MailConfigGuard;
use App\Shared\Logging\RedactSensitiveData;
use App\Shared\Logging\SentryScrubber;
use App\Shared\Search\TypesenseEngine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Monolog\Level;
use Monolog\LogRecord;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\UserDataBag;
use Typesense\Client;

/* Phase 7 review of the Sentry and log scrubbing fix (N1 to N7). Synthetic data only. */

/** Everything an exception leaves behind: the Sentry event (with and without the hint) and the log record. */
function scrub_sinks(Throwable $e): string
{
    $sent = '';
    foreach ([EventHint::fromArray(['exception' => $e]), null] as $hint) {
        $event = Event::createEvent();
        $bags = [];
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $bags[] = new ExceptionDataBag($x);
        }
        $event->setExceptions($bags);
        foreach (SentryScrubber::beforeSend($event, $hint)->getExceptions() as $bag) {
            $sent .= $bag->getValue()."\n";
        }
    }
    $record = (new RedactSensitiveData)(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $e->getMessage(), ['exception' => $e]));

    return $sent.json_encode([$record->message, $record->context], JSON_UNESCAPED_SLASHES);
}

it('never writes bound values into a query exception, on either connection', function () {
    expect(config('database.connections.pgsql.mask_bindings_in_exception_messages'))->toBeTrue()
        ->and(config('database.connections.pgsql_owner.mask_bindings_in_exception_messages'))->toBeTrue();

    try {
        DB::select('select ?::text, ?::text', ['ZZTYPED', []]); // a coding slip: PHP, not the database, fails
        $this->fail('the query should not run');
    } catch (QueryException $e) {
        expect($e->getMessage())->toContain('Array to string conversion')->not->toContain('ZZTYPED');
        expect(scrub_sinks($e))->not->toContain('ZZTYPED');
    }
});

it('cuts the statement off a non-database error too, bare and as a previous exception', function () {
    $e = new QueryException('pgsql', 'insert into t (a, b) values (?, ?)', ['ZZTYPED', 'x'], new ErrorException('Array to string conversion'));
    expect($e->getMessage())->toContain('ZZTYPED');

    foreach ([$e, new RuntimeException('import failed', 0, $e)] as $thrown) {
        expect(scrub_sinks($thrown))->toContain('Array to string conversion')->not->toContain('ZZTYPED');
    }
});

it('redacts email addresses and mobile numbers in any text', function (string $contact) {
    $smtp = new RuntimeException('Expected response code "250" but got code "550", with message "550 5.1.1 <'.$contact.'>: Recipient address rejected"');
    $out = scrub_sinks(new RuntimeException('Email "'.$contact.'" does not comply with addr-spec of RFC 2822.', 0, $smtp));

    expect($out)->not->toContain($contact)->not->toContain('ZZTYPED')->toContain('550 5.1.1')->toContain('does not comply');
})->with(['ZZTYPED@example.com', 'ZZTYPED.o\'x+tag@mail.example.com.ph', '+639171234567', '09171234567', '639171234567', '+63 917 123 4567', '0917-123-4567']);

it('keeps ids, times and amounts', function () {
    $text = 'visit 01920000-0917-7123-8456-639171234567 at 2027-03-08T09:00:00Z, 6500 centavos, class@anonymous';

    expect(RedactSensitiveData::scrubMessage($text))->toBe($text);
});

it('redacts PostgreSQL texts that quote the value', function (string $error, string $expected) {
    $message = 'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  '.$error;

    expect(RedactSensitiveData::scrubMessage($message))->toBe('SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  '.$expected);
})->with([
    ['value "ZZTYPED" is out of range for type integer', 'value "[REDACTED]" is out of range for type integer'],
    ['invalid input value for enum k: "a"ZZTYPED"', 'invalid input value for enum k: "[REDACTED]"'],
    ["invalid input value for enum k: \"a\nZZTYPED\"", 'invalid input value for enum k: "[REDACTED]"'],
    ['duplicate key value violates unique constraint "users_email_unique"', 'duplicate key value violates unique constraint "users_email_unique"'],
]);

it('redacts the whole of a name or free text written as key=value', function () {
    expect(RedactSensitiveData::scrubMessage('member_name=Juan ZZTYPED, hmo_id=5'))->toBe('member_name=[REDACTED], hmo_id=5')
        ->and(RedactSensitiveData::scrubMessage('diagnosis: ZZTYPED more ZZTYPED; step=2'))->toBe('diagnosis: [REDACTED]; step=2')
        ->and(RedactSensitiveData::scrubMessage('password=hunter2 for user 5'))->toBe('password=[REDACTED] for user 5');
});

it('keeps contacts in audit data, which stays on the platform', function () {
    expect(RedactSensitiveData::scrubArray(['contact_email' => 'clinic@example.com', 'contact_phone' => '+639171234567'], contacts: false))
        ->toBe(['contact_email' => 'clinic@example.com', 'contact_phone' => '+639171234567']);
});

it('returns nothing of the text when a pattern cannot run', function () {
    $was = [ini_get('pcre.backtrack_limit'), ini_get('pcre.jit')];
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '0');

    try {
        $out = RedactSensitiveData::scrubMessage('unique text for a failing pattern, password=ZZTYPED');
        $query = RedactSensitiveData::scrubQueryMessage('SQLSTATE[23505]: another failing one ERROR:  x: "ZZTYPED"');
    } finally {
        ini_set('pcre.backtrack_limit', (string) $was[0]);
        ini_set('pcre.jit', (string) $was[1]);
    }

    expect($out.$query)->not->toContain('ZZTYPED');
});

it('drops the user from a Sentry event and never sends bindings on spans', function () {
    $event = Event::createEvent();
    $event->setUser(UserDataBag::createFromUserIdentifier('ZZTYPED'));

    expect(SentryScrubber::beforeSend($event)->getUser())->toBeNull()
        ->and(file_get_contents(config_path('sentry.php')))->not->toContain('SENTRY_TRACE_SQL_BINDINGS_ENABLED');
});

it('refuses the log mailer in production', function () {
    MailConfigGuard::assertSafe('local', 'log');
    MailConfigGuard::assertSafe('production', 'smtp');

    expect(fn () => MailConfigGuard::assertSafe('production', 'log'))->toThrow(RuntimeException::class, 'refused in production');
});

it('keeps the search server\'s own text out of a refused synonym set', function () {
    Http::fake(['*' => Http::response(['message' => 'Could not parse ZZTYPED'], 400)]);
    $engine = new TypesenseEngine(new Client(['api_key' => 'k', 'nodes' => [['host' => 'search.test', 'port' => '8108', 'protocol' => 'http']]]), 'http://search.test', 'k');

    try {
        $engine->putSynonymSet('s', []);
        $this->fail('the request should be refused');
    } catch (UnexpectedValueException $e) {
        expect($e->getMessage())->toContain('HTTP 400')->not->toContain('ZZTYPED')->and($e->getPrevious())->toBeNull();
    }
});
