@extends('admin.layout')

@section('title', 'Activity log')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Activity log</h1>
            <p>See who changed products or stock, when they did it, and why.</p>
        </div>
    </div>

    <section class="panel activity-panel" aria-label="Product and stock activity">
        @if ($activities->isEmpty())
            <div class="empty-state">No product or stock activity has been recorded yet.</div>
        @else
            <div class="table-wrap">
                <table class="data-table activity-table">
                    <thead>
                        <tr><th>DATE</th><th>STAFF MEMBER</th><th>ACTIVITY</th><th>PRODUCT</th><th>CHANGES</th><th>REASON</th></tr>
                    </thead>
                    <tbody>
                    @foreach ($activities as $activity)
                        <tr>
                            <td>{{ $activity->created_at->timezone(config('app.timezone'))->format('M j, Y · g:i A') }}</td>
                            <td>{{ $activity->user?->name ?? $activity->user_name }}</td>
                            <td>{{ match ($activity->action) { 'product_created' => 'Product added', 'product_updated' => 'Product edited', 'stock_in' => 'Stock in', 'stock_out' => 'Stock out', default => ucfirst(str_replace('_', ' ', $activity->action)) } }}</td>
                            <td>{{ $activity->product_name }}</td>
                            <td>
                                @forelse (($activity->details ?? []) as $label => $change)
                                    <span class="activity-change"><strong>{{ ucfirst(str_replace('_', ' ', $label)) }}:</strong>
                                        @if (is_array($change) && array_key_exists('from', $change))
                                            {{ is_scalar($change['from']) ? $change['from'] : json_encode($change['from']) }}
                                            →
                                            {{ is_scalar($change['to']) ? $change['to'] : json_encode($change['to']) }}
                                        @elseif (is_array($change))
                                            {{ collect($change)->map(fn ($value, $key) => ucfirst(str_replace('_', ' ', $key)).': '.(is_scalar($value) ? $value : json_encode($value)))->implode(', ') }}
                                        @else
                                            {{ $change }}
                                        @endif
                                    </span>
                                @empty
                                    <span class="muted">No field changes</span>
                                @endforelse
                            </td>
                            <td class="activity-reason">{{ $activity->reason }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="pagination pagination-window">
                <span>Showing {{ $activities->firstItem() }}-{{ $activities->lastItem() }} of {{ $activities->total() }} activities · Page {{ $activities->currentPage() }} of {{ $activities->lastPage() }}</span>
                @if ($activities->hasPages())
                    {{ $activities->links('admin.pagination.scroll') }}
                @endif
            </div>
        @endif
    </section>
@endsection

@push('styles')
    <style>
        .activity-panel { overflow: hidden; }
        .activity-table { min-width: 860px; white-space: normal; }
        .activity-table td { vertical-align: top; }
        .activity-change { display: block; min-width: 130px; margin-bottom: 4px; color: #aaa4b2; }
        .activity-change strong { color: #d8d1e3; font-weight: 600; }
        .activity-reason { min-width: 190px; max-width: 320px; white-space: normal; }
    </style>
@endpush
