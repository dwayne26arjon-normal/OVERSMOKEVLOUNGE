<?php

namespace Tests\Feature\Admin;

use App\Mail\OrderInvoiceMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Notifications\NewOrderReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminOrderManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_pagination_renders_only_the_current_page_number_with_navigation_arrows(): void
    {
        $paginator = new LengthAwarePaginator([], 100, 10, 7, ['path' => '/admin/orders']);
        $html = view('admin.pagination.scroll', compact('paginator'))->render();

        $this->assertStringContainsString('data-pagination-window', $html);
        $this->assertStringContainsString('Current page, 7', $html);
        $this->assertStringContainsString('rel="prev"', $html);
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertSame(1, substr_count($html, 'class="admin-pagination-number'));
    }

    public function test_order_list_shows_page_number_and_total_pages(): void
    {
        $admin = $this->createAdmin();
        $product = Product::create([
            'name' => 'Cloud Berry',
            'category' => 'E-liquids',
            'price' => 450,
            'stock' => 10,
            'is_active' => true,
        ]);
        foreach (range(1, 11) as $number) {
            $this->createOrder($product);
        }

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('Page 1 of 2')
            ->assertSee('data-pagination-window', false);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('Page 2 of 2');
    }

    public function test_admin_can_view_order_list_details_and_printable_invoice(): void
    {
        $admin = $this->createAdmin();
        $order = $this->createOrder();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('Customer Example')
            ->assertSee('class="order-row-needs-attention"', false)
            ->assertSee('View details')
            ->assertSee('Download CSV')
            ->assertSee(route('admin.orders.sales.export', ['range' => 'day']), false)
            ->assertSee(route('admin.orders.sales.export', ['range' => 'month']), false)
            ->assertSee(route('admin.orders.sales.export', ['range' => 'year']), false);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Customer information')
            ->assertSee('Ordered items')
            ->assertSee('statusConfirmDialog', false)
            ->assertSee('Update order status?')
            ->assertSee('Cloud Berry')
            ->assertSee('₱900.00')
            ->assertSee(route('admin.orders.invoice', $order), false)
            ->assertSee(route('admin.orders.invoice.email', $order), false);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.invoice', $order))
            ->assertOk()
            ->assertSee('Invoice '.$order->order_number)
            ->assertSee('Cloud Berry');
    }

    public function test_admin_can_filter_orders_by_status_with_the_status_dropdown(): void
    {
        $admin = $this->createAdmin();
        $processingOrder = $this->createOrder();
        $shippedOrder = $this->createOrder();
        $shippedOrder->update(['status' => 'shipped']);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.index', ['status' => 'shipped']))
            ->assertOk()
            ->assertSee('id="order-status-filter"', false)
            ->assertSee('onchange="this.form.requestSubmit()"', false)
            ->assertSee('All statuses')
            ->assertSee('Processing')
            ->assertSee('Shipped')
            ->assertSee('Completed')
            ->assertSee('Cancelled')
            ->assertDontSee('>Filter</button>', false)
            ->assertSee('value="shipped" selected', false)
            ->assertSee($shippedOrder->order_number)
            ->assertDontSee($processingOrder->order_number);
    }

    public function test_order_status_can_only_move_forward_and_completed_orders_are_locked(): void
    {
        $admin = $this->createAdmin();
        $order = $this->createOrder();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('value="shipped"', false)
            ->assertSee('value="cancelled"', false)
            ->assertDontSee('value="processing"', false);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->put(route('admin.orders.status', $order), ['status' => 'completed'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');
        $this->assertSame('processing', $order->fresh()->status);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.orders.status', $order), ['status' => 'shipped'])
            ->assertRedirect(route('admin.orders.show', $order));

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->put(route('admin.orders.status', $order), ['status' => 'processing'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');
        $this->assertSame('shipped', $order->fresh()->status);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.orders.status', $order), ['status' => 'completed'])
            ->assertRedirect(route('admin.orders.show', $order));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('This order is completed. Its status can no longer be changed.')
            ->assertDontSee('id="order-status-form"', false);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->put(route('admin.orders.status', $order), ['status' => 'shipped'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_admin_order_notifications_are_persistent_and_can_be_marked_read(): void
    {
        $admin = $this->createAdmin();
        $order = $this->createOrder();
        $admin->notify(new NewOrderReceived($order));
        $notification = $admin->notifications()->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.orders.notifications'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('processing_orders_count', 1)
            ->assertJsonPath('pending_refund_requests_count', 0)
            ->assertJsonPath('notifications.0.order_number', $order->order_number)
            ->assertJsonPath('notifications.0.buyer', $order->customer_name);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.orders.notifications.read', $notification->id))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.orders.notifications'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonPath('processing_orders_count', 1)
            ->assertJsonPath('notifications.0.read_at', fn ($value) => $value !== null);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('id="notificationButton"', false)
            ->assertSee('data-admin-orders-unread-count', false)
            ->assertSee('data-admin-refunds-unread-count', false)
            ->assertSee('Notifications')
            ->assertSee('Mark all read')
            ->assertSee('admin-notifications.js');
    }

    public function test_notification_order_links_use_https_behind_a_trusted_proxy(): void
    {
        $admin = $this->createAdmin();
        $order = $this->createOrder();
        $admin->notify(new NewOrderReceived($order));

        $this->actingAs($admin, 'admin')
            ->withHeader('X-Forwarded-Proto', 'https')
            ->getJson('/admin/orders/notifications')
            ->assertOk()
            ->assertJsonPath('notifications.0.url', fn (string $url): bool => str_starts_with($url, 'https://'));
    }

    public function test_admin_can_email_invoice_to_customer(): void
    {
        config(['mail.default' => 'smtp']);
        Mail::fake();
        $admin = $this->createAdmin();
        $order = $this->createOrder();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.orders.invoice.email', $order))
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('status', 'Invoice emailed to the customer.');

        Mail::assertSent(OrderInvoiceMail::class, function (OrderInvoiceMail $mail) use ($order): bool {
            return $mail->hasTo($order->customer_email)
                && $mail->order->is($order);
        });
    }

    public function test_invoice_is_not_reported_as_sent_when_mailer_only_logs_messages(): void
    {
        config(['mail.default' => 'log']);
        Mail::fake();
        $admin = $this->createAdmin();
        $order = $this->createOrder();

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->post(route('admin.orders.invoice.email', $order))
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors([
                'invoice' => 'Email delivery is not configured on this server. Configure SMTP in the hosting environment and try again.',
            ]);

        Mail::assertNothingSent();
    }

    public function test_admin_can_download_sales_csv_for_today(): void
    {
        $admin = $this->createAdmin();
        $order = $this->createOrder();
        $order->items()->create([
            'product_name' => 'Fruit Juice',
            'brand' => 'Cloud Co',
            'category' => 'Juice',
            'color' => 'Mango',
            'quantity' => 2,
            'unit_price' => 250,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.orders.sales.export', ['range' => 'day']));

        $response
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition');

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Order Total', $csv);
        $this->assertStringContainsString('Fruit Juice', $csv);
        $this->assertStringContainsString('Cloud Co', $csv);
        $this->assertStringContainsString('Mango', $csv);
        $this->assertStringContainsString('2', $csv);
        $this->assertStringContainsString('250.00', $csv);
        $this->assertStringContainsString('500.00', $csv);
        $this->assertStringContainsString('Range Total Sales', $csv);
    }

    public function test_cancelling_order_restores_stock_and_cannot_be_reopened(): void
    {
        $admin = $this->createAdmin();
        $product = Product::create([
            'name' => 'Cloud Berry',
            'category' => 'E-liquids',
            'price' => 450,
            'stock' => 8,
            'is_active' => true,
        ]);
        $order = $this->createOrder($product);
        $this->assertSame(8, $product->fresh()->stock);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.orders.status', $order), ['status' => 'cancelled'])
            ->assertRedirect(route('admin.orders.show', $order));
        $this->assertSame(10, $product->fresh()->stock);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->put(route('admin.orders.status', $order), ['status' => 'processing'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_cancelling_variant_order_restores_stock_and_cannot_be_reopened(): void
    {
        $admin = $this->createAdmin();
        $product = Product::create([
            'name' => 'Berry Juice',
            'category' => 'E-liquids',
            'price' => 450,
            'stock' => 8,
            'is_active' => true,
        ]);
        $variant = $product->variants()->create(['name' => 'Strawberry Ice', 'stock' => 8]);
        $order = $this->createOrder($product);
        $order->items()->update(['color' => 'Strawberry Ice']);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.orders.status', $order), ['status' => 'cancelled'])
            ->assertRedirect(route('admin.orders.show', $order));
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(10, $variant->fresh()->stock);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.orders.show', $order))
            ->put(route('admin.orders.status', $order), ['status' => 'processing'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('status');
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(10, $variant->fresh()->stock);
    }

    private function createAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->is_admin = true;
        $admin->save();

        return $admin;
    }

    private function createOrder(?Product $product = null): Order
    {
        $customer = User::factory()->create();
        $order = Order::create([
            'user_id' => $customer->id,
            'customer_name' => 'Customer Example',
            'customer_email' => $customer->email,
            'customer_phone' => '09123456789',
            'delivery_address' => '123 Example Street, Quezon City',
            'payment_method' => 'Cash on delivery',
            'status' => 'processing',
            'subtotal' => 900,
            'shipping_fee' => 0,
            'total' => 900,
        ]);
        $product ??= Product::create([
            'name' => 'Cloud Berry',
            'category' => 'E-liquids',
            'price' => 450,
            'stock' => 10,
            'is_active' => true,
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'brand' => 'Vape Co',
            'category' => $product->category,
            'quantity' => 2,
            'unit_price' => 450,
        ]);

        return $order;
    }
}
