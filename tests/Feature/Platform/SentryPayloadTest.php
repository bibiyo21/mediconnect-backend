<?php

use App\Shared\Logging\SentryScrubber;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Sentry\Event;
use Sentry\Laravel\ServiceProvider;
use Sentry\Laravel\Tracing\ServiceProvider as TracingServiceProvider;
use Sentry\Options;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * End to end through the real SDK with a transport that keeps the payloads: nothing is sent.
 * The typed text must be in none of them, even with PHP keeping call arguments in traces.
 */
final class SentryCapturingTransport implements TransportInterface
{
    /** @var list<string> */
    public array $payloads = [];

    public function send(Event $event): Result
    {
        $this->payloads[] = (new PayloadSerializer(new Options))->serialize($event);

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}

// Built at run time: stack traces quote the source around each frame, so the literal must not be in this file.
function sentryTyped(): string
{
    return implode('', ['ZZ', 'TYPED']);
}

function sentryPayloadFail(string $memberName): never
{
    Log::warning('lookup failed for /search?q='.$memberName, ['url' => '/x?q='.$memberName]);

    throw new RuntimeException('upstream failed: http://search:8108/x?q='.$memberName);
}

final class SentryPayloadJob implements ShouldQueue
{
    use Dispatchable;

    public function __construct(private readonly string $typed) {}

    public function handle(): void
    {
        sentryPayloadFail($this->typed);
    }
}

beforeEach(function () {
    $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $this->transport = new SentryCapturingTransport;
    config([
        'sentry.dsn' => 'https://public@sentry.invalid/1',
        'sentry.traces_sample_rate' => 1.0,
        'sentry.transport' => $this->transport,
    ]);
    app()->forgetInstance(HubInterface::class);
    foreach ([ServiceProvider::class, TracingServiceProvider::class] as $class) {
        $provider = new $class(app());
        $provider->register();
        app()->call([$provider, 'boot']);
    }
});

afterEach(fn () => ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs));

function expectNoTypedText(SentryCapturingTransport $transport): void
{
    $sent = implode("\n", $transport->payloads);

    expect($sent)->toContain('upstream failed')->toContain('"type":"transaction"')->not->toContain(sentryTyped());
}

it('keeps typed text out of an HTTP error and its trace', function () {
    Route::middleware('api')->get('/api/v1/sentry-probe', fn () => sentryPayloadFail((string) request('q')));

    $this->getJson('/api/v1/sentry-probe?q='.sentryTyped(), ['Referer' => 'https://app.example.ph/find?q='.sentryTyped()])->assertStatus(500);
    app()->terminate();

    expectNoTypedText($this->transport);
});

it('keeps typed text out of a failed job', function () {
    $transaction = \Sentry\startTransaction(new TransactionContext('job-probe'));
    app(HubInterface::class)->setSpan($transaction);

    try {
        SentryPayloadJob::dispatchSync(sentryTyped());
    } catch (RuntimeException $e) {
        report($e);
    }
    $transaction->finish();

    expectNoTypedText($this->transport);
});

it('keeps typed text out of a failed console command', function () {
    Artisan::command('sentry:probe {typed}', fn () => sentryPayloadFail($this->argument('typed')));
    $transaction = \Sentry\startTransaction(new TransactionContext('console-probe'));
    app(HubInterface::class)->setSpan($transaction);

    try {
        // The console kernel, not Artisan::call, so the command events carry the argv as they do in production.
        app(Kernel::class)->handle(new ArgvInput(['artisan', 'sentry:probe', sentryTyped()]), new NullOutput);
    } catch (RuntimeException $e) {
        report($e);
    }
    $transaction->finish();

    expectNoTypedText($this->transport);
});

it('is wired to the scrubber', function () {
    expect(app(HubInterface::class)->getClient()?->getOptions()->getBeforeSendCallback())
        ->toBe([SentryScrubber::class, 'beforeSend']);
});
