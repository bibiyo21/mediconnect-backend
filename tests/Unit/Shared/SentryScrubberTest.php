<?php

use App\Shared\Logging\RedactSensitiveData;
use App\Shared\Logging\SentryScrubber;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Options;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Stacktrace;
use Sentry\Tracing\Span;

it('drops request bodies and cookies and redacts headers, URLs and messages', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://api.example.ph/v1/x?token=abc123',
        'data' => ['diagnosis' => 'clinical text', 'membership_number' => 'M-1'],
        'cookies' => ['mediconnect_session' => 'secret-session'],
        'headers' => ['Authorization' => 'Bearer tok', 'Accept' => 'application/json'],
    ]);
    $event->setExtra(['password' => 'hunter2', 'step' => 3]);
    $event->setMessage('failed for otp_code=123456');
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('SQL error password=hunter2'))]);

    $out = SentryScrubber::beforeSend($event);
    $request = $out->getRequest();

    expect($request)->not->toHaveKey('data')->not->toHaveKey('cookies')
        ->and($request['headers'])->toBe(['Authorization' => '[REDACTED]', 'Accept' => 'application/json'])
        ->and($request['url'])->not->toContain('abc123')
        ->and($out->getExtra())->toBe(['password' => '[REDACTED]', 'step' => 3])
        ->and($out->getMessage())->not->toContain('123456')
        ->and($out->getExceptions()[0]->getValue())->not->toContain('hunter2');
});

it('scrubs breadcrumbs', function () {
    $crumb = new Breadcrumb('info', 'default', 'log', 'login password=hunter2', ['token' => 'abc', 'n' => 1]);

    $out = SentryScrubber::beforeBreadcrumb($crumb);

    expect($out->getMessage())->not->toContain('hunter2')
        ->and($out->getMetadata())->toBe(['token' => '[REDACTED]', 'n' => 1]);
});

it('never sends personal data or SQL bindings', function () {
    expect(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse()
        ->and(config('sentry.before_send'))->toBe([SentryScrubber::class, 'beforeSend']);
});

it('keeps only numeric paging parameters of a query string', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://api.example.ph/api/v1/hmos/search?q=ZZTYPED&page=2',
        'query_string' => 'q=ZZTYPED&page=2&per_page=ZZTYPED',
        'headers' => ['Referer' => ['https://app.example.ph/search?q=ZZTYPED raw ZZTYPED#ZZTYPED']],
    ]);

    $request = SentryScrubber::beforeSend($event)->getRequest();

    expect($request['url'])->toBe('https://api.example.ph/api/v1/hmos/search?page=2')
        ->and($request['query_string'])->toBe('page=2')
        ->and($request['headers']['Referer'])->toBe(['https://app.example.ph/search']);
});

it('leaves SQL placeholders and questions alone', function (string $text) {
    expect(RedactSensitiveData::scrubMessage($text))->toBe($text);
})->with(['select * from a where b = ? and c in (?, ?) limit ?', 'Are you sure? Yes']);

it('removes typed text from breadcrumbs, spans, contexts, tags and the transaction name', function () {
    $data = [
        'url' => '/search?q=ZZTYPED',
        'from' => '/a?q=ZZTYPED',
        'http.query' => 'q=ZZTYPED',
        'http.fragment' => 'ZZTYPED',
        'url.full' => 'http://search:8108/x?q=ZZTYPED',
        'input' => 'hmo:x ZZTYPED',
        'exception' => new RuntimeException('ZZTYPED'),
    ];
    $span = new Span;
    $span->setDescription('GET http://search:8108/x?q=ZZTYPED');
    $span->setData($data);
    $span->setTags(['url' => '/x?q=ZZTYPED']);

    $event = Event::createTransaction();
    $event->setSpans([$span]);
    $event->setTransaction('/search?q=ZZTYPED');
    $event->setContext('trace', ['data' => $data]);
    $event->setTags(['url' => '/x?q=ZZTYPED']);
    $event->setMessage('failed %s', ['/x?q=ZZTYPED'], 'failed /x?q=ZZTYPED');
    $event->setBreadcrumb([new Breadcrumb('info', 'default', 'http', 'GET /x?q=ZZTYPED', $data)]);

    $out = SentryScrubber::beforeSendTransaction($event);

    $sent = (new PayloadSerializer(new Options))->serialize($out);
    $error = Event::createEvent();
    $error->setBreadcrumb($out->getBreadcrumbs());
    $error->setContext('trace', $out->getContexts()['trace']);
    $error->setMessage((string) $out->getMessage(), $out->getMessageParams(), $out->getMessageFormatted());

    expect($sent.(new PayloadSerializer(new Options))->serialize($error))->not->toContain('ZZTYPED');
});

it('never sends stack-frame variables', function () {
    $frames = fn () => new Stacktrace([new Frame('search', 'a.php', 1, vars: ['memberName' => 'ZZTYPED'])]);
    $exception = new ExceptionDataBag(new RuntimeException('boom'), $frames());
    $event = Event::createEvent();
    $event->setExceptions([$exception]);
    $event->setStacktrace($frames());

    $out = SentryScrubber::beforeSend($event);

    expect($out->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars())->toBe([])
        ->and($out->getStacktrace()->getFrames()[0]->getVars())->toBe([]);
});

it('keeps typed text out of application logs', function () {
    $record = (new RedactSensitiveData)(new LogRecord(
        new DateTimeImmutable,
        'testing',
        Level::Error,
        'GET http://search:8108/x?q=ZZTYPED failed',
        ['url' => '/x?q=ZZTYPED', 'q' => 'ZZTYPED', 'exception' => new RuntimeException('cURL error for /x?q=ZZTYPED')],
    ));

    expect(json_encode([$record->message, $record->context]))->not->toContain('ZZTYPED');
});

it('writes stderr logs as JSON', function () {
    expect(config('logging.channels.stderr.formatter'))->toBe(JsonFormatter::class);
});

it('keeps the signed-in account header and the deletion receipt away from Sentry (review 6P-2 s-1)', function () {
    $event = Event::createEvent();
    $event->setRequest(['url' => 'https://api.example.test/api/v1/auth/me', 'headers' => ['X-Account-Id' => ['01900000-0000-7000-8000-000000000001'], 'x-account-id' => ['01900000-0000-7000-8000-000000000001']]]);
    $event->setExtra(['receipt' => '5f0c1b52-5d9a-4a0e-9b1e-2f2d6f1a7c11']);

    $sent = SentryScrubber::beforeSend($event);

    expect($sent->getRequest()['headers'])->toBe(['X-Account-Id' => '[REDACTED]', 'x-account-id' => '[REDACTED]'])
        ->and($sent->getExtra())->toBe(['receipt' => '[REDACTED]']);
});
