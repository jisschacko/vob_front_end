<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No real secret is ever stored in the repo: throwaway values are made fresh for every test run.
        config([
            'admin_api.base_url' => 'https://admin.test/api/v1',
            'admin_api.hmac_secret' => base64_encode(random_bytes(48)),
            'admin_api.retry_sleep_ms' => 0,
        ]);
    }

    public function createApplication()
    {
        // The app key encrypts the session; there is no .env in CI, so use a throwaway key for this process only.
        $_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
        putenv('APP_KEY='.$_ENV['APP_KEY']);

        $app = parent::createApplication();

        // RefreshDatabase wipes the database it runs against. If the configuration is cached (php artisan config:cache / optimize) the test
        // settings in phpunit.xml are ignored and the tests would run on the real database, so stop before anything is touched.
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Refusing to run: the tests would use the real database ('.config('database.default').'). Run `php artisan config:clear` first.');
        }

        return $app;
    }
}
