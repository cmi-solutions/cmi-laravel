<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Tests\Fixtures;

final class GetCallbackTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cmi.support_get_method', true);
        $app['config']->set('cmi.routes.prefix', 'payments/cmi');
    }

    public function testGetCallbackOnACustomPrefix(): void
    {
        $query = http_build_query(Fixtures::approvedCallback(), '', '&', PHP_QUERY_RFC3986);

        self::assertSame('ACTION=POSTAUTH', $this->get('/payments/cmi/callback?' . $query)->getContent());
        self::assertSame('http://localhost/payments/cmi/callback', route('cmi.callback'));
    }
}
