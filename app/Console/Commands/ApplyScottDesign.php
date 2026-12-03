<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves funnels that still use the old default design to the Scott design (ticket 08), and leaves customised
 * funnels alone.
 *
 *   php artisan funnels:apply-scott-design                       # dry run, report only
 *   php artisan funnels:apply-scott-design --apply               # write, then republish the storefront config
 *   php artisan funnels:apply-scott-design --apply --shop=x.myshopify.com
 *
 * A funnel is "on the old default" when every colour, the corner radius and the custom CSS equal the old
 * defaults (a key that was never saved counts as the old default, as it did when read). `font` and `image_fit`
 * are kept. Every other funnel gets its full design stored, so changing the defaults cannot shift it later.
 * The design is only in the storefront config, so no Shopify discount is recreated. Safe to run again.
 */
class ApplyScottDesign extends Command
{
    /** The default design before the Scott theme. */
    public const OLD_DESIGN = [
        'font' => 'inherit',
        'image_fit' => 'contain',
        'radius' => 8,
        'primary' => '#6691CD',
        'accept_bg' => '#6C4A9D',
        'accept_text' => '#ffffff',
        'reject_bg' => '#ffffff',
        'reject_text' => '#555555',
        'sale_price' => '#6C4A9D',
        'compare_price' => '#4b4b4b',
        'title_color' => '#4b4b4b',
        'text_color' => '#4b4b4b',
        'badge_bg' => '#6691CD',
        'badge_text' => '#ffffff',
        'card_bg' => '#ffffff',
        'popup_bg' => '#ffffff',
        'border_color' => '#e3e3e3',
        'custom_css' => '',
    ];

    /** Kept as the funnel has them: they are not part of the colour theme. */
    protected const KEPT = ['font', 'image_fit'];

    protected $signature = 'funnels:apply-scott-design
        {--apply : Save the changes and republish (default is a dry run)}
        {--shop= : Only this shop domain}';

    protected $description = 'Move funnels still on the old default design to the Scott design';

    public function handle(FunnelSyncService $sync): int
    {
        $apply = (bool) $this->option('apply');
        $report = [];
        $migrated = 0;
        $skipped = 0;
        $activeMigrated = false;

        Funnel::query()
            ->when($this->option('shop'), fn ($query, $shop) => $query->where('shop_domain', $shop))
            ->orderBy('id')
            ->chunkById(100, function ($funnels) use ($apply, &$report, &$migrated, &$skipped, &$activeMigrated) {
                foreach ($funnels as $funnel) {
                    $stored = (array) $funnel->design;
                    $current = $this->effectiveDesign($stored);
                    $onOldDefault = $this->isOldDefault($current);

                    $design = $onOldDefault
                        ? array_replace(FunnelDefaults::design(), array_intersect_key($current, array_flip(self::KEPT)))
                        : $current;
                    $freeze = ! $onOldDefault && $design != $stored;
                    $onOldDefault ? $migrated++ : $skipped++;
                    $activeMigrated = $activeMigrated || ($onOldDefault && $funnel->isActive());

                    if ($apply && $design != $stored) {
                        // Only the design changes: keep the funnel's updated time (the list is sorted by it).
                        $funnel->timestamps = false;
                        $funnel->forceFill(['design' => $design])->saveQuietly();
                    }

                    $report[] = [$funnel->id, $funnel->shop_domain, $funnel->name, $funnel->status, $this->action($onOldDefault, $freeze, $apply)];
                }
            });

        if ($report === []) {
            $this->info('No funnels.');

            return self::SUCCESS;
        }

        $this->table(['Funnel', 'Shop', 'Name', 'Status', 'Action'], $report);
        $this->info("{$migrated} funnel(s) ".($apply ? 'migrated' : 'would be migrated').", {$skipped} skipped.");

        if (! $apply) {
            $this->info('Dry run: nothing was saved or published. Run with --apply to write.');

            return self::SUCCESS;
        }

        if ($activeMigrated) {
            try {
                $sync->publishConfig();
                $this->info('Storefront config republished.');
            } catch (Throwable $e) {
                $this->error("The designs are saved, but the storefront config could not be published: {$e->getMessage()}");
                $this->warn('Run `php artisan funnels:resync` once Shopify is reachable.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * The stored design as it reads today: old defaults for every key that was never saved.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    protected function effectiveDesign(array $stored): array
    {
        $design = [];
        foreach (self::OLD_DESIGN as $key => $old) {
            $design[$key] = $stored[$key] ?? $old;
        }

        return $design;
    }

    /**
     * @param  array<string, mixed>  $design
     */
    protected function isOldDefault(array $design): bool
    {
        foreach (self::OLD_DESIGN as $key => $old) {
            if (in_array($key, self::KEPT, true)) {
                continue;
            }

            $same = match ($key) {
                'radius' => (int) $design[$key] === $old,
                'custom_css' => trim((string) $design[$key]) === '',
                default => strtolower((string) $design[$key]) === strtolower($old),
            };

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    protected function action(bool $migrate, bool $freeze, bool $apply): string
    {
        if ($migrate) {
            return $apply ? 'migrated' : 'would migrate';
        }

        $action = 'skipped (customised)';

        return $freeze ? $action.', '.($apply ? 'froze' : 'would freeze').' design' : $action;
    }
}
