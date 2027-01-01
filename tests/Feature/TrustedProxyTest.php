<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression test for #138: LOCALKIT_TRUSTED_PROXIES must be applied once the
 * config is loaded, otherwise a TLS-terminating reverse proxy's
 * X-Forwarded-Proto is ignored and the panel redirects to https forever.
 */
class TrustedProxyTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('LOCALKIT_TRUSTED_PROXIES=127.0.0.0/8');
        $_ENV['LOCALKIT_TRUSTED_PROXIES'] = '127.0.0.0/8';
        $_SERVER['LOCALKIT_TRUSTED_PROXIES'] = '127.0.0.0/8';

        parent::setUp();

        config([
            'localkit.https.port' => null,
            'localkit.https.redirect' => true,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('LOCALKIT_TRUSTED_PROXIES');
        unset($_ENV['LOCALKIT_TRUSTED_PROXIES'], $_SERVER['LOCALKIT_TRUSTED_PROXIES']);
    }

    public function test_a_trusted_proxy_with_forwarded_https_is_not_redirected(): void
    {
        Route::get('/_trusted-proxy-probe', fn (Request $request) => response()->json([
            'secure' => $request->isSecure(),
            'asset' => asset('app.css'),
        ]));

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localkit.example/_trusted-proxy-probe')
            ->assertOk()
            ->assertJson([
                'secure' => true,
                'asset' => 'https://localkit.example/app.css',
            ]);

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localkit.example/login')
            ->assertOk();
    }
}
