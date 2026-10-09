@props(['title', 'subtitle' => null])
<div class="page-head">
    <div class="min-w-0">
        {{ $before ?? '' }}
        <h1 class="page-title">{{ $title }}</h1>
        @if ($subtitle)<p class="page-sub">{{ $subtitle }}</p>@endif
    </div>
    @if (trim($slot) !== '')<div class="flex flex-wrap items-center gap-2">{{ $slot }}</div>@endif
</div>
