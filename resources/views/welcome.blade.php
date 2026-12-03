@extends('layouts.page')

@section('title', 'NEXF API')
@section('heading', 'NEXF API')
@section('description', "This server runs the NEXF store and console. There's nothing to browse here.")

@section('icon')
    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="6.01" y1="6" y2="6"/><line x1="6" x2="6.01" y1="18" y2="18"/></svg>
@endsection

@php
    $siteUrl = rtrim((string) config('app.frontend_url'), '/');
@endphp

@section('content')
    @if (session('status'))
        <p class="notice" role="status" style="display:flex;align-items:center;gap:6px"><svg class="icon icon-sm" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>{{ session('status') }}</p>
    @endif

    @if ($siteUrl)
        <div class="stack">
            <a href="{{ $siteUrl }}/dashboard" class="btn btn-primary"><svg class="icon icon-sm" viewBox="0 0 24 24" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M21 19V5a2 2 0 0 0-2-2h-6"/></svg>Sign in to the console</a>
            <a href="{{ $siteUrl }}" class="btn btn-outline"><svg class="icon icon-sm" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/><path d="M9 22v-6h6v6"/><path d="M3 9h18"/></svg>Go to the store</a>
        </div>
    @endif
@endsection
