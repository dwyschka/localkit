{{--
    Toolbar button for one activity filter. Inactive it shows the filter's
    name; active it shows the selected value(s) instead, tinted in the primary
    color, with its own clear (×) button - so the toolbar itself says what is
    filtered and there's no separate row of chips repeating it.

    Must sit inside the dropdown's x-data="{ open }" root.
--}}
@props([
    'icon',
    'label',
    'active' => false,
    'clear' => null,
    'clearTitle' => null,
])

<div @class(['petkit-filter', 'is-active' => $active])>
    <button
        type="button"
        class="petkit-filter__trigger"
        x-on:click="open = !open"
        x-bind:aria-expanded="open"
    >
        <x-filament::icon :icon="$icon" class="petkit-filter__icon" />
        <span class="petkit-filter__label">{{ $label }}</span>
        <x-filament::icon icon="heroicon-m-chevron-down" class="petkit-filter__chevron" />
    </button>

    @if ($active && $clear)
        <button
            type="button"
            class="petkit-filter__clear"
            wire:click="{{ $clear }}"
            x-on:click="open = false"
            title="{{ $clearTitle ?? __('Clear filter') }}"
            aria-label="{{ $clearTitle ?? __('Clear filter') }}"
        >
            <x-filament::icon icon="heroicon-m-x-mark" class="petkit-filter__icon" />
        </button>
    @endif
</div>
