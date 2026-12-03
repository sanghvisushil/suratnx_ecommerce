<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Str;
use App\Services\CartService;
use App\Services\OrderService;
use Tests\TestCase;

class StoreEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    public function test_shop_filters_by_fabric_colour_and_width(): void
    {
        $category = $this->createCategory();
        $matchingProduct = $this->createProduct($category, [
            'name' => 'Navy Cotton Fabric',
            'fabric' => 'Cotton',
            'colors' => 'Navy, Ivory',
            'width' => '58 inch',
        ]);
        $this->createProduct($category, [
            'name' => 'Red Cotton Fabric',
            'fabric' => 'Cotton',
            'colors' => 'Red',
            'width' => '58 inch',
        ]);

        $this->get(route('shop', [
            'fabric' => ['Cotton'],
            'colors' => ['Navy'],
            'width' => ['58 inch'],
        ]))
            ->assertOk()
            ->assertSee($matchingProduct->name)
            ->assertDontSee('Red Cotton Fabric');
    }

    public function test_fractional_quantities_are_accepted_by_the_cart_route(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category);

        $this->post(route('cart.add'), [
            'product_id' => $product->id,
            'qty' => '2.25',
        ])->assertRedirect();

        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'qty' => '2.25',
        ]);
    }

    public function test_fractional_order_items_keep_the_cost_at_order_time(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category, ['stock' => 10, 'cost_price' => 40]);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->app['session']->driver()->start();

        $cart = app(CartService::class);
        $this->assertTrue($cart->add($product->id, 2.25));
        $order = app(OrderService::class)->place(
            ['id' => $customer->id, 'name' => $customer->name, 'email' => $customer->email, 'phone' => '9876543210'],
            ['name' => $customer->name, 'phone' => '9876543210', 'line1' => '1 Test Street'],
            'COD'
        );

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'qty' => '2.25',
            'cost_price' => '40.00',
        ]);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'stock' => '7.75',
        ]);
    }

    public function test_customer_reviews_require_admin_approval_before_affecting_ratings(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category);
        $customer = $this->createUser();
        $order = $this->createOrder($customer);
        $this->createOrderItem($order, $product, 1, 40);

        $this->actingAs($customer)
            ->post(route('reviews.store', $product), [
                'rating' => 5,
                'comment' => 'Excellent quality',
            ])
            ->assertSessionHas('success');

        $review = ProductReview::firstOrFail();
        $this->assertSame('Pending', $review->status);
        $this->assertSame(0, (int) $product->fresh()->reviews_count);

        $admin = $this->createUser('admin');
        $this->actingAs($admin, 'admin')
            ->patch(route('admin.reviews.update', $review), ['status' => 'Approved'])
            ->assertSessionHas('success');

        $this->assertSame('Approved', $review->fresh()->status);
        $this->assertSame(5.0, $product->fresh()->rating);
        $this->assertSame(1, (int) $product->fresh()->reviews_count);
    }

    public function test_admin_reports_show_product_sales_profit_and_inventory_value(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category, ['price' => 100, 'cost_price' => 40, 'stock' => 8]);
        $customer = $this->createUser();
        $order = $this->createOrder($customer);
        $this->createOrderItem($order, $product, 2, 40, 100);

        $this->actingAs($this->createUser('admin'), 'admin')
            ->get(route('admin.reports'))
            ->assertOk()
            ->assertSee('₹200.00')
            ->assertSee('₹80.00')
            ->assertSee('₹120.00')
            ->assertSee('60.00%')
            ->assertSee('₹320.00');
    }

    public function test_customer_cancellation_queues_a_full_payu_refund_and_releases_stock(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category, ['stock' => 9]);
        $customer = $this->createUser();
        $order = $this->createPayUOrder($customer);
        $this->createOrderItem($order, $product, 1, 40);
        $this->configurePayU();
        Http::fake(['*' => Http::response(['status' => 1, 'request_id' => 'refund-req-1'], 200)]);

        $this->actingAs($customer)
            ->post(route('account.orders.cancel', $order))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'Cancelled',
            'payment_status' => 'Paid',
            'refund_status' => 'Pending',
            'refund_request_id' => 'refund-req-1',
        ]);
        $this->assertEquals(10, $product->fresh()->stock);
        Http::assertSent(function (HttpRequest $request) use ($order) {
            return $request['command'] === 'cancel_refund_transaction'
                && $request['var1'] === $order->txn_id
                && $request['var3'] === '200.00'
                && $request['hash'] === hash('sha512', 'test-key|cancel_refund_transaction|' . $order->txn_id . '|test-salt')
                && strlen($request['var2']) <= 23
                && $request['var5'] === route('webhooks.payu.refunds');
        });
    }

    public function test_rejected_payu_refund_does_not_cancel_or_restock_the_order(): void
    {
        $category = $this->createCategory();
        $product = $this->createProduct($category, ['stock' => 9]);
        $customer = $this->createUser();
        $order = $this->createPayUOrder($customer);
        $this->createOrderItem($order, $product, 1, 40);
        $this->configurePayU();
        Http::fake(['*' => Http::response(['status' => 0, 'msg' => 'Refund request failed'], 200)]);

        $this->actingAs($customer)
            ->post(route('account.orders.cancel', $order))
            ->assertSessionHasErrors('order');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'Processing',
            'payment_status' => 'Paid',
            'refund_status' => 'Failed',
        ]);
        $this->assertEquals(9, $product->fresh()->stock);
    }

    public function test_payu_refund_callback_verifies_and_records_a_completed_refund(): void
    {
        $customer = $this->createUser();
        $order = $this->createPayUOrder($customer, [
            'status' => 'Cancelled',
            'refund_status' => 'Pending',
            'refund_token' => 'SNXREFUNDTOKEN123',
            'refund_request_id' => 'refund-req-2',
        ]);
        $this->configurePayU();
        Http::fake(['*' => Http::response([
            'status' => 1,
            'transaction_details' => [
                'refund-req-2' => [
                    'refund-req-2' => [
                        'request_id' => 'refund-req-2',
                        'action' => 'refund',
                        'mihpayid' => $order->txn_id,
                        'token' => $order->refund_token,
                        'amt' => '200.00',
                        'status' => 'success',
                    ],
                ],
            ],
        ], 200)]);

        $this->post(route('webhooks.payu.refunds'), ['request_id' => 'refund-req-2'])
            ->assertNoContent();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'Refunded',
            'refund_status' => 'Refunded',
        ]);
    }

    public function test_late_payu_payment_for_cancelled_order_automatically_starts_its_refund(): void
    {
        $customer = $this->createUser();
        $order = $this->createPayUOrder($customer, [
            'status' => 'Cancelled',
            'payment_status' => 'Paid',
        ]);
        $this->configurePayU();
        Http::fake(['*' => Http::response(['status' => 1, 'request_id' => 'refund-req-late'], 200)]);

        $this->assertTrue(app(OrderService::class)->refundCancelledPayUOrder($order, app(\App\Services\PayUService::class)));

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'Cancelled',
            'refund_status' => 'Pending',
            'refund_request_id' => 'refund-req-late',
        ]);
    }

    public function test_duplicate_payu_payment_notification_does_not_downgrade_a_refunded_order(): void
    {
        $customer = $this->createUser();
        $order = $this->createPayUOrder($customer, [
            'status' => 'Cancelled',
            'payment_status' => 'Refunded',
            'refund_status' => 'Refunded',
        ]);

        app(OrderService::class)->markPaid($order, $order->txn_id);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'Refunded',
            'refund_status' => 'Refunded',
        ]);
    }

    private function createCategory(): Category
    {
        return Category::create([
            'name' => 'Test Fabrics',
            'slug' => 'test-fabrics-' . Str::lower(Str::random(5)),
            'code' => Str::upper(Str::random(5)),
            'is_active' => true,
        ]);
    }

    private function createProduct(Category $category, array $attributes = []): Product
    {
        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Test Fabric',
            'slug' => 'test-fabric-' . Str::lower(Str::random(8)),
            'sku' => Str::upper(Str::random(10)),
            'price' => 100,
            'cost_price' => 40,
            'stock' => 10,
            'width' => '58 inch',
            'fabric' => 'Cotton',
            'usage' => 'Apparel',
            'care' => 'Dry clean',
            'colors' => 'Navy, Ivory',
            'description' => 'Test fabric description',
            'tags' => [],
            'status' => 'active',
        ], $attributes));
    }

    private function createUser(string $role = 'customer'): User
    {
        return User::create([
            'name' => 'Test ' . ucfirst($role),
            'email' => Str::lower(Str::random(10)) . '@example.test',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function createOrder(User $customer): Order
    {
        return Order::create([
            'order_no' => 'SNX-' . Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => '9876543210',
            'address' => ['line1' => '1 Test Street'],
            'payment_method' => 'COD',
            'payment_status' => 'COD',
            'subtotal' => 200,
            'discount' => 0,
            'shipping' => 0,
            'tax' => 0,
            'total' => 200,
            'status' => 'Delivered',
        ]);
    }

    private function createPayUOrder(User $customer, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'order_no' => 'SNX-' . Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => '9876543210',
            'address' => ['line1' => '1 Test Street'],
            'payment_method' => 'PayU',
            'payment_status' => 'Paid',
            'txn_id' => 'payu-transaction-' . Str::lower(Str::random(8)),
            'gateway_order_id' => 'gateway-' . Str::lower(Str::random(8)),
            'subtotal' => 200,
            'discount' => 0,
            'shipping' => 0,
            'tax' => 0,
            'total' => 200,
            'status' => 'Processing',
        ], $attributes));
    }

    private function configurePayU(): void
    {
        config([
            'services.payu.key' => 'test-key',
            'services.payu.salt' => 'test-salt',
            'services.payu.mode' => 'test',
            'services.payu.payment_url' => 'https://test.payu.in/_payment',
            'services.payu.verify_url' => 'https://test.payu.in/merchant/postservice.php?form=2',
        ]);
    }

    private function createOrderItem(Order $order, Product $product, float $qty, float $cost, float $price = 100): OrderItem
    {
        return $order->items()->create([
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'price' => $price,
            'qty' => $qty,
            'cost_price' => $cost,
        ]);
    }
}
