@props(['tone' => 'plain', 'live' => false])
<span {{ $attributes->class(['badge', 'badge-'.$tone, 'badge-live' => $live]) }}>{{ $slot }}</span>
