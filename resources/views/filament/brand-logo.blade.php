@php
    $appName = $appName ?? config('app.name', 'DINAMIT');
    $subtitle = $subtitle ?? 'BPS Kabupaten Demak';
    $logoPath = asset('images/logo_bps.png');
@endphp

<div class="bps-brand-lockup flex items-center gap-2.5 min-w-0 select-none">
    <img
        src="{{ $logoPath }}"
        alt="Logo BPS"
        class="h-8 w-8 shrink-0 object-contain"
    >
    <div class="bps-brand-text flex flex-col leading-tight min-w-0">
        <span class="bps-brand-name text-sm font-bold tracking-tight truncate">
            {{ $appName }}
        </span>
        <span class="bps-brand-subtitle text-[11px] font-medium truncate">
            {{ $subtitle }}
        </span>
    </div>
</div>
