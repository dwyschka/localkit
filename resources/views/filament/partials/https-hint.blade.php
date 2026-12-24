{{--
    "You are on plain HTTP" hint.

    Rendered by PetkitPanelProvider into PAGE_START and SIMPLE_PAGE_START - the
    second so the login page, where credentials actually travel, gets it too.
    Both hooks sit inside the page's own column, never in the layout, so the
    hint cannot shift or cover the top navigation.

    Everything is decided on the server: HttpsUpgrade says whether there is
    anything to say (it renders nothing over https), and a dismissed hint is
    simply not rendered. No modal, no Alpine - a form post is enough for
    something dismissed once a session, and it keeps working with JavaScript
    off.

    Dismissal is per session rather than per browser for a reason: a browser
    that remembered would keep the hint hidden after a certificate was set up,
    which is exactly when it is worth seeing again.
--}}
@php
    $upgradeUrl = \App\Localkit\HttpsUpgrade::urlFor(request());
@endphp

@if ($upgradeUrl && ! session()->has('localkit.https.hint.dismissed'))
    <div class="localkit-https-hint" role="status">
        <x-filament::icon icon="heroicon-o-lock-closed" class="localkit-https-hint__icon" />

        <div class="localkit-https-hint__text">
            <strong>This panel is open over plain HTTP.</strong>
            What your browser sends - the login included - is not encrypted.
            The same page over HTTPS:
            <a href="{{ $upgradeUrl }}">{{ $upgradeUrl }}</a>

            <p class="localkit-https-hint__note">
                The certificate is self-signed, so your browser will warn once before it lets you in - expected, and safe to accept for this panel.
            </p>
        </div>

        <form method="POST" action="{{ route('https-hint.dismiss') }}" class="localkit-https-hint__dismiss">
            @csrf
            <input type="hidden" name="return" value="{{ request()->getRequestUri() }}">
            <button type="submit" title="Dismiss" aria-label="Dismiss">
                <x-filament::icon icon="heroicon-o-x-mark" class="localkit-https-hint__dismiss-icon" />
            </button>
        </form>
    </div>

    <style>
        /*
         * Hand-written rather than Tailwind: the login page is a Filament simple
         * page and the panel ships only Filament's own CSS, so the utility
         * classes this would otherwise use are not there. Namespaced so nothing
         * else can collide with it.
         */
        .localkit-https-hint {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            margin-block-end: 1.5rem;
            padding: 0.875rem 1rem;
            border: 1px solid rgb(245 158 11 / 0.4);
            border-radius: 0.5rem;
            background: rgb(255 251 235);
            font-size: 0.875rem;
            line-height: 1.5;
            color: rgb(120 53 15);
        }

        .localkit-https-hint__icon {
            flex: none;
            width: 1.25rem;
            height: 1.25rem;
            color: rgb(217 119 6);
        }

        .localkit-https-hint__text {
            flex: 1;
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .localkit-https-hint__text a {
            font-weight: 600;
            text-decoration: underline;
        }

        .localkit-https-hint__note {
            margin-block-start: 0.25rem;
            font-size: 0.75rem;
            color: rgb(146 64 14);
        }

        .localkit-https-hint__dismiss button {
            display: flex;
            padding: 0.125rem;
            border-radius: 0.25rem;
            color: rgb(120 53 15);
        }

        .localkit-https-hint__dismiss button:hover {
            background: rgb(245 158 11 / 0.2);
        }

        .localkit-https-hint__dismiss-icon {
            width: 1rem;
            height: 1rem;
        }

        .dark .localkit-https-hint {
            border-color: rgb(217 119 6 / 0.4);
            background: rgb(120 53 15 / 0.25);
            color: rgb(253 230 138);
        }

        .dark .localkit-https-hint__icon,
        .dark .localkit-https-hint__note,
        .dark .localkit-https-hint__dismiss button {
            color: rgb(252 211 77);
        }
    </style>
@endif
