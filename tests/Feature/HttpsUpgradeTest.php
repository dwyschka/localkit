<?php

namespace Tests\Feature;

use App\Localkit\HttpsUpgrade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The "you are on plain HTTP" hint's link.
 *
 * It has to point at the same page - path and query, not the dashboard - and at
 * a port that actually answers. The reference deployment publishes 8080:80 and
 * 8081:443, so a bare scheme swap would produce https://host:8080 and fail;
 * LOCALKIT_HTTPS_PORT exists for exactly that and is set to 8081 there.
 *
 * Most requests here are built by hand rather than through $this->get(), because
 * what matters is the scheme and port the framework sees, and a request that
 * claims to be secure is easier to trust than a TLS server in a test. The last
 * four go through the panel itself, to check the hint is actually rendered (and
 * gone) where a browser would see it.
 */
class HttpsUpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['localkit.https.port' => null]);
    }

    private function request(string $uri, string $host = 'petkit.lan:8080'): Request
    {
        return Request::create('http://'.$host.$uri, 'GET');
    }

    public function test_https_requests_get_no_hint(): void
    {
        $request = Request::create('https://petkit.lan/', 'GET');

        $this->assertTrue($request->isSecure());
        $this->assertNull(HttpsUpgrade::urlFor($request));
    }

    public function test_the_reference_deployment_links_to_the_configured_https_port(): void
    {
        // docker-compose.yml publishes 8080:80 and 8081:443, and sets this to
        // match; the request itself arrived on 8080.
        config(['localkit.https.port' => 8081]);

        $this->assertSame(
            'https://petkit.lan:8081/devices?page=2&filter=t4',
            HttpsUpgrade::urlFor($this->request('/devices?page=2&filter=t4'))
        );
    }

    public function test_without_a_configured_port_a_standard_port_is_left_out(): void
    {
        $this->assertSame(
            'https://petkit.lan/devices?page=2',
            HttpsUpgrade::urlFor($this->request('/devices?page=2', 'petkit.lan'))
        );
    }

    public function test_without_a_configured_port_a_non_standard_port_is_kept(): void
    {
        // The symmetric mapping (8443:443 and the like) needs no configuration:
        // whatever the browser used is where the https side is.
        $this->assertSame(
            'https://petkit.lan:8443/devices',
            HttpsUpgrade::urlFor($this->request('/devices', 'petkit.lan:8443'))
        );
    }

    public function test_the_current_path_and_query_are_kept(): void
    {
        config(['localkit.https.port' => 8081]);

        $this->assertSame(
            'https://petkit.lan:8081/devices/42/edit?tab=advanced',
            HttpsUpgrade::urlFor($this->request('/devices/42/edit?tab=advanced'))
        );
    }

    public function test_the_root_of_the_panel_links_to_the_root(): void
    {
        config(['localkit.https.port' => 8081]);

        $this->assertSame('https://petkit.lan:8081/', HttpsUpgrade::urlFor($this->request('/')));
    }

    public function test_the_configured_port_can_turn_the_hint_off(): void
    {
        config(['localkit.https.port' => 0]);

        $this->assertFalse(HttpsUpgrade::enabled());
        $this->assertNull(HttpsUpgrade::urlFor($this->request('/devices')));
    }

    public function test_a_loopback_panel_gets_no_hint(): void
    {
        config(['localkit.https.port' => 8081]);

        foreach (['localhost', '127.0.0.1', '[::1]'] as $host) {
            $this->assertNull(
                HttpsUpgrade::urlFor($this->request('/', $host.':8080')),
                "$host should not be offered a certificate warning"
            );
        }
    }

    public function test_a_forwarded_https_request_gets_no_hint(): void
    {
        config(['localkit.https.port' => 8081]);

        // What a reverse proxy sends when it terminates TLS: the connection
        // reaches PHP over http, but is secure as far as the browser is
        // concerned. Only consulted when TrustProxies trusts the caller - see
        // bootstrap/app.php and LOCALKIT_TRUSTED_PROXIES - which is what the
        // trusted proxy call below stands in for.
        $request = $this->request('/devices');
        $request->setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);
        $request->headers->set('X-Forwarded-Proto', 'https');

        $this->assertTrue($request->isSecure());
        $this->assertNull(HttpsUpgrade::urlFor($request));
    }

    public function test_the_panel_shows_the_hint_when_reached_over_http(): void
    {
        config(['localkit.https.port' => 8081, 'petkit.bypass_auth' => false]);

        $this->actingAs(User::factory()->create());

        $response = $this->get('http://petkit.lan:8080/devices?page=2');

        $response->assertOk();
        $response->assertSee('This panel is open over plain HTTP', false);
        // The same page, not the dashboard - and on the https port, not the one
        // the request came in on.
        $response->assertSee('https://petkit.lan:8081/devices?page=2', false);
    }

    public function test_the_panel_says_nothing_over_https(): void
    {
        config(['localkit.https.port' => 8081, 'petkit.bypass_auth' => false]);

        $this->actingAs(User::factory()->create());

        $response = $this->get('https://petkit.lan:8081/devices');

        $response->assertOk();
        $response->assertDontSee('This panel is open over plain HTTP', false);
    }

    public function test_a_dismissed_hint_stays_dismissed_for_the_session(): void
    {
        config(['localkit.https.port' => 8081, 'petkit.bypass_auth' => false]);

        $this->actingAs(User::factory()->create());

        $this->post('http://petkit.lan:8080/https-hint/dismiss', ['return' => '/devices?page=2'])
            ->assertRedirect('http://petkit.lan:8080/devices?page=2');

        $this->get('http://petkit.lan:8080/devices?page=2')
            ->assertOk()
            ->assertDontSee('This panel is open over plain HTTP', false);
    }

    public function test_the_dismissal_ignores_a_redirect_to_another_host(): void
    {
        $this->post('http://petkit.lan:8080/https-hint/dismiss', ['return' => '//evil.example/'])
            ->assertRedirect('http://petkit.lan:8080');
    }
}
