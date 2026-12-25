{{--
    Shared activity filter toolbar. Styled by the .petkit-filter* rules in
    petkit-activities.css rather than Tailwind utilities: the panel has no
    custom Filament theme, so utilities Filament itself doesn't use are never
    compiled and silently do nothing.
--}}
@php
    $timePresets = [
        $this::PRESET_TIME_EARLY_MORNING => [__('Early Morning'), '05:00', '08:00'],
        $this::PRESET_TIME_MORNING => [__('Morning'), '08:00', '12:00'],
        $this::PRESET_TIME_AFTERNOON => [__('Afternoon'), '12:00', '17:00'],
        $this::PRESET_TIME_EVENING => [__('Evening'), '17:00', '21:00'],
        $this::PRESET_TIME_NIGHT => [__('Night'), '21:00', '06:00'],
    ];
    $datePresets = [
        $this::PRESET_TODAY => __('Today'),
        $this::PRESET_YESTERDAY => __('Yesterday'),
        $this::PRESET_LAST_7_DAYS => __('Last 7 days'),
        $this::PRESET_LAST_30_DAYS => __('Last 30 days'),
    ];
    $hasDate = (bool) ($this->dateFrom || $this->dateTo);
    $hasTime = (bool) ($this->timeFrom || $this->timeTo);
@endphp

