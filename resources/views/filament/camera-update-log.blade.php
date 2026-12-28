<div wire:poll.3s>
    @if ($lines !== [])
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
            @foreach ($lines as $line)
                <div class="petkit-service-log-line">{{ $line }}</div>
            @endforeach
        </div>
    @endif

    @if (filled($note))
        <p class="petkit-service-log-empty">{{ $note }}</p>
    @endif
</div>
