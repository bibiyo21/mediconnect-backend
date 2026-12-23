<?php

namespace App\Modules\Video\Providers;

use App\Modules\Video\Contracts\VideoProviderInterface;
use App\Modules\Video\Gateways\DisabledVideoProvider;
use App\Modules\Video\Gateways\FakeVideoProvider;
use Illuminate\Support\ServiceProvider;

/** Video (increment 8-1). No real provider yet (D-06): the fake adapter in local and testing, otherwise disabled. No routes. */
final class VideoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(VideoProviderInterface::class, function () {
            if (config('video.driver') !== 'fake' || ! $this->app->environment('local', 'testing')) {
                return new DisabledVideoProvider;
            }

            return new FakeVideoProvider(hash_hmac('sha256', 'fake-video', (string) config('app.key')), (int) config('video.webhook_tolerance_seconds'));
        });
    }
}
