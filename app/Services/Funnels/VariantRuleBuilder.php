<?php

namespace App\Services\Funnels;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the Variant Rules of the shared bundle discount (ADR 0032): for each offer variant, one entry per active
 * funnel that uses it. Pure database logic, nothing is sent to Shopify.
 *
 * The entry keys are the draft contract of `.scratch/shared-bundle-discount/issues/02`; this class is the only
 * place that knows them. A key whose value is null is left out to save bytes.
 *
 * A funnel is first turned into a context (its funnel-level data, built once), from which every variant's entry
 * is cut, so a funnel with many variants is not rebuilt per variant.
 */
class VariantRuleBuilder
{
    /** The metafield on each offer variant that holds its rule list. */
    public const METAFIELD_NAMESPACE = 'zymox_funnels';

    public const METAFIELD_KEY = 'rules';

    /** Shopify does not return a metafield value larger than this to a Function. */
    public const SHOPIFY_READ_LIMIT = 10000;

    protected const DEFAULT_MAX_BYTES = 4000;

    /** A long stand-in for the id of a funnel that is not saved yet, so its size is never underestimated. */
    protected const UNSAVED_FUNNEL_ID = 99999999;

    public function __construct(protected FunnelService $funnels) {}

    /**
     * The most bytes one variant's rule list may use: the configured budget, never above what Shopify passes on.
     */
    public static function maxBytes(): int
    {
        $configured = (int) config('bundles.funnel.variant_rules_max_bytes');

        return $configured > 0 ? min($configured, self::SHOPIFY_READ_LIMIT) : self::DEFAULT_MAX_BYTES;
    }

    /**
     * The number after `gid://shopify/ProductVariant/`.
     */
    public static function numericId(string $gid): int
    {
        return (int) (preg_match('/(\d+)$/', $gid, $m) ? $m[1] : 0);
    }

    /**
     * Combine Class: bit 0 = combine with order discounts, bit 1 = combine with shipping discounts.
     *
     * @param  array<string, mixed>  $settings  merged funnel settings
     */
    public static function combineClass(array $settings): int
    {
        return ((bool) $settings['combine_with_order_discounts'] ? 1 : 0) | ((bool) $settings['combine_with_shipping_discounts'] ? 2 : 0);
    }

    /**
     * The funnel-level data every variant's entry is cut from, or null when no line has a discount (such a funnel
     * gives no discount at all, so it has no rules).
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $translations
     * @param  iterable<int, FunnelItem|array<string, mixed>>  $items
     * @param  Closure(float): string|null  $money  formats a fixed amount for the label; the exact shop currency is only known when syncing
     * @return array<string, mixed>|null
     */
    public function context(?int $funnelId, array $settings, array $translations, iterable $items, ?Closure $money = null): ?array
    {
        $rows = collect($items)->map(fn ($i) => $i instanceof Model ? $i->attributesToArray() : $i)->values()->all();
        if (! collect($rows)->contains(fn ($r) => $r['discount_type'] !== FunnelItem::NONE)) {
            return null;
        }

        $settings = FunnelDefaults::merge('settings', $settings);

        return [
            'id' => $funnelId ?? self::UNSAVED_FUNNEL_ID,
            'class' => self::combineClass($settings),
            // A Function has no UTC clock: a funnel outside its window simply has no rules on its variants.
            'live' => $this->insideWindow($settings['starts_at'], $settings['ends_at']),
            'mode' => $settings['variant_selection'],
            'single' => (bool) $settings['allow_single'],
            'template' => $translations['discount_title'] ?? FunnelDefaults::translations()['discount_title'],
            'money' => $money ?? fn (float $amount) => 'GBP '.number_format($amount, 2, '.', ''),
            'products' => array_map(
                fn ($p) => array_map(fn ($i) => self::numericId($i['variant_id']), $p['items']),
                $this->funnels->offerProducts($rows, $settings['variant_selection']),
            ),
            'items' => collect($rows)->keyBy('variant_id')->all(),
        ];
    }

    /**
     * The entry of one variant in one funnel, or null when the funnel does not contain it.
     *
     * @param  array<string, mixed>  $context  from context()
     * @return array<string, mixed>|null
     */
    public function entry(array $context, string $variantId): ?array
    {
        $item = $context['items'][$variantId] ?? null;
        if ($item === null) {
            return null;
        }

        $type = $item['discount_type'];
        $value = (float) $item['discount_value'];
        $max = $item['max_quantity'] ?? null;

        $entry = array_filter([
            'f' => $context['id'],
            'c' => $context['class'],
            'm' => $context['mode'],
            'a' => $context['single'],
            'o' => $context['products'],
            'q' => (int) $item['quantity'],
            'x' => $max === null ? null : (int) $max,
            't' => match ($type) {
                FunnelItem::PERCENTAGE => 'p',
                FunnelItem::FIXED => 'f',
                default => 'n',
            },
        ], fn ($v) => $v !== null);

        if ($type !== FunnelItem::NONE) {
            $entry['v'] = floor($value) === $value ? (int) $value : $value;
            $entry['l'] = FunnelService::discountLabel($context['template'], $type, $value, $context['money']);
        }

        return $entry;
    }