<div class="petkit-filter-bar">
    {{-- Devices --}}
    <div wire:key="filter-dropdown-devices" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-rectangle-stack"
            :label="count($this->deviceIds) > 0 ? $this::filterSummary($this->activeDeviceFilters(), count($this->deviceIds), __('Devices')) : __('Devices')"
            :active="count($this->deviceIds) > 0"
            clear="clearDeviceFilter"
            :clear-title="__('Clear device filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel">
            @forelse ($this->availableDevices() as $device)
                <label class="petkit-filter-option">
                    <input type="checkbox" value="{{ $device->id }}" wire:model.live="deviceIds" />
                    <span>{{ $device->name ?? $device->serial_number }}</span>
                </label>
            @empty
                <p class="petkit-filter-empty">{{ __('No devices yet') }}</p>
            @endforelse
        </div>
    </div>

    {{-- Pets --}}
    <div wire:key="filter-dropdown-pets" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-heart"
            :label="count($this->petIds) > 0 ? $this::filterSummary($this->activePetFilters(), count($this->petIds), __('Pets')) : __('Pets')"
            :active="count($this->petIds) > 0"
            clear="clearPetFilter"
            :clear-title="__('Clear pet filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel">
            @foreach ($this->availablePets() as $pet)
                <label class="petkit-filter-option">
                    <input type="checkbox" value="{{ $pet->id }}" wire:model.live="petIds" />
                    <span>{{ $pet->name }}</span>
                </label>
            @endforeach
            <label class="petkit-filter-option">
                <input type="checkbox" value="{{ $this::UNKNOWN_PET }}" wire:model.live="petIds" />
                <span class="petkit-filter-option__muted">{{ __('Unknown') }}</span>
            </label>
        </div>
    </div>

    {{-- Event types --}}
    <div wire:key="filter-dropdown-types" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-tag"
            :label="count($this->types) > 0 ? $this::filterSummary($this->activeTypeFilters(), count($this->types), __('Types')) : __('Types')"
            :active="count($this->types) > 0"
            clear="clearTypeFilter"
            :clear-title="__('Clear type filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel">
            @forelse ($this->availableTypes() as $key => $label)
                <label class="petkit-filter-option">
                    <input type="checkbox" value="{{ $key }}" wire:model.live="types" />
                    <x-filament::icon
                        :icon="\App\Filament\Resources\DeviceResource\Pages\PetkitActivities::typeMeta($key)['icon']"
                        class="petkit-filter-option__icon"
                    />
                    <span>{{ $label }}</span>
                </label>
            @empty
                <p class="petkit-filter-empty">{{ __('No activities yet') }}</p>
            @endforelse
        </div>
    </div>

    {{-- Media --}}
    <div wire:key="filter-dropdown-media" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-photo"
            :label="count($this->mediaTypes) > 0 ? $this::filterSummary($this->activeMediaFilters(), count($this->mediaTypes), __('Media')) : __('Media')"
            :active="count($this->mediaTypes) > 0"
            clear="clearMediaFilter"
            :clear-title="__('Clear media filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel">
            @foreach ($this->availableMediaTypes() as $key => $label)
                <label class="petkit-filter-option">
                    <input type="checkbox" value="{{ $key }}" wire:model.live="mediaTypes" />
                    <span>{{ $label }}</span>
                </label>
            @endforeach
        </div>
    </div>

    {{-- Date --}}
    <div wire:key="filter-dropdown-date" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-calendar"
            :label="$this->activeDateFilterLabel() ?? __('Date')"
            :active="$hasDate"
            clear="removeDateFilter"
            :clear-title="__('Clear date filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel petkit-filter-panel--wide">
            <div class="petkit-filter-heading">{{ __('Date') }}</div>
            <button type="button" wire:click="removeDateFilter" x-on:click="open = false"
                    @class(['petkit-filter-preset', 'is-selected' => ! $hasDate])>
                <span>{{ __('Any date') }}</span>
                <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
            </button>
            @foreach ($datePresets as $presetKey => $presetLabel)
                <button type="button" wire:click="setDatePreset('{{ $presetKey }}')" x-on:click="open = false"
                        @class(['petkit-filter-preset', 'is-selected' => $this->isDatePresetActive($presetKey)])>
                    <span>{{ $presetLabel }}</span>
                    <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
                </button>
            @endforeach

            <div class="petkit-filter-divider"></div>
            <div class="petkit-filter-heading">{{ __('Custom range') }}</div>
            <div class="petkit-filter-range">
                <label>
                    <span>{{ __('From') }}</span>
                    <input type="date" class="petkit-filter-input" value="{{ $this->customDateFrom }}"
                           wire:change="setCustomDateFrom($event.target.value)" />
                </label>
                <label>
                    <span>{{ __('To') }}</span>
                    <input type="date" class="petkit-filter-input" value="{{ $this->customDateTo }}"
                           wire:change="setCustomDateTo($event.target.value)" />
                </label>
            </div>
        </div>
    </div>

    {{-- Time of day --}}
    <div wire:key="filter-dropdown-time" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-clock"
            :label="$this->activeTimeFilterLabel() ?? __('Time')"
            :active="$hasTime"
            clear="removeTimeFilter"
            :clear-title="__('Clear time filter')"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel petkit-filter-panel--wide">
            <div class="petkit-filter-heading">{{ __('Time of day') }}</div>
            <button type="button" wire:click="removeTimeFilter" x-on:click="open = false"
                    @class(['petkit-filter-preset', 'is-selected' => ! $hasTime])>
                <span>{{ __('Any time') }}</span>
                <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
            </button>
            @foreach ($timePresets as $presetKey => [$presetLabel, $from, $to])
                <button type="button" wire:click="setTimePreset('{{ $presetKey }}')" x-on:click="open = false"
                        @class(['petkit-filter-preset', 'is-selected' => $this->isTimePresetActive($presetKey)])>
                    <span>{{ $presetLabel }}</span>
                    <span class="petkit-filter-preset__hint">{{ $from }} – {{ $to }}</span>
                    <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
                </button>
            @endforeach

            <div class="petkit-filter-divider"></div>
            <div class="petkit-filter-heading">{{ __('Custom window') }}</div>
            <div class="petkit-filter-range">
                <label>
                    <span>{{ __('From') }}</span>
                    <input type="time" class="petkit-filter-input" wire:model.live="timeFrom" />
                </label>
                <label>
                    <span>{{ __('To') }}</span>
                    <input type="time" class="petkit-filter-input" wire:model.live="timeTo" />
                </label>
            </div>
        </div>
    </div>

    {{-- Max events --}}
    <div wire:key="filter-dropdown-max" x-data="{ open: false }" class="petkit-filter-dropdown"
         x-on:keydown.escape.stop="open = false" x-on:pointerdown.outside="open = false">
        <x-petkit-filter-trigger
            icon="heroicon-m-numbered-list"
            :label="__('Max Events: ') . ($this->maxResults > 0 ? $this->maxResults : '∞')"
            :active="$this->maxResults !== $this::DEFAULT_MAX_RESULTS"
            clear="removeMaxResultsFilter"
            :clear-title="__('Reset max events limit to default (:count)', ['count' => $this::DEFAULT_MAX_RESULTS])"
        />
        <div x-show="open" x-cloak x-transition.opacity.duration.75ms class="petkit-filter-panel petkit-filter-panel--wide">
            <div class="petkit-filter-heading">{{ __('Limit total events') }}</div>
            @foreach ($this::MAX_RESULTS_OPTIONS as $limitOption)
                <button type="button" wire:click="setMaxResults({{ $limitOption }})" x-on:click="open = false"
                        @class(['petkit-filter-preset', 'is-selected' => $this->maxResults === $limitOption])>
                    <span>{{ __(':count events', ['count' => $limitOption]) }}</span>
                    <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
                </button>
            @endforeach
            <button type="button" wire:click="setMaxResults(0)" x-on:click="open = false"
                    @class(['petkit-filter-preset', 'is-selected' => $this->maxResults === 0])>
                <span>{{ __('All events') }}</span>
                <x-filament::icon icon="heroicon-m-check" class="petkit-filter-preset__check" />
            </button>

            <div class="petkit-filter-divider"></div>
            <div class="petkit-filter-heading">{{ __('Custom limit') }}</div>
            <div class="petkit-filter-range">
                <input type="number" min="1" step="1" placeholder="e.g. 75" class="petkit-filter-input"
                       x-effect="$el.value = $wire.maxResults || ''"
                       wire:change="setMaxResults($event.target.value)" />
            </div>
        </div>
    </div>

    {{ $slot ?? '' }}
</div>
