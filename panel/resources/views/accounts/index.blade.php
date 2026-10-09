@extends('layouts.app')
@section('title', 'Accounts')
@section('crumbs', 'Accounts')
@section('content')
<x-page-head title="Hosting accounts" subtitle="Each account's websites are visible only to its members. You see every account because you run this server." />

@if ($unassigned->isNotEmpty())
    <x-alert tone="warn" class="mb-5" title="Websites without an account">{{ $unassigned->pluck('slug')->implode(', ') }}: only administrators see them. Move them to an account below.</x-alert>
@endif

<div class="grid gap-5 lg:grid-cols-3">
    <div class="grid content-start gap-5 lg:col-span-2">
        @foreach ($accounts as $account)
            <section class="card">
                <div class="card-head">
                    <div class="min-w-0">
                        <h2 class="truncate">{{ $account->name }}</h2>
                        <p class="mt-1 text-[13px] soft">{{ trans_choice(':count website|:count websites', $account->applications->count()) }} · {{ trans_choice(':count member|:count members', $account->users->count()) }}</p>
                    </div>
                    @if ($account->applications->isEmpty())
                        <form method="POST" action="{{ route('accounts.destroy', $account) }}" data-confirm="The account {{ $account->name }} is deleted; its members keep their sign-in." data-confirm-title="Delete {{ $account->name }}?" data-confirm-label="Delete" data-confirm-danger>
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="trash-2" :size="14" /> Delete</button>
                        </form>
                    @endif
                </div>
                <div class="card-pad grid gap-4">
                    <div class="flex flex-wrap gap-2">
                        @forelse ($account->applications as $app)
                            <a class="chip hover:text-ink" href="{{ route('applications.show', $app) }}"><x-icon name="globe" :size="13" /> {{ $app->label() }}</a>
                        @empty
                            <span class="text-[13px] muted">No website yet.</span>
                        @endforelse
                    </div>
                    @if ($account->users->isNotEmpty())
                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th>Member</th><th>Role</th><th class="w-10"></th></tr></thead>
                                <tbody>
                                @foreach ($account->users as $member)
                                    <tr>
                                        <td><div class="font-medium">{{ $member->name }}</div><div class="text-xs muted">{{ $member->email }}</div></td>
                                        <td><x-badge :tone="$member->membership?->role === 'owner' ? 'brand' : 'plain'">{{ \App\Models\HostingAccount::ROLES[$member->membership?->role] ?? '?' }}</x-badge></td>
                                        <td>
                                            <form method="POST" action="{{ route('accounts.members.destroy', [$account, $member]) }}" data-confirm="{{ $member->name }} no longer sees the websites of {{ $account->name }}." data-confirm-title="Remove {{ $member->name }}?" data-confirm-label="Remove">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-ghost btn-sm btn-icon" aria-label="Remove {{ $member->name }} from {{ $account->name }}"><x-icon name="user-minus" :size="14" /></button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <form method="POST" action="{{ route('accounts.members.store', $account) }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <div class="field min-w-[200px] flex-1">
                            <label class="label" for="email-{{ $account->id }}">Add or change a member</label>
                            <input class="input" id="email-{{ $account->id }}" type="email" name="email" required maxlength="255" placeholder="name@example.com" list="people">
                        </div>
                        <div class="field">
                            <label class="sr-only" for="role-{{ $account->id }}">Role</label>
                            <select class="select" id="role-{{ $account->id }}" name="role">
                                @foreach (\App\Models\HostingAccount::ROLES as $key => $label)<option value="{{ $key }}" @selected($key === 'developer')>{{ $label }}</option>@endforeach
                            </select>
                        </div>
                        <button type="submit" class="btn btn-secondary"><x-icon name="user-plus" :size="15" /> Save</button>
                    </form>
                </div>
            </section>
        @endforeach
        <datalist id="people">@foreach ($users as $u)<option value="{{ $u->email }}">{{ $u->name }}</option>@endforeach</datalist>
    </div>

    <div class="grid content-start gap-5">
        <div class="card">
            <div class="card-head"><h2>New account</h2></div>
            <form method="POST" action="{{ route('accounts.store') }}" class="card-pad grid gap-3">
                @csrf
                <div class="field">
                    <label class="label" for="account-name">Name</label>
                    <input class="input" id="account-name" name="name" required maxlength="100" placeholder="Client company">
                </div>
                <button type="submit" class="btn btn-primary"><x-icon name="plus" :size="16" /> Create account</button>
            </form>
        </div>
        @php $allWebsites = $accounts->flatMap->applications->concat($unassigned)->sortBy('slug'); @endphp
        @if ($allWebsites->isNotEmpty())
            <div class="card">
                <div class="card-head"><h2>Move a website</h2></div>
                <form method="POST" action="{{ route('accounts.move') }}" class="card-pad grid gap-3">
                    @csrf
                    <div class="field">
                        <label class="label" for="move-website">Website</label>
                        <select class="select" id="move-website" name="website">
                            @foreach ($allWebsites as $app)<option value="{{ $app->slug }}">{{ $app->label() }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label class="label" for="move-account">To the account</label>
                        <select class="select" id="move-account" name="account">
                            @foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn btn-secondary"><x-icon name="arrow-right-left" :size="15" /> Move</button>
                </form>
            </div>
        @endif
        <div class="card card-pad grid gap-3 text-[13px] soft">
            <div class="flex gap-2.5"><x-icon name="shield-check" :size="16" class="mt-0.5 flex-none text-brand" /><span><strong class="text-ink">Owner</strong> manages everything in the account, deletions included. <strong class="text-ink">Developer</strong> deploys and edits files, settings, domains and backups, but cannot delete. <strong class="text-ink">Viewer</strong> sees status, deployments, domains and backups.</span></div>
            <div class="flex gap-2.5"><x-icon name="key-round" :size="16" class="mt-0.5 flex-none text-brand" /><span>Everyone signs in with a password and an authenticator app. People are created on the server: <span class="mono">php artisan cloudops:user:create</span>.</span></div>
        </div>
    </div>
</div>
@endsection
