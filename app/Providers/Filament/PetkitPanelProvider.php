<?php

namespace App\Providers\Filament;

use Filament\Pages\Dashboard;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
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
        return $panel
            ->default()
            ->id('petkit')
            ->path('')
            ->login()
            ->topNavigation()
            ->breadcrumbs(false)
            ->colors([
                'primary' => Color::Amber,
                'purple' => Color::Purple,
                'pink' => Color::Pink,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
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
            ->renderHook(
                \Filament\View\PanelsRenderHook::HEAD_END,
                fn (): string => <<<'HTML'
                <style>
                    /* Lay the per-card control buttons out as a tidy 2-per-row grid. */
                    .fi-ta-content-ctn .fi-ta-actions {
                        display: grid;
                        grid-template-columns: repeat(2, minmax(0, 1fr));
                        gap: 0.5rem;
                        width: 100%;
                    }
                    .fi-ta-content-ctn .fi-ta-actions > * { width: 100%; }
                    .fi-ta-content-ctn .fi-ta-actions .fi-btn { width: 100%; justify-content: center; }

                    /* Center the top navigation between the logo and the user menu. */
                    .fi-topbar-nav-groups {
                        flex: 1;
                        justify-content: center;
                    }

                    /* Redundant with the top navigation right above it - keep the
                       header's action buttons (Create/Save/...), drop the heading. */
                    .fi-header-heading {
                        display: none;
                    }

                    /* The image editor modal sizes itself to the source image - a
                       tall portrait photo can push the Save/Cancel toolbar off
                       screen on a phone. Cap the window height and let it scroll
                       instead of overflowing past the viewport. */
                    .fi-fo-file-upload-editor-window {
                        max-height: 90dvh;
                        overflow-y: auto;
                    }
                </style>
                HTML,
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
