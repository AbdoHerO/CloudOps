@props(['value'])
@php $tone = \App\Support\Status::tone((string) $value); @endphp
<x-badge :tone="$tone" :live="in_array($value, ['running', 'pending', 'queued'], true)" {{ $attributes }}>{{ \App\Support\Status::label((string) $value) }}</x-badge>
