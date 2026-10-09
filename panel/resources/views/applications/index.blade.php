@extends('layouts.app')
@section('title', 'Websites')
@section('crumbs', 'Websites')
@section('content')
<x-page-head title="Websites" subtitle="{{ auth()->user()->is_admin ? 'Every website hosted on this server' : 'Your websites' }}: status, health and latest deployment.">
    @can('create-website')
        <a class="btn btn-secondary" href="{{ route('import.create') }}"><x-icon name="file-up" :size="16" /> Upload a ZIP</a>
        <a class="btn btn-primary" href="{{ route('applications.create') }}"><x-icon name="plus" :size="16" /> New website</a>
    @endcan
</x-page-head>
<div class="card">
    @include('applications._list', ['applications' => $applications])
</div>
@endsection
