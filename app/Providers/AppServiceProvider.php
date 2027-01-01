<?php

namespace App\Providers;

use Exception;
use App\Localkit\OTA;
use App\Localkit\Settings as LocalkitSettings;
use App\Management\Ptz;
use App\Management\Rtsp;
use App\Management\S6;
use App\Homeassistant\Settings as HomeassistantSettings;
use App\Integrations\IntegrationDispatcher;
use App\Models\User;
use App\MQTT\Broker;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Shared, so everything in a process publishes over the connection it listens on.
        $this->app->singleton('mqtt.devices', fn () => new Broker('localkit'));
        $this->app->singleton('mqtt.homeassistant', fn () => new Broker('homeassistant'));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

        if(config('petkit.bypass_auth')) {
            try {
                $user = User::all()->first();

                if(is_null($user)) {
                    throw new Exception('You need to create a User');
                }

                Auth::loginUsingId($user->id);
            } catch (Exception $e) {}
        }
        Arr::macro('mergeRecursiveDistinct', function (array $array1, array $array2) {
            $merged = $array1;

            foreach ($array2 as $key => $value) {
                if (is_array($value) && isset($merged[$key]) && is_array($merged[$key])) {
                    $merged[$key] = Arr::mergeRecursiveDistinct($merged[$key], $value);
                } else {
                    $merged[$key] = $value;
                }
            }

            return $merged;
        });

        $this->app->bind(S6::class, function () {
            return new S6();
        });

        $this->app->bind(Rtsp::class, function () {
            return new Rtsp();
        });

        $this->app->bind(Ptz::class, fn() => new Ptz());

        $this->app->bind(OTA::class, fn() => new OTA());

        Event::subscribe(IntegrationDispatcher::class);

        // Panel-edited settings (System -> Configuration) override the config defaults.
        LocalkitSettings::apply();
        HomeassistantSettings::apply();

        // Trusted only when asked for: the shipped image terminates TLS itself
        // and sets HTTPS, so trusting forwarded headers by default would let
        // any client claim its connection is secure. A panel behind another
        // reverse proxy opts in with LOCALKIT_TRUSTED_PROXIES - and must, or
        // the https redirect/hint never sees the proxy's X-Forwarded-Proto.
        if (filled($proxies = config('localkit.https.trusted_proxies'))) {
            TrustProxies::at($proxies);
        }
    }
}
