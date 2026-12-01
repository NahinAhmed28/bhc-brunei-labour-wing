@extends('layouts.app')

@section('title', 'Portal dashboard')

@section('content')
    <div class="d-flex flex-wrap justify-content-between gap-3 align-items-end mb-4">
        <div>
            <h1 class="page-title">Submission dashboard</h1>
            <p class="page-lead mb-0">Track your tokens, upload documents and respond to feedback from the High Commission.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('portal.tokens.create') }}"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>New token</a>
    </div>

    <div class="row g-3 mb-4">
        @foreach([
            ['Total tokens', $counts['total'], 'ticket-detailed', route('portal.tokens.index')],
            ['Action needed', $counts['action_needed'], 'exclamation-circle', route('portal.tokens.index', ['action_needed' => 1])],
            ['Accepted by BHC', $counts['accepted'], 'check-circle', route('portal.tokens.index')],
            ['Drafts', $counts['drafts'], 'pencil-square', route('portal.tokens.index', ['drafts' => 1])],
        ] as [$label, $value, $icon, $url])
            <div class="col-sm-6 col-xl-3">
                <a class="card metric-card metric-card-link" href="{{ $url }}" aria-label="{{ $label }}: {{ number_format($value) }}">
                    <div class="card-body p-4">
                        <div class="metric-card-heading"><span class="metric-card-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span></div>
                        <div class="metric-value">{{ number_format($value) }}</div>
                        <div class="metric-label">{{ $label }}</div>
                    </div>
                </a>
            </div>
        @endforeach
    </div>

    @if($counts['action_needed'] > 0)
        <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div><strong>Action needed</strong><br>Review the feedback on your tokens, update the demand information or documents, then resubmit.</div>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.tokens.index', ['action_needed' => 1]) }}">Review feedback</a>
        </div>
    @endif

    <div class="card">
        <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between gap-2 align-items-center">
            <h2 class="section-title mb-0">Recent tokens</h2>
            <a href="{{ route('portal.tokens.index') }}">View all tokens</a>
        </div>
        @include('portal.partials.token-table', ['tokens' => $tokens])
    </div>
@endsection
