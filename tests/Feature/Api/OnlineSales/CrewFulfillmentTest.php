<?php

namespace Tests\Feature\Api\OnlineSales;

use App\Domains\Auth\Models\User;
use App\Jobs\CreateBiteshipShipmentJob;
use App\Http\Livewire\Backend\OnlineSales\OrderTable;
use App\Http\Livewire\Crew\IncomingOnlineOrderTable;
use App\Http\Controllers\Api\OnlineSales\CheckoutController;
use App\Http\Requests\OnlineSales\CheckoutRequest;
use App\Models\Customer;
use App\Services\Shipping\BiteshipService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\CreatesApplication;

class CrewFulfillmentTest extends TestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::enableForeignKeyConstraints();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('order_number')->nullable();
            $table->string('midtrans_order_id')->nullable();
            $table->decimal('total_price')->default(100);
            $table->decimal('discount')->default(0);
            $table->json('discount_details')->nullable();
            $table->string('payment')->nullable();
            $table->string('bank')->nullable();
            $table->string('status');
            $table->string('source');
            $table->dateTime('order_date')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_27_000001_add_crew_fulfillment_to_orders.php'))->up();
        (require database_path('migrations/2026_12_27_000002_create_crew_shipment_batches.php'))->up();
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('amount');
            $table->boolean('is_downpayment');
            $table->string('payment');
            $table->string('bank')->nullable();
            $table->string('trans_number');
            $table->timestamps();
        });
        Schema::create('order_shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_address_id')->nullable();
            $table->string('recipient_name')->default('Recipient');
            $table->string('recipient_phone')->default('123');
            $table->string('recipient_email')->nullable();
            $table->string('recipient_address')->default('Address');
            $table->string('area_id')->nullable();
            $table->string('area_name')->nullable();
            $table->string('postal_code')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->string('note')->nullable();
            $table->string('courier_company')->nullable();
            $table->string('courier_type')->nullable();
            $table->string('courier_name')->nullable();
            $table->string('courier_service_name')->nullable();
            $table->decimal('shipping_cost')->default(0);
            $table->decimal('insurance_cost')->default(0);
            $table->string('biteship_order_id')->nullable();
            $table->string('biteship_tracking_id')->nullable();
            $table->string('waybill_id')->nullable();
            $table->string('status')->default('pending');
            $table->json('raw_request')->nullable();
            $table->json('raw_response')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_28_000001_add_crew_allocation_to_shipments.php'))->up();
        (require database_path('migrations/2026_12_28_000002_remove_crew_shipment_batches.php'))->up();
        Schema::create('order_shipment_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_shipment_id');
            $table->string('status');
            $table->string('note')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('product_type')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('price')->default(1);
            $table->decimal('discount')->default(0);
            $table->json('discount_detail')->nullable();
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_male')->default(false);
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('sku');
            $table->string('product_name');
            $table->decimal('price');
            $table->timestamps();
        });
        Schema::create('product_actual_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('store_id');
            $table->integer('stock_quantity');
            $table->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 1, 'type' => 'crew', 'name' => 'Crew A', 'active' => true],
            ['id' => 2, 'type' => 'crew', 'name' => 'Crew B', 'active' => true],
            ['id' => 3, 'type' => 'user', 'name' => 'Customer', 'active' => true],
            ['id' => 4, 'type' => 'admin', 'name' => 'Admin', 'active' => true],
        ]);
        DB::table('customers')->insert(['id' => 1, 'full_name' => 'Customer']);
        config(['services.online_sales.payment_token' => 'test-token']);
        Queue::fake();
    }

    private function crew(int $id = 1): User
    {
        return User::without(['roles', 'permissions', 'store', 'personalData'])->findOrFail($id);
    }

    private function order(int $id, array $attributes = []): void
    {
        $attributes = array_merge([
            'id' => $id,
            'uuid' => "uuid-{$id}",
            'user_id' => 3,
            'customer_id' => 1,
            'order_number' => "ONL-{$id}",
            'midtrans_order_id' => "PAY-{$id}",
            'status' => 'pending',
            'source' => 'online',
            'crew_fulfillment' => true,
            'payment' => 'midtrans',
        ], $attributes);
        DB::table('orders')->insert($attributes);
        DB::table('order_shipments')->insert(['id' => $id, 'order_id' => $id, 'recipient_email' => 'test@example.test']);
        if ($attributes['crew_fulfillment'] && $attributes['status'] === 'pending') {
            DB::table('payments')->insert([
                'order_id' => $id, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
                'payment' => 'midtrans-snap', 'trans_number' => "TEST-{$id}",
            ]);
        }
    }

    public function test_checkout_flag_separates_new_and_legacy_workflows(): void
    {
        DB::table('products')->insert(['id' => 1, 'sku' => 'SKU1', 'product_name' => 'Product', 'price' => 100]);
        DB::table('product_actual_stocks')->insert(['product_id' => 1, 'store_id' => 1, 'stock_quantity' => 5]);
        config(['dummy.online_store' => 1, 'dummy.user' => 3]);
        $payload = [
            'address' => ['recipient_name' => 'Recipient', 'recipient_phone' => '1234567890', 'full_address' => 'Address', 'area_id' => 'area'],
            'items' => [['sku' => 'SKU1', 'qty' => 1]],
            'courier' => ['company' => 'jne', 'type' => 'reg', 'shipping_cost' => 0],
        ];
        $request = CheckoutRequest::create('/', 'POST', $payload);
        $request->setUserResolver(fn () => Customer::findOrFail(1));

        config(['services.online_sales.crew_fulfillment' => true]);
        $this->assertSame(201, (new CheckoutController())->store($request)->getStatusCode());
        $this->assertDatabaseHas('orders', ['status' => 'unpaid', 'crew_fulfillment' => true]);

        config(['services.online_sales.crew_fulfillment' => false]);
        $this->assertSame(201, (new CheckoutController())->store($request)->getStatusCode());
        $this->assertDatabaseHas('orders', ['status' => 'pending', 'crew_fulfillment' => false]);
    }

    public function test_payment_transitions_new_and_legacy_orders_without_dispatch(): void
    {
        $this->order(1, ['status' => 'unpaid']);
        $this->order(2, ['status' => 'pending', 'crew_fulfillment' => false]);
        $payment = fn ($id, $status) => $this->withHeader('Authorization', 'test-token')->postJson('/api/v1/online-sales/payments/confirm', [
            'midtrans_order_id' => "PAY-{$id}",
            'transaction_status' => $status,
            'transaction_id' => "TX-{$id}",
        ]);

        $payment(1, 'settlement')->assertOk();
        $payment(1, 'settlement')->assertOk();
        $payment(1, 'expire')->assertOk();
        $this->assertSame('pending', DB::table('orders')->where('id', 1)->value('status'));
        $this->assertSame(1, DB::table('payments')->where('order_id', 1)->count());
        Queue::assertNothingPushed();

        $payment(2, 'settlement')->assertOk();
        $this->assertSame('processing', DB::table('orders')->where('id', 2)->value('status'));
        Queue::assertNothingPushed();
    }

    public function test_count_and_selection_are_limited_to_visible_new_paid_online_orders(): void
    {
        $this->order(1);
        $this->order(2, ['pic_id' => 1]);
        $this->order(3, ['pic_id' => 2]);
        $this->order(4, ['status' => 'unpaid']);
        $this->order(5, ['crew_fulfillment' => false]);
        $this->order(6, ['source' => 'offline']);

        $this->actingAs($this->crew())->getJson('/crew/incoming-online-orders/count')->assertOk()->assertJson(['count' => 2]);
        $this->postJson('/crew/incoming-online-orders/orders/3/process')->assertUnprocessable();
        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
    }

    public function test_queue_displays_only_visible_pending_and_owned_processing_orders(): void
    {
        $this->order(1);
        $this->order(2, ['status' => 'processing', 'pic_id' => 1]);
        $this->order(3, ['status' => 'processing', 'pic_id' => 2]);
        $this->order(4, ['status' => 'unpaid']);

        $this->actingAs($this->crew())->getJson('/crew/incoming-online-orders')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['order_number' => 'ONL-1'])
            ->assertJsonFragment(['order_number' => 'ONL-2'])
            ->assertJsonMissing(['order_number' => 'ONL-3'])
            ->assertJsonMissing(['order_number' => 'ONL-4']);
    }

    public function test_crew_dashboard_table_only_shows_visible_orders(): void
    {
        $this->order(1);
        $this->order(2, ['status' => 'processing', 'pic_id' => 1]);
        $this->order(3, ['pic_id' => 2]);
        $this->order(4, ['status' => 'unpaid']);
        $this->order(5, ['crew_fulfillment' => false]);

        $this->actingAs($this->crew())->get('/crew')->assertOk()->assertSeeLivewire('crew.incoming-online-order-table');
        Livewire::test(IncomingOnlineOrderTable::class)
            ->assertSee('ONL-1')->assertSee('ONL-2')->assertSee('Process')->assertSee('Ready')->assertSee('Not eligible')
            ->assertDontSee('ONL-3')->assertDontSee('ONL-4')->assertDontSee('ONL-5');
    }

    public function test_table_process_enforces_ownership_and_assigns_pic(): void
    {
        $this->order(1);
        $this->order(2, ['pic_id' => 2]);
        $this->actingAs($this->crew());

        Http::fake(['*/v1/orders' => Http::response(['id' => 'ship-1', 'status' => 'confirmed'])]);
        Livewire::test(IncomingOnlineOrderTable::class)->call('process', 1)
            ->assertDispatched('crew-orders-changed')->assertSee('ship-1')->assertSeeHtml('data-crew-copy="ship-1"');
        $this->assertSame(1, DB::table('orders')->where('id', 1)->value('pic_id'));
        Livewire::test(IncomingOnlineOrderTable::class)->call('process', 2)->assertDispatched('crew-orders-error');
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_table_search_and_status_filter_respect_crew_visibility(): void
    {
        $this->order(1);
        $this->order(2, ['status' => 'processing', 'pic_id' => 1]);
        $this->order(3, ['status' => 'processing', 'pic_id' => 2]);
        $this->actingAs($this->crew());

        Livewire::test(IncomingOnlineOrderTable::class)
            ->set('search', 'ONL-1')->assertSee('ONL-1')->assertDontSee('ONL-2');
        Livewire::test(IncomingOnlineOrderTable::class)
            ->call('setFilter', 'order_status', 'processing')
            ->assertSee('ONL-2')->assertDontSee('ONL-1')->assertDontSee('ONL-3');
    }

    public function test_table_rechecks_role_between_livewire_requests(): void
    {
        $this->actingAs($this->crew());
        $table = Livewire::test(IncomingOnlineOrderTable::class);
        DB::table('users')->where('id', 1)->update(['type' => 'user']);
        $table->call('process', 1)->assertForbidden();
    }

    public function test_table_paginates_visible_orders(): void
    {
        foreach (range(101, 111) as $id) {
            $this->order($id);
            DB::table('orders')->where('id', $id)->update(['created_at' => sprintf('2026-01-%02d 00:00:00', $id - 100)]);
        }
        $this->actingAs($this->crew());

        Livewire::test(IncomingOnlineOrderTable::class)
            ->assertSee('ONL-111')->assertDontSee('ONL-101')
            ->call('nextPage')->assertSee('ONL-101')->assertDontSee('ONL-111');
    }

    public function test_table_eager_loads_order_details_without_per_order_queries(): void
    {
        DB::table('products')->insert(['id' => 1, 'sku' => 'SKU1', 'product_name' => 'Test product', 'price' => 100]);
        $addOrder = function (int $id) {
            $this->order($id, ['pic_id' => 1]);
            DB::table('order_items')->insert([
                'order_id' => $id, 'product_type' => \App\Models\Product::class,
                'product_id' => 1, 'quantity' => 1, 'price' => 100,
            ]);
        };
        $addOrder(1);
        $this->actingAs($this->crew());
        Livewire::test(IncomingOnlineOrderTable::class);
        DB::enableQueryLog();
        Livewire::test(IncomingOnlineOrderTable::class)->assertSee('Test product');
        $single = count(DB::getQueryLog());
        foreach (range(2, 8) as $id) {
            $addOrder($id);
        }
        DB::flushQueryLog();
        Livewire::test(IncomingOnlineOrderTable::class)->assertSee('Test product');
        $this->assertSame($single, count(DB::getQueryLog()));
    }

    public function test_dashboard_and_table_reject_inactive_and_non_crew_users(): void
    {
        $this->actingAs($this->crew(3))->get('/crew')->assertRedirect();
        $this->actingAs($this->crew(3));
        Livewire::test(IncomingOnlineOrderTable::class)->assertForbidden();

        $user = $this->crew();
        $this->actingAs($user);
        DB::table('users')->where('id', 1)->update(['active' => false]);
        Livewire::test(IncomingOnlineOrderTable::class)->assertForbidden();
    }

    public function test_non_crew_cannot_access_orders_or_process(): void
    {
        $this->order(1);
        $this->actingAs($this->crew(3))->getJson('/crew/incoming-online-orders/count')->assertRedirect();
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertRedirect();
    }

    public function test_pending_status_alone_does_not_authorize_an_unpaid_order(): void
    {
        $this->order(1);
        DB::table('payments')->where('order_id', 1)->delete();
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')
            ->assertUnprocessable();
    }

    public function test_assignment_rechecks_the_current_crew_role(): void
    {
        $this->order(1);
        $crew = $this->crew();
        $this->actingAs($crew);
        DB::table('users')->where('id', 1)->update(['type' => 'user']);
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertForbidden();
        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
    }

    public function test_queue_query_count_does_not_grow_per_order(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $this->actingAs($this->crew());
        DB::enableQueryLog();
        $this->getJson('/crew/incoming-online-orders')->assertOk();
        $single = count(DB::getQueryLog());
        for ($id = 2; $id <= 8; $id++) {
            $this->order($id, ['pic_id' => 1]);
        }
        DB::flushQueryLog();
        $this->getJson('/crew/incoming-online-orders')->assertOk();
        $this->assertSame($single, count(DB::getQueryLog()));
    }

    public function test_process_route_uses_csrf_protected_web_middleware(): void
    {
        $route = app('router')->getRoutes()->getByName('crew.incoming-online.process');
        $this->assertContains(\App\Http\Middleware\VerifyCsrfToken::class, app('router')->gatherRouteMiddleware($route));
    }

    public function test_legacy_order_endpoints_cannot_expose_or_modify_new_workflow_orders(): void
    {
        $this->order(1);
        $this->getJson('/api/orders?keyword=ONL-1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/incoming-orders?keyword=ONL-1')->assertOk()->assertExactJson([]);
        $this->getJson('/api/order/1')->assertRedirect();
        $this->postJson('/api/send-payment', [
            'order_id' => 1, 'user_id' => 3, 'payment' => 'cash', 'amount' => 100, 'transaction_number' => 'test',
        ])->assertRedirect();

        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
            \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        ]);
        $this->actingAs($this->crew(3))->get('/print-bill/1')->assertRedirect();
        $this->get('/order-payment/uuid-1')->assertRedirect();
    }

    public function test_legacy_order_detail_and_payment_remain_available(): void
    {
        $this->order(1, ['crew_fulfillment' => false]);
        $this->getJson('/api/order/1')->assertOk()->assertJsonPath('id', 1);
        $this->postJson('/api/send-payment', [
            'order_id' => 1, 'user_id' => 3, 'payment' => 'cash', 'amount' => 100, 'transaction_number' => 'legacy-payment',
        ])->assertOk();
        $this->assertSame('completed', DB::table('orders')->where('id', 1)->value('status'));
    }

    public function test_unapproved_new_shipment_job_does_not_call_biteship(): void
    {
        $this->order(1);
        $this->order(2, ['crew_fulfillment' => false, 'status' => 'processing']);
        Http::fake();
        (new CreateBiteshipShipmentJob(1))->handle(app(BiteshipService::class));
        (new CreateBiteshipShipmentJob(2))->handle(app(BiteshipService::class));
        Http::assertNothingSent();
    }

    public function test_processing_creates_one_shipment_and_blocks_competing_crew(): void
    {
        $this->order(1);
        $other = $this->crew(2);
        Http::fake(function ($request) use ($other) {
            $this->assertSame('sending', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
            try {
                app(\App\Services\Crew\IncomingOnlineOrders::class)->process($other, 1, app(BiteshipService::class));
                $this->fail('Concurrent allocation should be rejected.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }

            return Http::response(['id' => 'ship-1', 'status' => 'confirmed', 'courier' => ['waybill_id' => 'WB-1']]);
        });

        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')
            ->assertOk()->assertJsonPath('biteship_order_id', 'ship-1')->assertJsonPath('waybill_id', 'WB-1');
        $this->assertSame(1, DB::table('orders')->where('id', 1)->value('pic_id'));
        $this->assertSame('processing', DB::table('orders')->where('id', 1)->value('status'));
        $this->assertSame('created', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/orders') && $request['delivery_type'] === 'now');
        Queue::assertNothingPushed();
    }

    public function test_rejected_shipment_keeps_pic_and_allows_only_that_crew_to_retry(): void
    {
        $this->order(1);
        Http::fake(['*/v1/orders' => Http::sequence()->push(['message' => 'invalid'], 422)
            ->push(['id' => 'ship-1', 'status' => 'confirmed'], 200)]);

        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')
            ->assertUnprocessable()->assertJsonPath('allocation_status', 'failed');
        $this->assertSame(1, DB::table('orders')->where('id', 1)->value('pic_id'));
        $this->actingAs($this->crew(2))->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_timeout_blocks_retry_until_reconciled(): void
    {
        $this->order(1);
        $service = $this->mock(BiteshipService::class);
        $service->shouldReceive('createOrder')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('timeout'));
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')
            ->assertStatus(409)->assertJsonPath('allocation_status', 'unknown');
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
        $this->assertSame('unknown', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
    }

    public function test_server_error_and_success_without_order_id_are_uncertain(): void
    {
        $this->order(1);
        $this->order(2);
        Http::fake(['*/v1/orders' => Http::sequence()->push(['message' => 'unavailable'], 500)
            ->push(['status' => 'confirmed'], 200)]);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')
            ->assertStatus(409)->assertJsonPath('allocation_status', 'unknown');
        $this->postJson('/crew/incoming-online-orders/orders/2/process')
            ->assertStatus(409)->assertJsonPath('allocation_status', 'unknown');
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
        $this->postJson('/crew/incoming-online-orders/orders/2/process')->assertUnprocessable();
        Http::assertSentCount(2);
    }

    public function test_stale_response_cannot_override_reconciled_attempt(): void
    {
        $this->order(1);
        Http::fake(function () {
            DB::table('order_shipments')->where('order_id', 1)->update([
                'crew_allocation_status' => 'failed', 'crew_allocation_token' => null,
                'crew_allocation_error' => 'Reconciled by administrator.',
            ]);
            return Http::response(['id' => 'old-response', 'status' => 'confirmed']);
        });
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertStatus(409);
        $this->assertNull(DB::table('order_shipments')->where('order_id', 1)->value('biteship_order_id'));
        $this->assertSame('unknown', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
    }

    public function test_late_response_warns_when_another_shipment_is_already_recorded(): void
    {
        $this->order(1);
        Http::fake(function () {
            DB::table('order_shipments')->where('order_id', 1)->update([
                'crew_allocation_status' => 'created', 'crew_allocation_token' => null,
                'biteship_order_id' => 'new-shipment',
            ]);
            return Http::response(['id' => 'late-shipment', 'status' => 'confirmed']);
        });
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertStatus(409);
        $shipment = DB::table('order_shipments')->where('order_id', 1)->first();
        $this->assertSame('new-shipment', $shipment->biteship_order_id);
        $this->assertStringContainsString('late Biteship response', $shipment->crew_allocation_error);
    }

    public function test_successful_shipment_does_not_overwrite_concurrent_cancellation(): void
    {
        $this->order(1);
        Http::fake(function () {
            DB::table('orders')->where('id', 1)->update(['status' => 'cancelled']);
            return Http::response(['id' => 'ship-1', 'status' => 'confirmed']);
        });
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertOk();
        $this->assertSame('cancelled', DB::table('orders')->where('id', 1)->value('status'));
    }

    public function test_admin_reconciliation_requires_matching_biteship_reference(): void
    {
        $this->order(1, ['pic_id' => 1]);
        DB::table('order_shipments')->where('order_id', 1)->update(['crew_allocation_status' => 'unknown']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/orders/ship-1' => Http::sequence()
            ->push(['id' => 'ship-1', 'reference_id' => 'other-order'])
            ->push(['id' => 'ship-1', 'reference_id' => 'ONL-1', 'status' => 'confirmed'])]);
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'created', 'confirmation' => '1', 'biteship_order_id' => 'ship-1',
        ])->assertRedirect();
        $this->assertSame('unknown', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'created', 'confirmation' => '1', 'biteship_order_id' => 'ship-1',
        ])->assertRedirect();
        $this->assertSame('created', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->assertSame('ship-1', DB::table('order_shipments')->where('order_id', 1)->value('biteship_order_id'));
    }

    public function test_admin_can_clear_an_interrupted_attempt_only_after_confirmation(): void
    {
        $this->order(1, ['pic_id' => 1]);
        DB::table('order_shipments')->where('order_id', 1)->update([
            'crew_allocation_status' => 'sending', 'crew_allocation_token' => 'old-attempt',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'not_created',
        ])->assertSessionHasErrors('confirmation');
        $this->assertSame('sending', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'not_created', 'confirmation' => '1',
        ])->assertRedirect();
        $this->assertSame('failed', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->assertNull(DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_token'));
        Http::fake(['*/v1/orders' => Http::response(['id' => 'ship-1', 'status' => 'confirmed'])]);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertOk();
    }

    public function test_admin_processes_paid_legacy_order_and_takes_over_crew_pic(): void
    {
        $this->order(1, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 1]);
        DB::table('payments')->insert([
            'order_id' => 1, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
            'payment' => 'midtrans-snap', 'trans_number' => 'legacy-paid',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(function () {
            $this->assertSame('sending', DB::table('order_shipments')->where('id', 1)->value('crew_allocation_status'));
            try {
                app(\App\Services\Crew\IncomingOnlineOrders::class)->process($this->crew(2), 1, app(BiteshipService::class));
                $this->fail('A competing request must not allocate the shipment.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }

            return Http::response(['id' => 'admin-ship', 'status' => 'confirmed', 'courier' => ['waybill_id' => 'WB-1']]);
        });

        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/retry-shipment')
            ->assertRedirect()->assertSessionHas('flash_success');
        $this->assertDatabaseHas('orders', ['id' => 1, 'pic_id' => 4, 'status' => 'processing']);
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'admin-ship', 'waybill_id' => 'WB-1']);
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_admin_can_take_over_a_crew_order_but_crew_cannot_take_it_back(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(function () {
            try {
                app(\App\Services\Crew\IncomingOnlineOrders::class)->process($this->crew(4), 1, app(BiteshipService::class));
                $this->fail('A competing admin must not allocate the reserved shipment.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }

            return Http::response(['id' => 'admin-ship', 'status' => 'confirmed']);
        });
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/retry-shipment')
            ->assertSessionHas('flash_success');
        $this->assertDatabaseHas('orders', ['id' => 1, 'pic_id' => 4]);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process')->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_admin_reprocess_preserves_old_biteship_id_without_verification(): void
    {
        $this->order(1, ['status' => 'processing', 'pic_id' => 1]);
        DB::table('payments')->insert([
            'order_id' => 1, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
            'payment' => 'midtrans-snap', 'trans_number' => 'paid',
        ]);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'courier_not_found', 'biteship_order_id' => 'old-ship',
            'waybill_id' => 'old-waybill', 'crew_allocation_status' => 'created',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/orders' => Http::response(['id' => 'new-ship', 'status' => 'confirmed'])]);
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/retry-shipment', [
            'reprocess' => 1,
        ])->assertSessionHas('flash_success');
        Http::assertSentCount(1);

        $this->assertDatabaseHas('orders', ['id' => 1, 'pic_id' => 4]);
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'new-ship']);
        $old = DB::table('order_shipment_histories')->where('note', 'Previous shipment replaced after courier not found')->first();
        $this->assertSame('old-ship', json_decode($old->raw_payload, true)['biteship_order_id']);
        $this->assertSame('old-waybill', json_decode($old->raw_payload, true)['waybill_id']);
        config(['biteship.webhook_signature_key' => null, 'biteship.webhook_signature_secret' => null, 'biteship.webhook_token' => 'test-webhook']);
        $this->withHeader('Authorization', 'test-webhook')->postJson('/api/v1/online-sales/webhooks/biteship', [
            'event' => 'order.status', 'order_id' => 'old-ship', 'status' => 'cancelled',
        ])->assertNotFound();
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'new-ship', 'status' => 'confirmed']);
    }

    public function test_reprocessing_rejects_other_shipment_statuses(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'allocated', 'biteship_order_id' => 'old-ship', 'crew_allocation_status' => 'created',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake();
        $this->actingAs($this->crew(4));
        $this->post('/admin/online-sales/order/1/retry-shipment', [
            'reprocess' => 1,
        ])->assertSessionHas('flash_danger');
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'old-ship', 'status' => 'allocated']);
        Http::assertNothingSent();
    }

    public function test_reprocessing_timeout_preserves_previous_id_and_blocks_another_attempt(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'courier_not_found', 'biteship_order_id' => 'old-ship', 'crew_allocation_status' => 'created',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        $biteship = $this->mock(BiteshipService::class);
        $biteship->shouldNotReceive('getOrder');
        $biteship->shouldReceive('createOrder')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('timeout'));
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/retry-shipment', [
            'reprocess' => 1,
        ])->assertSessionHas('flash_danger');
        $this->post('/admin/online-sales/order/1/retry-shipment')->assertSessionHas('flash_danger');
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => null, 'crew_allocation_status' => 'unknown']);
        $old = DB::table('order_shipment_histories')->where('note', 'Previous shipment replaced after courier not found')->first();
        $this->assertSame('old-ship', json_decode($old->raw_payload, true)['biteship_order_id']);
    }

    public function test_admin_cannot_process_unpaid_cancelled_or_uncertain_shipments(): void
    {
        $this->order(1);
        $this->order(2);
        $this->order(3);
        DB::table('payments')->where('order_id', 1)->delete();
        DB::table('order_shipments')->where('id', 2)->update(['status' => 'canceled']);
        DB::table('order_shipments')->where('id', 3)->update(['crew_allocation_status' => 'unknown']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake();
        $this->actingAs($this->crew(4));
        foreach ([1, 2, 3] as $id) {
            $this->post("/admin/online-sales/order/{$id}/retry-shipment")->assertSessionHas('flash_danger');
        }
        Http::assertNothingSent();
        $this->assertNull(DB::table('orders')->where('id', 2)->value('pic_id'));
    }

    public function test_admin_can_reconcile_uncertain_legacy_shipment(): void
    {
        $this->order(1, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 4]);
        DB::table('order_shipments')->where('id', 1)->update(['crew_allocation_status' => 'unknown']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/orders/ship-1' => Http::response([
            'id' => 'ship-1', 'reference_id' => 'ONL-1', 'status' => 'confirmed',
        ])]);
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'created', 'confirmation' => '1', 'biteship_order_id' => 'ship-1',
        ])->assertSessionHas('flash_success');
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'ship-1', 'crew_allocation_status' => 'created']);
    }

    public function test_admin_can_reprocess_courier_not_found_without_existing_id(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'courier_not_found', 'crew_allocation_status' => 'failed',
        ]);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/orders' => Http::response(['id' => 'ship-1', 'status' => 'confirmed'])]);
        $this->actingAs($this->crew(4))->post('/admin/online-sales/order/1/retry-shipment', [
            'reprocess' => 1,
        ])->assertSessionHas('flash_success');
        $this->assertDatabaseHas('order_shipments', ['id' => 1, 'biteship_order_id' => 'ship-1']);
        Http::assertSentCount(1);
    }

    public function test_crew_reprocesses_another_users_legacy_order_without_verification(): void
    {
        $this->order(1, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 4]);
        DB::table('payments')->insert([
            'order_id' => 1, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
            'payment' => 'midtrans-snap', 'trans_number' => 'paid-legacy',
        ]);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'courier_not_found', 'biteship_order_id' => 'old-ship',
            'waybill_id' => 'old-waybill', 'crew_allocation_status' => 'created',
        ]);
        $this->actingAs($this->crew());
        $this->getJson('/crew/incoming-online-orders')->assertOk()
            ->assertJsonFragment(['order_number' => 'ONL-1', 'reprocess_eligible' => true]);
        Http::fake(function ($request) {
            $this->assertSame('POST', $request->method());
            try {
                app(\App\Services\Crew\IncomingOnlineOrders::class)->process($this->crew(2), 1, app(BiteshipService::class), true);
                $this->fail('Concurrent reprocessing must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }

            return Http::response(['id' => 'new-ship', 'status' => 'confirmed', 'courier' => ['waybill_id' => 'new-waybill']]);
        });
        Livewire::test(IncomingOnlineOrderTable::class)->assertSee('Reprocess')
            ->call('reprocess', 1)->assertDispatched('crew-orders-changed')
            ->assertSee('new-ship')->assertSee('new-waybill');
        $this->assertDatabaseHas('orders', ['id' => 1, 'pic_id' => 1]);
        $history = DB::table('order_shipment_histories')->where('note', 'Previous shipment replaced after courier not found')->first();
        $this->assertSame('old-ship', json_decode($history->raw_payload, true)['biteship_order_id']);
        $this->assertSame(1, json_decode($history->raw_payload, true)['actor_id']);
        Http::assertSentCount(1);
    }

    public function test_crew_list_shows_paid_courier_not_found_orders_regardless_of_pic(): void
    {
        $this->order(1, ['pic_id' => 2]);
        $this->order(2, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 4]);
        $this->order(3, ['pic_id' => 2]);
        $this->order(4, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 4]);
        DB::table('payments')->insert([
            'order_id' => 2, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
            'payment' => 'midtrans-snap', 'trans_number' => 'legacy-visible',
        ]);
        DB::table('order_shipments')->whereIn('id', [1, 2, 4])->update(['status' => 'courier_not_found']);
        $this->actingAs($this->crew())->getJson('/crew/incoming-online-orders')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['order_number' => 'ONL-1'])
            ->assertJsonFragment(['order_number' => 'ONL-2'])
            ->assertJsonMissing(['order_number' => 'ONL-3'])
            ->assertJsonMissing(['order_number' => 'ONL-4']);
    }

    public function test_crew_reprocess_blocks_unpaid_offline_cancelled_and_uncertain_orders(): void
    {
        foreach (range(1, 6) as $id) {
            $this->order($id);
            DB::table('order_shipments')->where('id', $id)->update([
                'status' => 'courier_not_found', 'biteship_order_id' => "old-{$id}", 'crew_allocation_status' => 'created',
            ]);
        }
        DB::table('payments')->where('order_id', 1)->delete();
        DB::table('orders')->where('id', 2)->update(['source' => 'offline']);
        DB::table('orders')->where('id', 3)->update(['status' => 'cancelled']);
        DB::table('order_shipments')->where('id', 4)->update(['crew_allocation_status' => 'sending']);
        DB::table('order_shipments')->where('id', 5)->update(['crew_allocation_status' => 'unknown', 'biteship_order_id' => null]);
        DB::table('order_shipments')->where('id', 6)->update(['status' => 'allocated']);
        Http::fake();
        $this->actingAs($this->crew());
        foreach (range(1, 6) as $id) {
            $this->postJson("/crew/incoming-online-orders/orders/{$id}/process", ['reprocess' => true])->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_crew_can_retry_rejected_legacy_reprocessing(): void
    {
        $this->order(1, ['crew_fulfillment' => false, 'status' => 'processing', 'pic_id' => 2]);
        DB::table('payments')->insert([
            'order_id' => 1, 'user_id' => 3, 'amount' => 100, 'is_downpayment' => false,
            'payment' => 'midtrans-snap', 'trans_number' => 'paid-retry',
        ]);
        DB::table('order_shipments')->where('id', 1)->update([
            'status' => 'courier_not_found', 'biteship_order_id' => 'old-ship', 'crew_allocation_status' => 'created',
        ]);
        Http::fake(['*/v1/orders' => Http::sequence()->push(['message' => 'invalid'], 422)
            ->push(['id' => 'new-ship', 'status' => 'confirmed'])]);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/orders/1/process', ['reprocess' => true])
            ->assertUnprocessable()->assertJsonPath('allocation_status', 'failed');
        $this->getJson('/crew/incoming-online-orders')->assertJsonFragment(['reprocess_eligible' => true]);
        $this->postJson('/crew/incoming-online-orders/orders/1/process', ['reprocess' => true])->assertOk()
            ->assertJsonPath('biteship_order_id', 'new-ship');
        Http::assertSentCount(2);
    }

    public function test_admin_table_displays_copyable_ids_and_shipment_actions(): void
    {
        $this->order(1);
        $this->order(2);
        $this->order(3);
        DB::table('orders')->update(['created_at' => now(), 'updated_at' => now()]);
        DB::table('order_shipments')->where('id', 2)->update([
            'status' => 'courier_not_found', 'biteship_order_id' => 'ship-2', 'waybill_id' => 'WB-2',
            'biteship_tracking_id' => 'tracking-2', 'crew_allocation_status' => 'created',
        ]);
        DB::table('order_shipments')->where('id', 3)->update(['status' => 'cancelled']);
        $this->actingAs($this->crew(4));
        Livewire::test(OrderTable::class)
            ->assertSee('ONL-1')->assertSee('Process')->assertSee('Reprocess')
            ->assertSee('Contact the customer immediately and process the refund in Midtrans.')
            ->assertSeeHtml('data-shipment-copy="ship-2"')->assertSeeHtml('data-shipment-copy="WB-2"')
            ->assertSeeHtml('href="' . route('admin.online-sales.order.track-shipment', 2) . '"')
            ->assertDontSeeHtml('href="' . route('admin.online-sales.order.track-shipment', 1) . '"');
        $this->actingAs($this->crew());
        Livewire::test(OrderTable::class)->assertForbidden();
    }

    public function test_admin_tracking_page_displays_history_and_empty_state(): void
    {
        $this->order(1);
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('area')->nullable();
            $table->boolean('enabled');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
        });
        DB::table('order_shipments')->where('id', 1)->update(['biteship_tracking_id' => 'tracking-1']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/trackings/tracking-1' => Http::sequence()
            ->push(['success' => true, 'history' => [
                ['status' => 'picked', 'note' => 'Item picked up', 'service_type' => 'instant', 'updated_at' => '2021-03-16T23:43:00+07:00'],
                ['status' => 'delivered', 'note' => 'Delivered safely', 'service_type' => 'instant', 'updated_at' => '2021-03-17T11:15:00+07:00'],
            ]])
            ->push(['success' => true, 'history' => []])]);

        $admin = $this->crew(4);
        $admin->setRelation('roles', new \Illuminate\Database\Eloquent\Collection());
        $admin->setRelation('permissions', new \Illuminate\Database\Eloquent\Collection());
        $this->withoutExceptionHandling()->actingAs($admin)->get('/admin/online-sales/order/1/track-shipment')
            ->assertOk()->assertSee('ONL-1')->assertSee('picked')->assertSee('Item picked up')
            ->assertSee('instant')->assertSee('2021-03-16T23:43:00+07:00')
            ->assertSee('delivered')->assertSee('Delivered safely');
        $this->get('/admin/online-sales/order/1/track-shipment')
            ->assertOk()->assertSee('No tracking history available yet.');
    }

    public function test_admin_tracking_redirects_with_alert_for_unavailable_or_invalid_responses(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update(['biteship_tracking_id' => 'tracking-1']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(['*/v1/trackings/tracking-1' => Http::sequence()
            ->push(['success' => false], 403)
            ->push(['success' => false], 500)
            ->push(['success' => false])
            ->push(['success' => true, 'history' => null])
            ->push(['success' => true, 'history' => [['note' => ['invalid']]]])
            ->push('not json')]);

        $this->actingAs($this->crew(4));
        for ($i = 0; $i < 6; $i++) {
            $this->get('/admin/online-sales/order/1/track-shipment')
                ->assertRedirect(route('admin.online-sales.order.index'))
                ->assertSessionHas('flash_danger', 'Tracking information is unavailable. Please try again later.');
        }
    }

    public function test_admin_tracking_redirects_on_connection_failure_or_missing_id(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update(['biteship_tracking_id' => 'tracking-1']);
        $this->withoutMiddleware([
            \App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus::class,
            \App\Domains\Auth\Http\Middleware\PasswordExpires::class,
        ]);
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection failed');
        });

        $this->actingAs($this->crew(4))->get('/admin/online-sales/order/1/track-shipment')
            ->assertRedirect(route('admin.online-sales.order.index'))
            ->assertSessionHas('flash_danger', 'Tracking information is unavailable. Please try again later.');
        DB::table('order_shipments')->where('id', 1)->update(['biteship_tracking_id' => null]);
        $this->get('/admin/online-sales/order/1/track-shipment')
            ->assertRedirect(route('admin.online-sales.order.index'))
            ->assertSessionHas('flash_danger', 'No tracking ID available yet for this order.');
    }

    public function test_crew_table_colors_order_and_shipment_statuses(): void
    {
        $this->order(1);
        DB::table('order_shipments')->where('id', 1)->update(['status' => 'courier_not_found']);
        $this->actingAs($this->crew());
        Livewire::test(IncomingOnlineOrderTable::class)
            ->assertSeeHtml('badge bg-warning')->assertSeeHtml('badge bg-danger')
            ->assertSee('Pending')->assertSee('Courier Not Found');
    }

    public function test_waybill_webhook_and_owned_order_history_appear_on_dashboard(): void
    {
        $this->order(1, ['pic_id' => 1, 'status' => 'processing']);
        $this->order(2, ['pic_id' => 1, 'status' => 'completed']);
        $this->order(3, ['pic_id' => 1, 'status' => 'cancelled']);
        $this->order(4, ['pic_id' => 2, 'status' => 'completed']);
        DB::table('order_shipments')->where('order_id', 1)->update(['biteship_order_id' => 'ship-1']);
        $this->actingAs($this->crew());
        $table = Livewire::test(IncomingOnlineOrderTable::class)->assertDontSee('WB-1');
        config(['biteship.webhook_signature_key' => null, 'biteship.webhook_signature_secret' => null, 'biteship.webhook_token' => 'test-webhook']);
        $this->withHeader('Authorization', 'test-webhook')->postJson('/api/v1/online-sales/webhooks/biteship', [
            'event' => 'order.waybill_id', 'order_id' => 'ship-1', 'courier_waybill_id' => 'WB-1',
        ])->assertOk();
        $table->dispatch('refresh-crew-orders')
            ->assertSee('ship-1')->assertSee('WB-1')->assertSeeHtml('data-crew-copy="WB-1"')
            ->assertSee('ONL-2')->assertSee('ONL-3')->assertDontSee('ONL-4');
        $this->getJson('/crew/incoming-online-orders')->assertJsonFragment(['waybill_id' => 'WB-1']);
    }

    public function test_batch_removal_refuses_unresolved_items_and_preserves_known_failure(): void
    {
        (require database_path('migrations/2026_12_27_000002_create_crew_shipment_batches.php'))->up();
        $this->order(1, ['pic_id' => 1]);
        DB::table('crew_shipment_batches')->insert(['id' => 1, 'user_id' => 1, 'status' => 'finished']);
        DB::table('crew_shipment_batch_items')->insert(['batch_id' => 1, 'order_id' => 1, 'status' => 'unknown']);
        $migration = require database_path('migrations/2026_12_28_000002_remove_crew_shipment_batches.php');
        try {
            $migration->up();
            $this->fail('Unresolved batches must block migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Resolve', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('crew_shipment_batch_items'));
        DB::table('crew_shipment_batch_items')->update(['status' => 'failed', 'error' => 'Rejected']);
        $migration->up();
        $this->assertFalse(Schema::hasTable('crew_shipment_batches'));
        $this->assertSame('failed', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_status'));
        $this->assertSame('Rejected', DB::table('order_shipments')->where('order_id', 1)->value('crew_allocation_error'));
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_deleting_a_crew_user_clears_the_pic(): void
    {
        $this->order(1, ['pic_id' => 1]);
        DB::table('users')->where('id', 1)->delete();
        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
    }
}
