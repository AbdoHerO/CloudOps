@extends('layouts.app')
@section('title', 'Account created')
@section('bare', '1')
@section('content')
<div class="card auth-card">
    <span class="grid h-11 w-11 place-items-center rounded-xl bg-ok-soft text-ok"><x-icon name="circle-check" :size="21" /></span>
    <h1 class="mt-4 text-xl font-semibold">Your account is ready</h1>
    <p class="mt-1 text-[13px] soft">Keep these <strong class="text-ink">recovery codes</strong> somewhere safe: a password manager, or printed. Each one replaces an authenticator code once if you lose your phone. They are shown only now.</p>
    <pre class="code-block mono mt-5 text-center leading-7" id="recovery-codes">@foreach ($codes as $code){{ $code }}
@endforeach</pre>
    <div class="mt-4 grid gap-2.5">
        <button type="button" class="btn btn-secondary w-full" data-copy-from="#recovery-codes" aria-label="Copy the codes"><x-icon name="copy" :size="15" /> Copy the codes</button>
        <a class="btn btn-primary w-full" href="{{ route('dashboard') }}">I saved them: open the panel <x-icon name="arrow-right" :size="16" /></a>
    </div>
</div>
@endsection
