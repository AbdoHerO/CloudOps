@extends('layouts.app')
@section('title', $application->label().' deployments')
@section('content')
@include('applications._header')

<section class="card">
    <h2>Deploy</h2>
    <p>Branch <span class="mono">{{ $application->repository_branch }}</span> of <span class="mono">{{ $application->repository_url }}</span>.
        A deployment builds a new release beside the live one and switches only when its health check passes; a failure after the switch goes back to the previous release automatically.
        Migrations run only when asked and are never reversed automatically.</p>
    <form method="POST" action="{{ route('deployments.store', $application) }}" class="inline">
        @csrf
        <label class="check"><input type="checkbox" name="migrate" value="1"> run migrations (<span class="mono">migrate --force</span>)</label>
        <label class="check"><input type="checkbox" name="skip_assets" value="1"> skip the npm build</label>
        <button type="submit">Deploy now</button>
    </form>
</section>

<section class="card">
    <h2>Deployments</h2>
    @include('deployments._table', ['deployments' => $deployments, 'retained' => $releases['releases'] ?? [], 'current' => $releases['current_release'] ?? null])
</section>

@if ($releases && count($releases['releases']) > 0)
<section class="card">
    <h2>Retained releases</h2>
    <p class="muted">The 5 newest releases are kept. Rolling back points the site at a release that is already built: nothing is rebuilt, and the database is not changed.</p>
    <table>
        <tbody>
        @foreach (array_reverse($releases['releases']) as $release)
            <tr>
                <td class="mono">{{ $release }}</td>
                <td>
                    @if ($release === $releases['current_release'])
                        <span class="pill good">live</span>
                    @else
                        <form method="POST" action="{{ route('deployments.revert', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="release" value="{{ $release }}">
                            <button type="submit" class="small secondary">Roll back to this release</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endif
@endsection
