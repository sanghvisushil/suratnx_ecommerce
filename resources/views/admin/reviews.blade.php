@extends('layouts.admin')
@section('title', 'Reviews – Admin')
@section('content')
<div class="ph-row"><h1>Product reviews</h1></div>
<section class="panel">
    <div class="panel-b">
        <form method="get" class="toolbar">
            <select name="status" aria-label="Filter reviews by status">
                <option value="">All statuses</option>
                @foreach(['Pending', 'Approved', 'Rejected'] as $reviewStatus)
                    <option value="{{ $reviewStatus }}" @selected($status === $reviewStatus)>{{ $reviewStatus }}</option>
                @endforeach
            </select>
            <button class="btn btn-light btn-sm" type="submit">Filter</button>
        </form>

        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th>Fabric</th>
                        <th>Customer</th>
                        <th>Rating and review</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($reviews as $review)
                        <tr>
                            <td>
                                @if($review->product)
                                    <a href="{{ route('product', $review->product) }}">{{ $review->product->name }}</a>
                                @else
                                    Fabric unavailable
                                @endif
                            </td>
                            <td>{{ $review->user->name }}</td>
                            <td>
                                <strong>{{ $review->rating }} / 5</strong>
                                @if($review->comment)<p>{{ $review->comment }}</p>@endif
                            </td>
                            <td>{{ $review->status }}</td>
                            <td>{{ $review->created_at->format('d M Y') }}</td>
                            <td>
                                <div class="ph-act">
                                    @if($review->status !== 'Approved')
                                        <form method="post" action="{{ route('admin.reviews.update', $review) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="status" value="Approved">
                                            <button class="btn btn-light btn-sm" type="submit">Approve</button>
                                        </form>
                                    @endif
                                    @if($review->status !== 'Rejected')
                                        <form method="post" action="{{ route('admin.reviews.update', $review) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="status" value="Rejected">
                                            <button class="btn btn-line btn-sm" type="submit">Reject</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No reviews found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $reviews->links() }}
    </div>
</section>
@endsection
