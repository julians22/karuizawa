<?php

namespace Tests\Feature\Api\OnlineSales;

use App\Services\Shipping\BiteshipService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Tests\CreatesApplication;

class BiteshipServiceTest extends TestCase
{
    use CreatesApplication;

    public function testTrackOrderUsesTrackingIdEndpoint(): void
    {
        config([
            'biteship.base_url' => 'https://api.biteship.test',
            'biteship.api_key' => 'test-key',
        ]);
        Http::fake([
            '*' => Http::response(['status' => 'delivered']),
        ]);

        $result = app(BiteshipService::class)->trackOrder('tracking-123');

        $this->assertSame(['status' => 'delivered'], $result);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.biteship.test/v1/trackings/tracking-123');
    }
}
