# Funnel Scott Design: New Default and Migration of Existing Funnels

Ticket 08 (`.scratch/funnel-variant-dropdown/issues/08-scott-design-default-migration.md`).

## What changes

- `FunnelDefaults::design()` now returns the Scott theme (dark navy cards, blue/pink accents, transparent badge and reject button, and the gradient/outlined custom CSS). New funnels, `GET /funnels/defaults` and the admin's "Reset to default" use it. The admin app also overlays the same values (`web/src/funnels/designDefaults.js`); keep the two in sync.
- Funnels already saved keep their stored design until you run the command below.
- **Matched to the live storefront (second pass).** The first Scott design was eyeballed. It was then compared with the live storefront on a phone screenshot, and the values changed to: `card_bg` and `popup_bg` `#0c1b3f`, `compare_price` `#fe38db`, `title_color` `#c7ccd8`, and the CSS now uses a three-stop gradient (`#4a7ff4`, `#aa57e7`, `#e2197d`), a pill-shaped divider and badge (`border-radius: 999px`, badge border at 20% white) and an 8px accept button. Keep `web/src/funnels/designDefaults.js` in the admin identical to `FunnelDefaults::design()`.
- The command knows two earlier designs: the old default and the first Scott design (`ApplyScottDesign::SCOTT_V1_DESIGN`). A funnel still exactly on either one (whitespace in the CSS ignored) is moved to the current default, so running it again after this change updates funnels that were already migrated once.

## The command

```bash
php artisan funnels:apply-scott-design                              # dry run: report only
php artisan funnels:apply-scott-design --apply                      # write, then republish the storefront config
php artisan funnels:apply-scott-design --apply --shop=x.myshopify.com
```

- A funnel is **migrated** only if every colour, the corner radius and the custom CSS still equal the old defaults (hex compared case-insensitively; a key that was never saved counts as the old default; empty or whitespace CSS counts as empty). `font` and `image_fit` are kept.
- Any other funnel is **skipped** (customised) and keeps its values. Its full design is written to the database ("froze design"), so it cannot change when defaults change in the future.
- Drafts, paused and active funnels are all processed; deleted funnels are ignored. Only the `design` column changes, and `updated_at` is kept.
- The design is only in the storefront config, so after `--apply` the command republishes it once (no Shopify discount is recreated). If Shopify can't be reached the designs stay saved; run `php artisan funnels:resync`.
- Safe to run again: migrated funnels no longer match the old defaults.

## Run order

1. Back up the `funnels` table.
2. Deploy the release. Funnels are not affected yet, but note that funnels with a partly saved design read the new defaults for the missing keys until the command freezes them, so run the command right after deploying.
3. `php artisan funnels:apply-scott-design` (dry run) and read the table: "would migrate" funnels are on the old look; "skipped" ones are customised.
4. Try one shop first: `--apply --shop=<one shop>`, then check its product page and popup.
5. `php artisan funnels:apply-scott-design --apply` for the rest.
6. Check a migrated funnel on the storefront. The dark colours and gradient CSS assume the Scott dark theme; keep other stores on the old look by running per shop with `--shop` instead of everywhere.

## Notes

- The old defaults are fixed in the command (`ApplyScottDesign::OLD_DESIGN`); the new ones come from `FunnelDefaults::design()`, so the command always applies whatever the current default is.
- MySQL JSON columns may reorder the keys of the stored design; this has no effect.
- Rollback: restore the `funnels` backup (or the affected `design` values) and run `php artisan funnels:resync`. The old values are listed in the command.
