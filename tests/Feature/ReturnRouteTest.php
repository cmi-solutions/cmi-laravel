<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Laravel\Events\CustomerReturned;
use CMI\Tests\Fixtures;
use Illuminate\Support\Facades\Event;

final class ReturnRouteTest extends TestCase
{
    public function testOkReturnRedirectsToTheShopWithTheOrder(): void
    {
        Event::fake();

        $response = $this->postRaw('/cmi/ok', Fixtures::approvedCallback());

        $response->assertStatus(303);
        $response->assertRedirect('http://localhost/checkout/success?oid=123ABC');
        Event::assertDispatched(CustomerReturned::class, static fn (CustomerReturned $e): bool => $e->ok && $e->result->success);
    }

    public function testFailReturn(): void
    {
        Event::fake();

        $this->postRaw('/cmi/fail', Fixtures::declinedCallback())
            ->assertStatus(303)
            ->assertRedirect('http://localhost/checkout/failed?oid=' . Fixtures::declinedCallback()['oid']);
        Event::assertDispatched(CustomerReturned::class, static fn (CustomerReturned $e): bool => !$e->ok && !$e->result->success);
    }

    public function testUnsignedReturnIsNotTrusted(): void
    {
        Event::fake();

        $this->postRaw('/cmi/ok', [...Fixtures::approvedCallback(), 'HASH' => 'forged'])
            ->assertStatus(303)
            ->assertRedirect('http://localhost/checkout/success');
        Event::assertNotDispatched(CustomerReturned::class);
    }

    public function testReturnIsNotBlockedByCsrf(): void
    {
        // CMI posts the browser back cross-site: no CSRF token, no session.
        $this->postRaw('/cmi/ok', Fixtures::approvedCallback())->assertStatus(303);
    }
}
