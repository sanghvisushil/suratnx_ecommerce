<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\StoreMailer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Port of the theme's O (orders) object, but transactional and server-trusted. */
class OrderService
{
    public function __construct(private CartService $cart) {}

    /**
     * Create an order from the current cart. Prices/stock are re-read from the DB
     * inside a transaction, so the browser can never tamper with them.
     */
    public function place(array $user, array $address, string $method, bool $express = false, ?string $notes = null, ?string $gatewayOrderId = null, ?int $expectedAmountPaise = null): Order
    {
        $customer = Auth::guard('web')->user();
        if (!$customer || $customer->isAdmin() || (int) ($user['id'] ?? 0) !== $customer->id || !User::whereKey($customer->id)->where('role', 'customer')->exists()) {
            throw ValidationException::withMessages(['auth' => 'Please sign in with a customer account before placing an order.']);
        }

        $order = DB::transaction(function () use ($user, $address, $method, $express, $notes, $gatewayOrderId, $expectedAmountPaise) {
            $t = $this->cart->totals($express);
            if ($t['items']->isEmpty()) {
                throw ValidationException::withMessages(['cart' => 'Your cart is empty.']);
            }
            if ($expectedAmountPaise !== null && (int) round($t['total'] * 100) !== $expectedAmountPaise) {
                throw ValidationException::withMessages(['cart' => 'Your cart total changed. Please review the updated total and try again.']);
            }

            // lock rows & verify stock
            $locked = Product::whereIn('id', $t['items']->pluck('product.id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($t['items'] as $i) {
                $p = $locked[$i['product']->id];
                if ($p->stock < $i['qty']) {
                    throw ValidationException::withMessages(['cart' => "Only {$p->stock} m of {$p->name} left in stock."]);
                }
            }

            $order = Order::create([
                'order_no' => $this->nextOrderNo(),
                'user_id' => $user['id'] ?? null,
                'name' => $user['name'], 'email' => $user['email'],
                'phone' => $address['phone'] ?? $user['phone'],
                'address' => $address,
                'payment_method' => $method,
                'gateway_order_id' => $gatewayOrderId,
                'payment_status' => $method === 'COD' ? 'COD' : 'Pending',
                'subtotal' => $t['sub'], 'discount' => $t['discount'], 'coupon_code' => $t['coupon'] ?: null,
                'shipping' => $t['ship'], 'tax' => $t['tax'], 'total' => $t['total'], 'express' => $express,
                'status' => 'Pending', 'notes' => $notes,
            ]);

            foreach ($t['items'] as $i) {
                $p = $locked[$i['product']->id];
                $order->items()->create([
                    'product_id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'price' => $p->price,
                    'cost_price' => $p->cost_price,
                    'qty' => $i['qty'], 'art' => $p->art, 'image' => optional($p->images()->first())->path,
                ]);
                $p->decrement('stock', $i['qty']);
            }

            $order->timeline()->create(['status' => 'Order Placed']);
            $this->cart->clear();

            return $order;
        });

        app(StoreMailer::class)->orderCreated($order->load('items'));

        return $order;
    }

    public function markPaid(Order $order, string $txn): void
    {
        $updated = DB::transaction(function () use ($order, $txn) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->payment_status, ['Paid', 'Refunded'], true)) {
                if ($locked->txn_id !== $txn) {
                    Log::critical('A second PayU transaction was verified for an already-paid order.', [
                        'order' => $locked->order_no,
                        'existing_transaction' => $locked->txn_id,
                        'new_transaction' => $txn,
                    ]);
                }
                return false;
            }

            if ($locked->status === 'Cancelled') {
                Log::critical('PayU confirmed payment for an order that was already cancelled and restocked.', [
                    'order' => $locked->order_no,
                    'transaction' => $txn,
                ]);
            }

            $locked->update(['payment_status' => 'Paid', 'txn_id' => $txn]);
            return true;
        });

        if (!$updated) {
            return;
        }

        app(StoreMailer::class)->paymentConfirmed($order->fresh());
    }

    public function markPaymentFailed(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->payment_status === 'Pending') {
                $locked->update(['payment_status' => 'Failed']);
            }
        });
    }

    public function cancelByCustomer(Order $order, PayUService $payu): Order
    {
        $claim = DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['Pending', 'Confirmed', 'Processing'], true)) {
                throw ValidationException::withMessages(['order' => 'This order can no longer be cancelled online. Please contact us for help.']);
            }

            if ($locked->payment_method === 'PayU' && $locked->payment_status === 'Paid') {
                if (!filled($locked->txn_id)) {
                    throw ValidationException::withMessages(['order' => 'The PayU transaction could not be identified. Please contact us to arrange your refund.']);
                }
                if (in_array($locked->refund_status, ['Processing', 'Pending', 'Refunded'], true)) {
                    throw ValidationException::withMessages(['order' => 'A refund request for this order is already being processed.']);
                }

                $token = 'SNX'.Str::upper(Str::random(20));
                $locked->update([
                    'refund_status' => 'Processing',
                    'refund_token' => $token,
                    'refund_request_id' => null,
                ]);

                return ['order' => $locked, 'refund_token' => $token];
            }

            if ($locked->payment_status === 'Paid') {
                throw ValidationException::withMessages(['order' => 'This paid order cannot be cancelled online. Please contact us for help.']);
            }

            return ['order' => $this->cancelLockedOrder($locked), 'refund_token' => null];
        });

        if ($claim['refund_token'] === null) {
            $cancelled = $claim['order'];
            app(StoreMailer::class)->orderStatusUpdated($cancelled->fresh());

            return $cancelled;
        }

        $refund = $payu->initiateRefund($claim['order'], $claim['refund_token']);
        if (!$refund['accepted']) {
            DB::transaction(function () use ($claim) {
                $locked = Order::whereKey($claim['order']->id)->lockForUpdate()->firstOrFail();
                if ($locked->refund_token === $claim['refund_token'] && $locked->refund_status === 'Processing') {
                    $locked->update(['refund_status' => 'Failed']);
                }
            });

            throw ValidationException::withMessages(['order' => 'PayU could not accept the refund request. Please contact us for help.']);
        }

        $cancelled = DB::transaction(function () use ($claim, $refund) {
            $locked = Order::whereKey($claim['order']->id)->lockForUpdate()->firstOrFail();
            if ($locked->refund_token !== $claim['refund_token'] || $locked->payment_status !== 'Paid') {
                throw new RuntimeException('The order changed while the PayU refund was being submitted.');
            }

            $locked->update([
                'refund_status' => 'Pending',
                'refund_request_id' => $refund['request_id'],
            ]);

            return $locked->status === 'Cancelled' ? $locked : $this->cancelLockedOrder($locked);
        });

        app(StoreMailer::class)->orderStatusUpdated($cancelled->fresh());

        return $cancelled;
    }

    public function refundCancelledPayUOrder(Order $order, PayUService $payu): bool
    {
        $claim = DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (
                $locked->status !== 'Cancelled'
                || $locked->payment_method !== 'PayU'
                || $locked->payment_status !== 'Paid'
                || in_array($locked->refund_status, ['Processing', 'Pending', 'Refunded', 'Failed'], true)
                || !filled($locked->txn_id)
            ) {
                return null;
            }

            $token = 'SNX'.Str::upper(Str::random(20));
            $locked->update([
                'refund_status' => 'Processing',
                'refund_token' => $token,
                'refund_request_id' => null,
            ]);

            return ['order' => $locked, 'refund_token' => $token];
        });

        if (!$claim) {
            return false;
        }

        $refund = $payu->initiateRefund($claim['order'], $claim['refund_token']);
        if (!$refund['accepted']) {
            Order::whereKey($claim['order']->id)
                ->where('refund_token', $claim['refund_token'])
                ->where('refund_status', 'Processing')
                ->update(['refund_status' => 'Failed']);

            return false;
        }

        Order::whereKey($claim['order']->id)
            ->where('refund_token', $claim['refund_token'])
            ->where('refund_status', 'Processing')
            ->update([
                'refund_status' => 'Pending',
                'refund_request_id' => $refund['request_id'],
            ]);

        return true;
    }

    public function syncPayURefund(Order $order, PayUService $payu): bool
    {
        if ($order->payment_method !== 'PayU' || !filled($order->refund_request_id)) {
            return false;
        }

        $refund = $payu->refundStatus((string) $order->refund_request_id);
        if (
            strtolower((string) ($refund['action'] ?? '')) !== 'refund'
            || trim((string) ($refund['mihpayid'] ?? '')) !== (string) $order->txn_id
            || (string) ($refund['token'] ?? '') !== (string) $order->refund_token
            || $payu->amountInPaise($refund['amt'] ?? null) !== (int) round((float) $order->total * 100)
        ) {
            throw new RuntimeException('PayU refund details do not match the stored order.');
        }

        $status = strtolower((string) ($refund['status'] ?? ''));
        if (!in_array($status, ['success', 'failure'], true)) {
            return false;
        }

        return DB::transaction(function () use ($order, $refund, $status) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (
                $locked->refund_request_id !== (string) $refund['request_id']
                || $locked->refund_token !== (string) $refund['token']
                || $locked->txn_id !== trim((string) $refund['mihpayid'])
            ) {
                return false;
            }

            $locked->update($status === 'success'
                ? ['refund_status' => 'Refunded', 'payment_status' => 'Refunded']
                : ['refund_status' => 'Failed']);

            return true;
        });
    }

    public function syncPendingPayURefunds(PayUService $payu): int
    {
        $orders = Order::where('payment_method', 'PayU')
            ->where('refund_status', 'Pending')
            ->whereNotNull('refund_request_id')
            ->get();
        $updated = 0;

        foreach ($orders as $order) {
            try {
                $updated += (int) $this->syncPayURefund($order, $payu);
            } catch (ConnectionException|RuntimeException $exception) {
                Log::warning('PayU refund status could not be synchronized.', [
                    'order' => $order->order_no,
                    'request_id' => $order->refund_request_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $updated;
    }

    public function expireUnpaidPayUOrders(): int
    {
        $cutoff = now()->subMinutes(30);
        $orderIds = Order::where('payment_method', 'PayU')
            ->whereIn('payment_status', ['Pending', 'Failed'])
            ->where('status', 'Pending')
            ->where('created_at', '<=', $cutoff)
            ->pluck('id');
        $expired = 0;

        foreach ($orderIds as $orderId) {
            $order = DB::transaction(function () use ($orderId, $cutoff) {
                $order = Order::whereKey($orderId)->lockForUpdate()->first();
                if (
                    !$order
                    || $order->payment_method !== 'PayU'
                    || !in_array($order->payment_status, ['Pending', 'Failed'], true)
                    || $order->status !== 'Pending'
                    || $order->created_at->gt($cutoff)
                ) {
                    return null;
                }

                foreach ($order->items()->with('product')->get() as $item) {
                    $item->product?->increment('stock', (float) $item->qty);
                }

                $order->status = 'Cancelled';
                if ($order->payment_status === 'Pending') {
                    $order->payment_status = 'Failed';
                }
                $order->save();
                $order->timeline()->firstOrCreate(['status' => 'Cancelled']);

                return $order;
            });

            if ($order) {
                app(StoreMailer::class)->orderStatusUpdated($order->fresh());
                $expired++;
            }
        }

        return $expired;
    }

    /** Admin status change — same rules as the theme's O.setStatus(). */
    public function setStatus(Order $order, string $status): Order
    {
        $previousStatus = $order->status;
        $updated = DB::transaction(function () use ($order, $status) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($status === 'Cancelled' && $order->status !== 'Cancelled') {
                return $this->cancelLockedOrder($order);
            }
            if ($status === 'Delivered' && $order->payment_status === 'COD') {
                $order->payment_status = 'Paid';
            }
            $order->status = $status;
            $order->save();

            $key = $status === 'Pending' ? 'Order Placed' : $status;
            if (!$order->timeline()->where('status', $key)->exists()) {
                $order->timeline()->create(['status' => $key]);
            }
            return $order;
        });

        if ($updated->status !== $previousStatus) {
            app(StoreMailer::class)->orderStatusUpdated($updated->fresh());
        }

        return $updated;
    }

    private function cancelLockedOrder(Order $order): Order
    {
        foreach ($order->items()->with('product')->get() as $item) {
            $item->product?->increment('stock', (float) $item->qty);
        }

        $order->status = 'Cancelled';
        $order->save();
        $order->timeline()->firstOrCreate(['status' => 'Cancelled']);

        return $order;
    }

    private function nextOrderNo(): string
    {
        $last = Order::lockForUpdate()->max('id') ?? 0;
        return 'SNX-' . (77291 + $last);
    }
}
