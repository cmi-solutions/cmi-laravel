<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Laravel\CmiServiceProvider;
use CMI\Laravel\Facades\CMI;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CmiServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['CMI' => CMI::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cmi.client_id', '600200127');
        $app['config']->set('cmi.store_key', 'TEST1234');
        $app['config']->set('cmi.confirmation_mode', 'auto');
        $app['config']->set('cmi.return.ok_url', '/checkout/success');
        $app['config']->set('cmi.return.fail_url', '/checkout/failed');
        $app['config']->set('cmi.api.username', 'api_user');
        $app['config']->set('cmi.api.password', 'S3cret-API-Passw0rd!');
    }

    /**
     * Post fields the way CMI does: a raw application/x-www-form-urlencoded body.
     *
     * @param array<string, string> $fields
     */
    protected function postRaw(string $uri, array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'POST',
            $uri,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($fields, '', '&', PHP_QUERY_RFC1738),
        );
    }
}
