@props(['icon' => 'sparkles', 'title'])
<div {{ $attributes->class(['empty']) }}>
    <div class="empty-icon"><x-icon :name="$icon" :size="22" /></div>
    <h3>{{ $title }}</h3>
    @if (trim($slot) !== '')<p>{{ $slot }}</p>@endif
    @isset($action)<div class="mt-3 flex flex-wrap justify-center gap-2">{{ $action }}</div>@endisset
</div>
