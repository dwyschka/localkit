<div wire:poll.5s>
    @if (filled($log))
        {{-- Follows new lines while scrolled to the bottom, stays put otherwise. --}}
        <div
            x-data="{ atBottom: true }"
            x-init="
                const follow = () => { if (atBottom) $el.scrollTop = $el.scrollHeight };
                {{-- Resize covers the modal opening: it renders hidden first. --}}
                new ResizeObserver(follow).observe($el);
                new MutationObserver(follow).observe($el, { childList: true, characterData: true, subtree: true });
            "
            x-on:scroll="atBottom = $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 8"
            class="petkit-service-log"
        >
            @foreach (explode("\n", $log) as $line)
                {{-- s6-log prefixes each line with an ISO 8601 timestamp ("T" directive). --}}
                @if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})\S*\s+(.*)$/', $line, $m))
                    <div class="petkit-service-log-line"><span class="petkit-service-log-time" title="{{ $m[1] }} {{ $m[2] }}">{{ $m[2] }}</span>{{ $m[3] }}</div>
                @else
                    <div class="petkit-service-log-line">{{ $line }}</div>
                @endif
            @endforeach
        </div>
    @else
        <p class="petkit-service-log-empty">
            No log for {{ $service }} yet. Logs are written once the service has run with its logger (s6/services/{{ $service }}-log).
        </p>
    @endif
</div>
