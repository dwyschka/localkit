{{--
    Still-frame preview for the device list. A stored thumbnail rather than a
    live stream (see App\Management\Thumbnail) - the list shows every device at
    once and each live view costs an RTSP session on the device.

    Expects: $thumbnail (thumbnail URL, or null when there is no picture to
    show), $offline (bool) - the camera is out of reach and the picture its last
    one, shown in grey.
--}}
@php($thumbnail = $thumbnail ?? null)
@php($offline = $offline ?? false)

@if($thumbnail)
    {{-- Hidden while there is no picture yet, instead of a broken image. --}}
    <img
        src="{{ $thumbnail }}"
        alt="{{ $offline ? 'Last camera picture, device is offline' : 'Camera thumbnail' }}"
        @if($offline) title="Offline - last picture" @endif
        onerror="this.style.display = 'none'"
        onload="this.style.display = ''"
        style="width: 100%; aspect-ratio: 16 / 9; object-fit: cover; border: 0;{{ $offline ? ' filter: grayscale(1); opacity: .6;' : '' }}"
        class="rounded-lg shadow-lg"
    />
@endif
