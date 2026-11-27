@extends('layouts.admin')
@section('title', 'Reports – Admin')
@section('content')
<div class="ph-row"><h1>Reports</h1></div>
<section class="panel">
    <div class="panel-h"><h3>Order status summary</h3></div>
    <div class="panel-b tbl-wrap">
        <table class="tbl">
            <thead><tr><th>Status</th><th>Orders</th></tr></thead>
            <tbody>
                @forelse($statuses as $status)
                    <tr><td>{{ $status->status }}</td><td>{{ number_format($status->total) }}</td></tr>
                @empty
                    <tr><td colspan="2">No orders yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
<section class="panel" style="margin-top:20px">
    <div class="panel-h"><h3>Monthly orders — last 12 months</h3></div>
    <div class="panel-b tbl-wrap">
        <table class="tbl">
            <thead><tr><th>Month</th><th>Orders</th><th>Sales</th></tr></thead>
            <tbody>
                @forelse($monthly as $month)
                    <tr><td>{{ \Carbon\Carbon::createFromDate($month->yr, $month->mon, 1)->format('F Y') }}</td><td>{{ number_format($month->orders) }}</td><td>₹{{ number_format($month->sales, 2) }}</td></tr>
                @empty
                    <tr><td colspan="3">No orders recorded in the last 12 months.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
<section class="panel" style="margin-top:20px">
    <div class="panel-h">
        <h3>Product sales, profit and inventory</h3>
        <p class="muted">Sales exclude cancelled orders. Profit is before order discounts, tax and shipping. Historical orders without a saved cost are marked unavailable.</p>
    </div>
    <div class="panel-b tbl-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th>Fabric</th>
                    <th>Metres sold</th>
                    <th>Gross sales</th>
                    <th>Cost</th>
                    <th>Gross profit</th>
                    <th>Margin</th>
                    <th>Current stock</th>
                    <th>Stock value</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    <tr>
                        <td>{{ $product->name }} <small class="muted">{{ $product->sku }}</small></td>
                        <td>{{ number_format($product->report_units_sold, 2) }} m</td>
                        <td>₹{{ number_format($product->report_revenue, 2) }}</td>
                        <td>{{ $product->report_profit === null ? 'Unavailable' : '₹' . number_format($product->report_revenue - $product->report_profit, 2) }}</td>
                        <td>{{ $product->report_profit === null ? 'Unavailable' : '₹' . number_format($product->report_profit, 2) }}</td>
                        <td>{{ $product->report_margin === null ? 'Unavailable' : number_format($product->report_margin, 2) . '%' }}</td>
                        <td>{{ number_format($product->stock, 2) }} m</td>
                        <td>{{ $product->report_inventory_value === null ? 'Add product cost' : '₹' . number_format($product->report_inventory_value, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">No fabrics found.</td></tr>
                @endforelse
            </tbody>
        </table>
        {{ $products->links() }}
    </div>
</section>
@endsection
