<?php

namespace App\Providers\Filament;

use App\Http\Middleware\RedirectPanelToHttps;
use Filament\Pages\Dashboard;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PetkitPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        // Filament otherwise versions app assets with its own package version.
        $assetFiles = [
            'css/petkit-activities.css',
            'css/petkit-timeline.css',
            'css/petkit-activity-detail.css',
            'css/petkit-event-counts.css',
            'js/petkit-activities.js',
        ];
        FilamentAsset::appVersion(hash('sha256', implode('', array_map(
            fn (string $file): string => hash_file('sha256', resource_path($file)),
            $assetFiles,
        ))));

        return $panel
            ->default()
            ->id('petkit')
            ->path('')
            // Dark only, without the theme switcher in the user menu.
            ->darkMode(true, isForced: true)
            // The logo replaces the name in the header and on the login page.
            ->brandName('Localkit')
            ->brandLogo(fn () => asset('images/logo.svg'))
            ->brandLogoHeight('2.25rem')
            ->favicon(fn () => asset('images/logo.svg'))
            ->login()
            ->topNavigation()
            ->breadcrumbs(false)
            ->databaseNotifications()
            ->navigationGroups([
                'System',
            ])
            /*
             * Taken from the logo (public/images/logo.svg): violet carries it
             * (#7c3aed, Tailwind's violet-600), blue comes in at the top left
             * (#4a8df6) and orange at the bottom right (#e07a3f). Tailwind's
             * own scales for each, so every shade is balanced; slate is the
             * cool grey that sits with blue and violet.
             */
            ->colors([
                'primary' => Color::Violet,
                'info' => Color::Blue,
                'warning' => Color::Orange,
                'gray' => Color::Slate,
                'pink' => Color::Pink,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                RedirectPanelToHttps::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->assets([
                Css::make('localkit-brand', resource_path('css/localkit-brand.css')),
                Css::make('petkit-activities', resource_path('css/petkit-activities.css')),
                Css::make('petkit-timeline', resource_path('css/petkit-timeline.css'))->loadedOnRequest(),
                Css::make('petkit-activity-detail', resource_path('css/petkit-activity-detail.css'))->loadedOnRequest(),
                Css::make('petkit-event-counts', resource_path('css/petkit-event-counts.css'))->loadedOnRequest(),
                Js::make('petkit-activities', resource_path('js/petkit-activities.js')),
            ])
            /*
             * BLE provisioning runs in the browser, and is reachable from two
             * places - its own page and the "Provision Device" action on the
             * device list. The action's modal is injected by Livewire, and a
             * <script> tag that arrives through a DOM morph never executes, so
             * the module is loaded panel-wide here instead of from either view.
             * `defer` keeps it off the parsing path while still running before
             * Alpine boots.
             *
             * The URL carries the file's mtime, because the wizard's markup and
             * this module are changed together and a browser holding on to an
             * older copy of one of them fails in ways that look like a broken
             * device rather than a stale cache.
             *
             * The camera live view is here for the same reason - its Media
             * section lives inside a Filament form, so it too arrives through a
             * morph. mpegts.js is vendored (public/js/localkit/mpegts.js, from
             * the npm package of the same name) rather than pulled from a CDN,
             * because localkit runs on networks with no internet access.
             */
            ->renderHook(
                \Filament\View\PanelsRenderHook::HEAD_END,
                function (): string {
                    $scripts = [
                        'js/localkit/provisioning.js',
                        'js/localkit/mpegts.js',
                        'js/localkit/camera-stream.js',
                        'js/localkit/camera-ptz.js',
                    ];

                    return collect($scripts)
                        ->map(function (string $path): string {
                            $version = @filemtime(public_path($path)) ?: 0;

                            return '<script defer src="' . e(asset($path) . '?v=' . $version) . '"></script>';
                        })
                        ->implode('');
                },
            )
            /*
             * The "you are on plain HTTP" hint. PAGE_START puts it above the
             * page content, inside the page's own column, so it pushes nothing
             * in the top navigation around; SIMPLE_PAGE_START is the same spot
             * on the login page, where the credentials it warns about are
             * actually typed. HttpsUpgrade decides whether there is anything to
             * render - over https, on a loopback address and with the hint
             * switched off it is nothing at all.
             */
            ->renderHook(
                \Filament\View\PanelsRenderHook::PAGE_START,
                fn (): string => view('filament.partials.https-hint')->render(),
            )
            ->renderHook(
                \Filament\View\PanelsRenderHook::SIMPLE_PAGE_START,
                fn (): string => view('filament.partials.https-hint')->render(),
            )
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
