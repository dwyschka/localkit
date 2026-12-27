<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The panel answers on http and https of the same host. Over https the session
 * cookie is Secure, and a browser holding it would neither send it over http
 * nor let http replace it - so the two must not share a name, or every form
 * over http fails with "This page has expired".
 */
class SessionCookieTest extends TestCase
{
    use RefreshDatabase;

    private function sessionCookie(TestResponse $response): array
    {
        $names = array_map(fn ($cookie) => [$cookie->getName(), $cookie->isSecure()], $response->headers->getCookies());

        return array_values(array_filter($names, fn ($cookie) => str_contains($cookie[0], 'session')));
    }

    public function test_http_and_https_use_different_session_cookies(): void
    {
        $name = config('session.cookie');

        $http = $this->get('http://petkit.lan/login');
        $https = $this->get('https://petkit.lan/login');

        $this->assertSame([[$name, false]], $this->sessionCookie($http));
        $this->assertSame([[$name . '_secure', true]], $this->sessionCookie($https));
    }
}
