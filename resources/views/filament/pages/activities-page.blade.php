<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">
            <div style="display:flex;align-items:center;gap:0.5rem;">
                <x-filament::icon icon="heroicon-o-bolt" style="width:1.5rem;height:1.5rem;color:var(--primary-500);" />
                <span>{{ __('Activities Timeline') }}</span>
                <span class="petkit-player-btn-badge" style="background:var(--primary-500);color:#ffffff;font-size:0.75rem;padding:0.125rem 0.5rem;border-radius:9999px;">
                    {{ $this->getFilteredActivitiesCount() }} {{ __('events') }}
                </span>
            </div>
        </x-slot>

        @if ($this->hasActiveFilters())
            <x-slot name="afterHeader">
                <button type="button" class="petkit-filter-reset" wire:click="resetFilters">
                    {{ __('Reset filters') }}
                </button>
            </x-slot>
        @endif

        {{-- Shared Activity Filter Toolbar --}}
        @include('filament.pages.activities.filter-toolbar')

        <x-petkit-timeline
            :histories="$this->getHistories()"
            :empty-message="$this->hasActiveFilters() ? __('No activities match the selected filters.') : __('No activities recorded yet.')"
        />
    </x-filament::section>
</x-filament-panels::page>
