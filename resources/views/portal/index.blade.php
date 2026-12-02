@extends('layouts.app')

@section('title', 'My tokens')

@section('content')
    <div class="d-flex flex-wrap justify-content-between gap-3 align-items-end mb-4">
        <div>
            <h1 class="page-title">My tokens</h1>
            <p class="page-lead mb-0">Demand submissions linked to your agency.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('portal.tokens.create') }}"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>New token</a>
    </div>

    <div class="card mb-4">
        <div class="card-body p-4">
            <form method="get" action="{{ route('portal.tokens.index') }}" class="row g-3 align-items-end" role="search" data-live-filter="portal-token-results">
                <div class="col-md-7">
                    <label class="form-label" for="portal-token-search">Search tokens</label>
                    <input class="form-control" id="portal-token-search" type="search" name="q" value="{{ request('q') }}" placeholder="Token number, company or agency" maxlength="255">
                </div>
                <div class="col-md-3">
                    <div class="form-check">
                        <input class="form-check-input" id="action-needed" type="checkbox" name="action_needed" value="1" @checked(request()->boolean('action_needed'))>
                        <label class="form-check-label" for="action-needed">Action needed only</label>
                    </div>
                    <div class="form-check pb-2">
                        <input class="form-check-input" id="drafts-only" type="checkbox" name="drafts" value="1" @checked(request()->boolean('drafts'))>
                        <label class="form-check-label" for="drafts-only">Drafts only</label>
                    </div>
                </div>
                <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Search</button></div>
                <div class="col-12"><a class="small" href="{{ route('portal.tokens.index') }}" data-filter-clear>Clear filters</a></div>
            </form>
            <x-live-filter-status />
        </div>
    </div>

    <div class="card" id="portal-token-results" aria-label="Your tokens" aria-busy="false">
        <div class="card-header bg-white p-4"><h2 class="section-title mb-0">{{ number_format($tokens->total()) }} matching {{ $tokens->total() === 1 ? 'token' : 'tokens' }}</h2></div>
        @include('portal.partials.token-table', ['tokens' => $tokens])
        <x-list-pagination :paginator="$tokens" />
    </div>
@endsection
