<?php

namespace Tests;

use App\Modules\Discovery\Services\SearchIndexer;
use App\Shared\Contracts\SearchEngine;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\InMemorySearchEngine;

abstract class TestCase extends BaseTestCase
{
    /** Takes the test-run lock before any migration (RefreshDatabase runs in setUp, after this). */
    public function createApplication()
    {
        $app = parent::createApplication();
        acquire_test_run_lock();

        return $app;
    }

    /** Every successful answer is held against the published contract (review book8 A-2). */
    protected function createTestResponse($response, $request)
    {
        $found = contract_mismatches($request, $response);
        if ($found !== []) {
            if (($log = getenv('CONTRACT_COLLECT')) !== false) {
                file_put_contents($log, implode("\n", $found)."\n", FILE_APPEND | LOCK_EX);
            } else {
                $this->fail("The answer does not match openapi.json:\n".implode("\n", $found));
            }
        }

        return parent::createTestResponse($response, $request);
    }

    protected function setUp(): void
    {
        parent::setUp();
        // No test reaches a real search engine unless it binds one itself (the live search tests).
        $this->app->instance(SearchEngine::class, new InMemorySearchEngine);
        SearchIndexer::forgetInstalled();
    }
}
