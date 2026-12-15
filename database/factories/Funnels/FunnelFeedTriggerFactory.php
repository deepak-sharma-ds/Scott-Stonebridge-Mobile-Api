<?php

namespace Database\Factories\Funnels;

use App\Models\Funnels\FunnelFeedTrigger;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FunnelFeedTrigger>
 */
class FunnelFeedTriggerFactory extends Factory
{
    protected $model = FunnelFeedTrigger::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => FunnelFeedTrigger::PRODUCT,
            'value' => (string) fake()->numberBetween(1000, 999999),
        ];
    }
}
