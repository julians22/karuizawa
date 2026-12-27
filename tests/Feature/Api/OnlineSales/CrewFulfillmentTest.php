<?php

namespace Tests\Feature\Api\OnlineSales;

use App\Domains\Auth\Models\User;
use App\Jobs\CreateBiteshipShipmentJob;
use App\Jobs\ProcessCrewShipmentBatch;
use App\Http\Livewire\Crew\IncomingOnlineOrderTable;
use App\Http\Controllers\Api\OnlineSales\CheckoutController;
use App\Http\Requests\OnlineSales\CheckoutRequest;
use App\Models\Customer;
use App\Models\CrewShipmentBatch;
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
        config(['services.online_sales.payment_token' => 'test-token', 'biteship.label_hosts' => ['biteship.com']]);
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

    public function test_new_payment_transitions_without_dispatch_and_legacy_payment_still_dispatches(): void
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
        Queue::assertPushed(CreateBiteshipShipmentJob::class, 1);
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
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1, 3]])->assertUnprocessable();
        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1, 2]])->assertAccepted();
        $this->assertSame(1, DB::table('orders')->where('id', 1)->value('pic_id'));
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertUnprocessable();
        Queue::assertPushed(ProcessCrewShipmentBatch::class, 1);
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
            ->assertSee('ONL-1')->assertSee('ONL-2')->assertSee('Claim')->assertSee('Ready')->assertSee('Not eligible')
            ->assertDontSee('ONL-3')->assertDontSee('ONL-4')->assertDontSee('ONL-5');
    }

    public function test_table_actions_enforce_ownership_and_batch_limit(): void
    {
        $this->order(1);
        $this->order(2, ['pic_id' => 2]);
        $this->actingAs($this->crew());

        Livewire::test(IncomingOnlineOrderTable::class)->call('claim', 1)->assertDispatched('crew-orders-changed');
        $this->assertSame(1, DB::table('orders')->where('id', 1)->value('pic_id'));
        Livewire::test(IncomingOnlineOrderTable::class)->call('claim', 2)->assertDispatched('crew-orders-error');
        Livewire::test(IncomingOnlineOrderTable::class)->set('selected', array_map('strval', range(1, 11)))
            ->call('allocate')->assertDispatched('crew-orders-error');
        Livewire::test(IncomingOnlineOrderTable::class)->set('selected', ['1'])
            ->call('allocate')->assertDispatched('crew-batch-created');
        Queue::assertPushed(ProcessCrewShipmentBatch::class, 1);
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
        $table->call('allocate')->assertForbidden();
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

    public function test_non_crew_cannot_access_orders_and_selection_is_limited(): void
    {
        $this->order(1);
        $this->actingAs($this->crew(3))->getJson('/crew/incoming-online-orders/count')->assertRedirect();
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => range(1, 11)])->assertUnprocessable();
    }

    public function test_pending_status_alone_does_not_authorize_an_unpaid_order(): void
    {
        $this->order(1);
        DB::table('payments')->where('order_id', 1)->delete();
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])
            ->assertUnprocessable();
    }

    public function test_assignment_rechecks_the_current_crew_role(): void
    {
        $this->order(1);
        $crew = $this->crew();
        $this->actingAs($crew);
        DB::table('users')->where('id', 1)->update(['type' => 'user']);
        $this->postJson('/crew/incoming-online-orders/orders/1/claim')->assertForbidden();
        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
    }

    public function test_ten_eligible_orders_can_be_allocated_together(): void
    {
        foreach (range(1, 10) as $id) {
            $this->order($id);
        }
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => range(1, 10)])
            ->assertAccepted();
        $this->assertSame(10, DB::table('crew_shipment_batch_items')->count());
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

    public function test_only_batch_owner_can_view_or_retry_labels(): void
    {
        $this->order(1);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertAccepted();
        $this->actingAs($this->crew(2))->getJson('/crew/incoming-online-orders/batches/1')->assertForbidden();
        $this->postJson('/crew/incoming-online-orders/batches/1/labels')->assertForbidden();
    }

    public function test_batch_routes_use_csrf_protected_web_middleware(): void
    {
        $route = app('router')->getRoutes()->getByName('crew.incoming-online.create-batch');
        $this->assertContains(\App\Http\Middleware\VerifyCsrfToken::class, app('router')->gatherRouteMiddleware($route));
    }

    public function test_batch_history_is_paginated_for_the_current_crew(): void
    {
        $this->order(1);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertAccepted();
        $this->getJson('/crew/incoming-online-orders/batches')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('last_page', 1);
        $this->actingAs($this->crew(2))->getJson('/crew/incoming-online-orders/batches')
            ->assertOk()->assertJsonCount(0, 'data');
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

    public function test_batch_creates_shipments_and_requests_only_successful_labels(): void
    {
        $this->order(1);
        $this->order(2);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1, 2]])->assertAccepted();
        Http::fake([
            '*/v1/orders' => Http::sequence()
                ->push(['id' => 'ship-1', 'status' => 'confirmed'], 200)
                ->push(['message' => 'invalid'], 422),
            '*/v1/bulk_shipping_labels' => Http::response([
                'success' => true,
                'bulk_label' => ['id' => 'label-1', 'status' => 'pending'],
            ], 202),
        ]);
        $service = app(BiteshipService::class);
        (new ProcessCrewShipmentBatch(1))->handle($service);
        (new ProcessCrewShipmentBatch(1, true))->handle($service);

        $this->assertSame('processing', DB::table('orders')->where('id', 1)->value('status'));
        $this->assertSame('pending', DB::table('orders')->where('id', 2)->value('status'));
        $this->assertSame('created', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));
        $this->assertSame('failed', DB::table('crew_shipment_batch_items')->where('order_id', 2)->value('status'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/bulk_shipping_labels')
            && $request['order_ids'] === ['ship-1']
            && $request['settings']['paper_size'] === '10x15cm');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/orders')
            && $request['delivery_type'] === 'now');
    }

    public function test_unapproved_new_shipment_job_does_not_call_biteship(): void
    {
        $this->order(1);
        Http::fake();
        (new CreateBiteshipShipmentJob(1))->handle(app(BiteshipService::class));
        Http::assertNothingSent();
    }

    public function test_unknown_shipment_outcome_cannot_be_submitted_again(): void
    {
        $this->order(1);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertAccepted();
        $service = $this->mock(BiteshipService::class);
        $service->shouldReceive('createOrder')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('timeout'));
        (new ProcessCrewShipmentBatch(1))->handle($service);

        $this->assertSame('unknown', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertUnprocessable();
    }

    public function test_successful_shipment_does_not_overwrite_concurrent_cancellation(): void
    {
        $this->order(1);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertAccepted();
        Http::fake(function () {
            DB::table('orders')->where('id', 1)->update(['status' => 'cancelled']);
            return Http::response(['id' => 'ship-1', 'status' => 'confirmed'], 200);
        });

        (new ProcessCrewShipmentBatch(1))->handle(app(BiteshipService::class));
        $this->assertSame('cancelled', DB::table('orders')->where('id', 1)->value('status'));
        $this->assertSame('created', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));
    }

    public function test_label_polling_reports_partial_success_and_blocks_untrusted_redirects(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'label_pending', 'label_id' => 'label-1']);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        Http::fake(['*/v1/bulk_shipping_labels/label-1' => Http::response([
            'success' => true,
            'bulk_label' => [
                'id' => 'label-1', 'status' => 'completed', 'file_url' => 'https://evil.example/label.pdf',
                'processed_count' => 1, 'order_count' => 2, 'error_message' => 'One order omitted.',
            ],
        ])]);

        $this->actingAs($this->crew())->getJson('/crew/incoming-online-orders/batches/1')
            ->assertOk()->assertJsonPath('label.error', 'One order omitted.')->assertJsonPath('label.print_url', null);
        $this->get('/crew/incoming-online-orders/batches/1/print')->assertNotFound();
    }

    public function test_completed_label_redirects_only_to_trusted_https_host(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $batch = CrewShipmentBatch::create([
            'user_id' => 1,
            'status' => 'finished',
            'label_result' => ['status' => 'completed', 'file_url' => 'https://files.biteship.com/label.pdf'],
        ]);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        $this->actingAs($this->crew())->get('/crew/incoming-online-orders/batches/1/print')
            ->assertRedirect('https://files.biteship.com/label.pdf');
    }

    public function test_existing_bulk_label_response_is_accepted(): void
    {
        $this->order(1, ['pic_id' => 1, 'status' => 'processing']);
        DB::table('order_shipments')->where('order_id', 1)->update(['biteship_order_id' => 'ship-1']);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'label_queued']);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        Http::fake(['*/v1/bulk_shipping_labels' => Http::response([
            'success' => true, 'bulk_label' => ['id' => 'existing', 'status' => 'processing'],
        ], 200)]);
        (new ProcessCrewShipmentBatch($batch->id, true))->handle(app(BiteshipService::class));
        $this->assertSame('label_pending', $batch->fresh()->status);
        $this->assertSame('existing', $batch->fresh()->label_id);
    }

    public function test_failed_label_request_can_be_retried_without_recreating_shipments(): void
    {
        $this->order(1, ['pic_id' => 1, 'status' => 'processing']);
        DB::table('order_shipments')->where('order_id', 1)->update(['biteship_order_id' => 'ship-1']);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'label_queued']);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        Http::fake(['*/v1/bulk_shipping_labels' => Http::response(['message' => 'unavailable'], 500)]);

        (new ProcessCrewShipmentBatch($batch->id, true))->handle(app(BiteshipService::class));
        $this->assertSame('label_failed', $batch->fresh()->status);
        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches/1/labels')->assertAccepted();
        $this->assertSame('label_queued', $batch->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_reconciled_shipments_can_be_added_to_a_new_label(): void
    {
        $this->order(1, ['pic_id' => 1, 'status' => 'processing']);
        $this->order(2, ['pic_id' => 1, 'status' => 'processing']);
        DB::table('order_shipments')->where('order_id', 1)->update(['biteship_order_id' => 'ship-1']);
        DB::table('order_shipments')->where('order_id', 2)->update(['biteship_order_id' => 'ship-2']);
        $batch = CrewShipmentBatch::create([
            'user_id' => 1, 'status' => 'finished', 'label_id' => 'old-label',
            'label_result' => ['status' => 'completed', 'order_ids' => ['ship-1']],
        ]);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        $batch->items()->create(['order_id' => 2, 'status' => 'created']);

        $this->actingAs($this->crew())->getJson('/crew/incoming-online-orders/batches/1')
            ->assertOk()->assertJsonPath('can_retry_labels', true);
        $this->postJson('/crew/incoming-online-orders/batches/1/labels')->assertAccepted();
        $this->assertSame('label_queued', $batch->fresh()->status);
    }

    public function test_stale_label_worker_cannot_overwrite_a_new_attempt(): void
    {
        $this->order(1, ['pic_id' => 1, 'status' => 'processing']);
        DB::table('order_shipments')->where('order_id', 1)->update(['biteship_order_id' => 'ship-1']);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'label_queued']);
        $batch->items()->create(['order_id' => 1, 'status' => 'created']);
        Http::fake(function () use ($batch) {
            DB::table('crew_shipment_batches')->where('id', $batch->id)->update(['label_attempt' => 'new-attempt']);
            return Http::response(['success' => true, 'bulk_label' => ['id' => 'stale', 'status' => 'pending']], 202);
        });

        (new ProcessCrewShipmentBatch($batch->id, true))->handle(app(BiteshipService::class));
        $this->assertSame('label_creating', $batch->fresh()->status);
        $this->assertNull($batch->fresh()->label_id);
    }

    public function test_stalled_batch_recovery_never_retries_an_unknown_shipment(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $this->order(2, ['pic_id' => 1]);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'processing']);
        $batch->items()->create(['order_id' => 1, 'status' => 'sending']);
        $batch->items()->create(['order_id' => 2, 'status' => 'queued']);
        DB::table('crew_shipment_batches')->where('id', $batch->id)->update(['updated_at' => now()->subMinutes(20)]);

        $this->actingAs($this->crew())->postJson('/crew/incoming-online-orders/batches/1/recover')->assertOk();
        $this->assertSame('unknown', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));
        $this->assertSame('failed', DB::table('crew_shipment_batch_items')->where('order_id', 2)->value('status'));
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [1]])->assertUnprocessable();
        $this->postJson('/crew/incoming-online-orders/batches', ['order_ids' => [2]])->assertAccepted();
    }

    public function test_admin_can_reconcile_only_a_verified_matching_external_order(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'finished']);
        $batch->items()->create(['order_id' => 1, 'status' => 'unknown']);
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
        $this->assertSame('unknown', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));

        $this->post('/admin/online-sales/order/1/reconcile-shipment', [
            'resolution' => 'created', 'confirmation' => '1', 'biteship_order_id' => 'ship-1',
        ])->assertRedirect();
        $this->assertSame('created', DB::table('crew_shipment_batch_items')->where('order_id', 1)->value('status'));
        $this->assertSame('ship-1', DB::table('order_shipments')->where('order_id', 1)->value('biteship_order_id'));
    }

    public function test_new_migrations_can_be_rolled_back(): void
    {
        (require database_path('migrations/2026_12_27_000002_create_crew_shipment_batches.php'))->down();
        (require database_path('migrations/2026_12_27_000001_add_crew_fulfillment_to_orders.php'))->down();

        $this->assertFalse(Schema::hasTable('crew_shipment_batches'));
        $this->assertFalse(Schema::hasColumn('orders', 'pic_id'));
        $this->assertFalse(Schema::hasColumn('orders', 'crew_fulfillment'));
    }

    public function test_deleting_a_crew_user_clears_the_pic_and_batch_owner(): void
    {
        $this->order(1, ['pic_id' => 1]);
        $batch = CrewShipmentBatch::create(['user_id' => 1, 'status' => 'finished']);
        $batch->items()->create(['order_id' => 1, 'status' => 'failed']);
        DB::table('users')->where('id', 1)->delete();

        $this->assertNull(DB::table('orders')->where('id', 1)->value('pic_id'));
        $this->assertNull(DB::table('crew_shipment_batches')->where('id', $batch->id)->value('user_id'));
        DB::table('orders')->where('id', 1)->delete();
        $this->assertSame(0, DB::table('crew_shipment_batch_items')->count());
    }
}
