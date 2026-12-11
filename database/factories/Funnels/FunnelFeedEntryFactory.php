<?php

namespace Database\Factories\Funnels;

use App\Models\Funnels\FunnelFeedEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FunnelFeedEntry>
 */
class FunnelFeedEntryFactory extends Factory
{
    protected $model = FunnelFeedEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_domain' => 'client-store.myshopify.com',
            'payload' => ['id' => 1, 'name' => 'Funnel', 'items' => []],
            'trigger_all' => true,
            'product_page' => true,
            'cart_page' => false,
        ];
    }
}
