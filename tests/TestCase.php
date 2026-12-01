<?php

namespace Tests;

use App\Jobs\GenerateProfileImageJob;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        Storage::fake('public');
        Http::preventStrayRequests();
        Bus::fake([GenerateProfileImageJob::class]);
    }
}