    /**
     * The rule list of a variant from every active funnel that contains it, ordered by funnel id. `$candidate` is a
     * funnel being saved (a context); `$exceptFunnelId` leaves its stored version out.
     *
     * @param  array<string, mixed>|null  $candidate
     * @return array<int, array<string, mixed>>
     */
    public function forVariant(string $variantId, ?int $exceptFunnelId = null, ?array $candidate = null): array
    {
        $contexts = $this->activeContexts([$variantId], $exceptFunnelId, null);
        if ($candidate !== null) {
            $contexts->push($candidate);
        }

        return $this->entries($variantId, $contexts);
    }

    /**
     * The rule list of each of the given variants (empty when no active funnel uses it), keyed by variant id. The
     * active funnels are loaded in one query. `$exceptFunnelId` leaves a funnel out (one being deleted); `$money`
     * formats a fixed amount for the labels (the shop currency).
     *
     * @param  array<int, string>  $variantIds
     * @param  Closure(float): string|null  $money
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function forVariants(array $variantIds, ?int $exceptFunnelId = null, ?Closure $money = null): array
    {
        $contexts = $this->activeContexts($variantIds, $exceptFunnelId, $money);

        return collect($variantIds)->mapWithKeys(fn ($id) => [$id => $this->entries($id, $contexts)])->all();
    }

    /**
     * The rule list of every variant used by the given funnels (their items already loaded), keyed by variant id.
     *
     * @param  iterable<int, Funnel>  $funnels
     * @param  Closure(float): string|null  $money
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function forFunnels(iterable $funnels, ?Closure $money = null, bool $includeScheduled = false): array
    {
        $contexts = collect($funnels)
            ->map(fn (Funnel $f) => $this->funnelContext($f, $money))
            ->filter()
            ->values();

        $variantIds = $contexts->flatMap(fn ($c) => array_keys($c['items']))->unique()->values();

        return $variantIds->mapWithKeys(fn ($id) => [$id => $this->entries($id, $contexts, $includeScheduled)])->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    public function encode(array $entries): string
    {
        return json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * What saving or activating a funnel would do to the rule list of each of its variants: the size of the list
     * with the funnel added, the largest of them, and the variants over the budget. Other funnels come from the
     * database in one query.
     *
     * @param  array<int, array<string, mixed>>  $items  prepared items
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $translations
     * @param  Closure(float): string|null  $money  the shop currency formatter; a stand-in estimates when null
     * @return array{largest: int|null, max: int, violations: array<int, array{variant_id: string, title: string, bytes: int, funnels: int, max: int}>}
     */
    public function budget(?int $funnelId, array $items, array $settings, array $translations, ?Closure $money = null): array
    {
        $max = self::maxBytes();
        $candidate = $this->context($funnelId, $settings, $translations, $items, $money);
        if ($candidate === null) {
            return ['largest' => null, 'max' => $max, 'violations' => []];
        }

        $contexts = $this->activeContexts(array_column($items, 'variant_id'), $funnelId, $money)->push($candidate);

        $largest = 0;
        $violations = [];
        foreach ($items as $item) {
            $entries = $this->entries($item['variant_id'], $contexts, true);
            $bytes = strlen($this->encode($entries));
            $largest = max($largest, $bytes);

            if ($bytes > $max) {
                $violations[] = [
                    'variant_id' => $item['variant_id'],
                    'title' => $item['product_title'].($item['variant_title'] && $item['variant_title'] !== 'Default Title' ? " ({$item['variant_title']})" : ''),
                    'bytes' => $bytes,
                    'funnels' => count($entries),
                    'max' => $max,
                ];
            }
        }

        return ['largest' => $largest, 'max' => $max, 'violations' => $violations];
    }

    /**
     * The context of a stored funnel.
     *
     * @return array<string, mixed>|null
     */
    protected function funnelContext(Funnel $funnel, ?Closure $money = null): ?array
    {
        return $this->context($funnel->id, (array) $funnel->settings, (array) $funnel->translations, $funnel->items, $money);
    }

    /**
     * Contexts of the active funnels that contain any of the variants, in one query.
     *
     * @param  array<int, string>  $variantIds
     * @param  Closure(float): string|null  $money
     * @return Collection<int, array<string, mixed>>
     */
    protected function activeContexts(array $variantIds, ?int $exceptFunnelId, ?Closure $money): Collection
    {
        return Funnel::query()
            ->where('status', Funnel::ACTIVE)
            ->when($exceptFunnelId, fn ($q) => $q->whereKeyNot($exceptFunnelId))
            ->whereHas('items', fn ($q) => $q->whereIn('variant_id', $variantIds))
            ->with('items')
            ->orderBy('id')
            ->get()
            ->map(fn (Funnel $f) => $this->funnelContext($f, $money))
            ->filter()
            ->values();
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $contexts
     * @return array<int, array<string, mixed>>
     */
    protected function entries(string $variantId, iterable $contexts, bool $includeScheduled = false): array
    {
        $entries = [];
        foreach ($contexts as $context) {
            if (! $includeScheduled && ! $context['live']) {
                continue;
            }
            if ($entry = $this->entry($context, $variantId)) {
                $entries[] = $entry;
            }
        }
        usort($entries, fn ($a, $b) => $a['f'] <=> $b['f']);

        return $entries;
    }

    /**
     * Whether now is inside the funnel's schedule (no dates: always).
     */
    protected function insideWindow(?string $start, ?string $end): bool
    {
        $now = now();

        return (! $start || $now->gte(Carbon::parse($start))) && (! $end || $now->lte(Carbon::parse($end)));
    }
}
