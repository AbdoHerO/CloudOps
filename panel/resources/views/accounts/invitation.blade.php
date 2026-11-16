@extends('layouts.app')
@section('title', 'Invitation')
@section('crumbs', 'Accounts')
@section('content')
<x-page-head title="Invitation ready" subtitle="Send this link to {{ $invitation->email }} yourself. It is shown only now." />

<div class="mx-auto grid max-w-2xl gap-5">
    <div class="card">
        <div class="card-head"><h2>Invitation link</h2><button type="button" class="btn btn-secondary btn-sm" data-copy-from="#invitation-link"><x-icon name="copy" :size="14" /> Copy</button></div>
        <div class="card-pad grid gap-3 text-[13px] soft">
            <pre id="invitation-link" class="mono overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-surface-2 p-4 text-[13px] text-ink">{{ $link }}</pre>
            <p>For <strong class="text-ink">{{ $invitation->email }}</strong>: {{ strtolower(\App\Models\HostingAccount::ROLES[$invitation->role] ?? '') }} of <strong class="text-ink">{{ $account->name }}</strong>{{ $invitation->is_admin ? ', and a platform administrator' : '' }}.</p>
            <p>It works <strong class="text-ink">once</strong>, until {{ $invitation->expires_at->toDayDateTimeString() }} UTC. They choose a password and link an authenticator app; you can revoke the invitation on the Accounts page until then.</p>
            <p>Send it through a channel only they read (a direct message, not a shared channel). Anyone who has the link before it is used could try to use it.</p>
        </div>
    </div>

    @if ($public)
        <x-alert tone="warn" title="Let them through Cloudflare Access first.">
            The panel is reached only through Cloudflare Access, which lets in only the addresses in its policy. In Cloudflare Zero Trust → Access → Applications → <strong>CloudOps panel</strong> → the policy, add <strong>{{ $invitation->email }}</strong> to the included emails. The invitation can be accepted only by someone Access signs in as that address.
        </x-alert>
    @elseif ($direct ?? false)
        <x-alert tone="warn" title="The link alone is enough on this panel.">
            This panel has no Cloudflare Access in front of it, so whoever opens the link first creates the account with the role above. Send it only to {{ $invitation->email }}, and revoke it on the Accounts page if it may have reached someone else.
        </x-alert>
    @endif

    <a class="btn btn-secondary w-fit" href="{{ route('accounts.index') }}"><x-icon name="arrow-left" :size="16" /> Back to Accounts</a>
</div>
@endsection
