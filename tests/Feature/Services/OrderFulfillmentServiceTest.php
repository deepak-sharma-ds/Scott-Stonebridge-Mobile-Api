<?php

namespace Tests\Feature\Services;

use App\Contracts\Shopify\AdminApiClientInterface;
use App\Services\Shopify\OrderFulfillmentService;
use Tests\TestCase;

class OrderFulfillmentServiceTest extends TestCase
{
    private function fulfillmentOrders(int $remaining): array
    {
        return ['data' => ['order' => ['fulfillmentOrders' => ['edges' => [[
            'node' => [
                'id' => 'gid://shopify/FulfillmentOrder/1',
                'status' => 'OPEN',
                'lineItems' => ['edges' => [[
                    'node' => [
                        'id' => 'gid://shopify/FulfillmentOrderLineItem/10',
                        'remainingQuantity' => $remaining,
                        'lineItem' => ['id' => 'gid://shopify/LineItem/501'],
                    ],
                ]]],
            ],
        ]]]]]];
    }

    /**
     * @return int the quantity sent to Shopify's create-fulfillment call
     */
    private function fulfilledQuantity(int $remaining, ?int $quantity): int
    {
        $sent = null;

        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldReceive('query')
            ->with('admin/fulfillment/get_fulfillment_orders', \Mockery::any())
            ->andReturn($this->fulfillmentOrders($remaining));
        $client->shouldReceive('query')
            ->with('admin/fulfillment/create_fulfillment', \Mockery::on(function (array $variables) use (&$sent) {
                $sent = $variables['fulfillment']['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderLineItems'][0]['quantity'];

                return true;
            }))
            ->andReturn(['data' => ['fulfillmentCreate' => ['userErrors' => [], 'fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'status' => 'SUCCESS']]]]);

        $result = app(OrderFulfillmentService::class)->fulfillLineItems(9001, [501], false, $quantity);

        $this->assertTrue($result['fulfilled']);

        return $sent;
    }

    public function test_a_quantity_of_one_fulfils_a_single_unit_of_a_larger_line(): void
    {
        $this->assertSame(1, $this->fulfilledQuantity(remaining: 3, quantity: 1));
    }

    public function test_without_a_quantity_everything_still_open_is_fulfilled(): void
    {
        $this->assertSame(3, $this->fulfilledQuantity(remaining: 3, quantity: null));
    }

    public function test_the_quantity_never_exceeds_what_remains(): void
    {
        $this->assertSame(2, $this->fulfilledQuantity(remaining: 2, quantity: 5));
    }

    public function test_nothing_is_fulfilled_when_nothing_remains(): void
    {
        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldReceive('query')
            ->once()
            ->with('admin/fulfillment/get_fulfillment_orders', \Mockery::any())
            ->andReturn($this->fulfillmentOrders(0));

        $result = app(OrderFulfillmentService::class)->fulfillLineItems(9001, [501], false, 1);

        $this->assertFalse($result['fulfilled']);
    }
}
