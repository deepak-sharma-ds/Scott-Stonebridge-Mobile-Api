<?php

namespace App\Services\Funnels;

use App\Models\Funnels\Funnel;
use App\Services\Bundles\ShopifyAdminClient;
use App\Services\Bundles\ShopifyApiException;
use Closure;

/**
 * Writes the Variant Rules of the shared bundle discount to Shopify (ADR 0032): the rule list of every variant a
 * funnel uses now or used at its last sync, rebuilt from the database, never patched. So a repeated or retried
 * write gives the same result, and variants a paused or deleted funnel left behind are cleaned up.
 *
 * Callers hold the per-shop lock (FunnelSyncService::syncRules) and publish the storefront config afterwards.
 */
class VariantRuleSync
{
    /** Shopify's limit of metafields per metafieldsSet call (the call is atomic). */
    protected const BATCH = 25;

    public function __construct(protected ShopifyAdminClient $client, protected VariantRuleBuilder $builder) {}

    /**
     * @param  bool  $deleting  the funnel is being deleted: its stored version is left out of every list
     * @param  Closure(float): string  $money  formats a fixed amount in the shop currency
     * @param  Closure(string): void  $step  records a line of the sync log
     */
    public function write(Funnel $funnel, bool $deleting, Closure $money, Closure $step): void
    {
        $funnel->loadMissing('items');
        $previous = (array) $funnel->synced_variant_ids;
        $current = $deleting ? [] : $funnel->items->pluck('variant_id')->all();
        $variantIds = array_values(array_unique([...$current, ...$previous]));

        if (! $deleting && $funnel->isActive()) {
            $this->assertWithinBudget($funnel, $money);
        }

        $lists = $this->builder->forVariants($variantIds, $deleting ? $funnel->id : null, $money);

        $set = [];
        $remove = [];
        foreach ($variantIds as $variantId) {
            $entries = $lists[$variantId] ?? [];
            $key = ['ownerId' => $variantId, 'namespace' => VariantRuleBuilder::METAFIELD_NAMESPACE, 'key' => VariantRuleBuilder::METAFIELD_KEY];
            if ($entries) {
                $set[] = $key + ['type' => 'json', 'value' => $this->builder->encode($entries)];
            } elseif (in_array($variantId, $previous, true)) {
                // Only a variant this funnel wrote before can have a rule list to remove.
                $remove[] = $key;
            }
        }

        // Record every variant about to be written before the first write, so a failure half-way is cleaned up by the
        // retry even if the funnel has changed by then.
        $funnel->forceFill(['synced_variant_ids' => array_values(array_unique([...$previous, ...array_column($set, 'ownerId')]))])->saveQuietly();

        foreach (array_chunk($set, self::BATCH) as $batch) {
            $this->client->mutate('metafieldsSet', <<<'GQL'
                mutation($metafields: [MetafieldsSetInput!]!) {
                    metafieldsSet(metafields: $metafields) { metafields { id } userErrors { field message } }
                }
            GQL, ['metafields' => $batch]);
        }
        foreach (array_chunk($remove, self::BATCH) as $batch) {
            $this->client->mutate('metafieldsDelete', <<<'GQL'
                mutation($metafields: [MetafieldIdentifierInput!]!) {
                    metafieldsDelete(metafields: $metafields) { deletedMetafields { key } userErrors { field message } }
                }
            GQL, ['metafields' => $batch]);
        }

        // Only the variants that now hold this funnel's own rule: none for a paused or deleted funnel, and not a variant
        // it left, even though another funnel's rule was rewritten there.
        $holding = array_values(array_filter(
            array_column($set, 'ownerId'),
            fn (string $variantId) => in_array($funnel->id, array_column($lists[$variantId], 'f'), true),
        ));
        $funnel->forceFill(['synced_variant_ids' => $holding])->saveQuietly();

        $step(count($set) || count($remove)
            ? sprintf('Variant rules: wrote %d variant(s), removed %d', count($set), count($remove))
            : 'No variant rules to write');
    }

    /**
     * The save-time check used a stand-in currency; the exact size is checked again before anything is written.
     */
    protected function assertWithinBudget(Funnel $funnel, Closure $money): void
    {
        $budget = $this->builder->budget(
            $funnel->id,
            $funnel->items->map(fn ($i) => $i->attributesToArray())->all(),
            (array) $funnel->settings,
            (array) $funnel->translations,
            $money,
        );

        if ($budget['violations']) {
            $worst = collect($budget['violations'])->sortByDesc('bytes')->first();

            throw new ShopifyApiException(sprintf(
                '%s would be in %d active funnels and its rules would use about %s bytes, over the %s byte limit. Pause another funnel that uses it or remove it from this one.',
                $worst['title'],
                $worst['funnels'],
                number_format($worst['bytes']),
                number_format($worst['max']),
            ));
        }
    }
}
