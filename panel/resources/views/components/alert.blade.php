@props(['tone' => 'info', 'title' => null])
@php $icon = ['ok' => 'circle-check', 'warn' => 'triangle-alert', 'bad' => 'circle-x', 'info' => 'info'][$tone] ?? 'info'; @endphp
<div {{ $attributes->class(['alert', 'alert-'.$tone]) }} role="{{ $tone === 'bad' ? 'alert' : 'status' }}">
    <x-icon :name="$icon" :size="17" />
    <div class="min-w-0">@if ($title)<strong>{{ $title }}</strong> @endif{{ $slot }}</div>
</div>
