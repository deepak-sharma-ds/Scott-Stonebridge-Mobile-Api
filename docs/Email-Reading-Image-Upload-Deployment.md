# Reading Image Upload — Deployment Guide

Feature: customers upload one image for an **"image" question slot** at checkout (Black Friday
readings). The file is validated, re-encoded server-side, stored on a **private disk**, and the
reading generation sends it to OpenAI. Admins view it via an authenticated route.

Commits: `b7061e7` (feature), `6642aa0` (removed Shopify file upload — private copy is the only copy).

---

## 1. What ships

| Area | Item |
|---|---|
| Migration | `2026_11_05_063603_create_reading_image_uploads_table` (new table `reading_image_uploads`; additive, no existing data touched) |
| Public API | `POST /api/v1/reading-uploads`, `POST /api/v1/reading-uploads/discard` (throttle `reading-image-upload`: 10/min, 60/hr per IP) |
| Public link | `GET /reading-uploads/{token}` (`reading_uploads.public`, throttle 120/min, no session/CSRF) |
| Admin viewer | `GET {admin-prefix}/reading-uploads/{token}` (`reading_uploads.show`, behind admin auth) |
| Command | `reading-images:purge` — run daily via a separate server cron (see §5) |
| Config | `config/email_reading.php` → `image_upload` block (env vars below) |
| Code | `ReadingImageUploadService`, `EmailReadingGenerationService`, `ComplianceGateService`, `ProcessEmailReadingOrderJob`, `EmailReadingProductRequest`, admin blade views |

---

## 2. Server requirements

- **PHP GD extension** enabled (`php -m | grep -i gd`) — used for re-encode, EXIF orientation, downscale. Needs JPEG/PNG (and WebP if you allow it) support.
- **Upload limits** must be ≥ `READINGS_IMAGE_MAX_KB` (default 8 MB):
  - `php.ini`: `upload_max_filesize = 10M`, `post_max_size = 12M`
  - Nginx: `client_max_body_size 12M;` (Apache: `LimitRequestBody`)
  - Any CDN/WAF/load balancer in front of the API must allow the same body size.
- **Persistent storage**: files live in `storage/app/private` (disk `private`). On multi-server / containerised / Laravel Cloud deployments this path **must be shared or persistent across releases** (symlinked `storage/`, mounted volume, or switch `READINGS_IMAGE_DISK` to an S3 disk). Otherwise images vanish on the next deploy.
- Writable by the web/queue user: `storage/app/private`.

---

## 3. Environment variables (all optional — defaults shown)

```dotenv
READINGS_IMAGE_DISK=private            # filesystem disk holding the private copy
READINGS_IMAGE_MAX_KB=8192             # max upload size
READINGS_IMAGE_MIN_PX=200              # reject smaller images
READINGS_IMAGE_MAX_PX=2048             # longest side after downscale
READINGS_IMAGE_OPENAI_DETAIL=auto      # low | high | auto — OpenAI vision detail
READINGS_IMAGE_UNCLAIMED_TTL_HOURS=720 # purge never-used uploads after 30 days
READINGS_IMAGE_RETENTION_DAYS=180      # purge claimed images after N days (empty = keep forever)
```

Decide the retention value with the business **before** go-live — customer photos are personal data.

---

## 4. Deploy steps

```bash
git pull origin <branch>
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:clear && php artisan config:cache
php artisan route:clear && php artisan route:cache
php artisan view:clear
php artisan queue:restart          # so workers pick up the new generation code
```

No frontend build is required for the API side. Run `npm run build` only if your release process
rebuilds admin assets.

**Migration rollback** (if needed): `php artisan migrate:rollback --step=1` drops `reading_image_uploads`
(stored files in `storage/app/private` are not removed — delete manually).

---

## 5. Scheduler & queues

### Purge command (run separately on the server)

`reading-images:purge` deletes expired images (unclaimed past `READINGS_IMAGE_UNCLAIMED_TTL_HOURS`, claimed past
`READINGS_IMAGE_RETENTION_DAYS`) and their DB rows. Run it as its own cron job, daily, as the web/queue user:

```cron
0 2 * * * cd /path/to/app && /usr/bin/php artisan reading-images:purge >> /var/log/reading-images-purge.log 2>&1
```

Run once by hand to verify: `php artisan reading-images:purge` → `Purged N reading image upload(s).`

> The command is also registered in `routes/console.php` (daily, `reading-images-purge`). If the server's
> `schedule:run` cron is active it will run there too — harmless (`withoutOverlapping`), but if you want the
> separate cron to be the only trigger, remove that `Schedule::command('reading-images:purge')` block.

- Queue workers for `readings` / `readings-mail` are unchanged, but **restart them** (step above) — image
  handling runs inside `ProcessEmailReadingOrderJob`.

---

## 6. Checkout extension / Shopify side

- The checkout UI extension must call the **production** `POST /api/v1/reading-uploads` URL and the API must allow its origin (CORS) — verify the extension's origin is allowed for `api/v1/*` in `config/cors.php`.
- Image question slots (`type = image`) are configured per product in the admin
  (Email Reading Products → questions). Enable the slot on the Black Friday product(s) **after** the deploy is verified.
- Shopify file upload was removed; `shopify_file_id` / `shopify_file_url` columns exist but stay empty.

---

## 7. Smoke test (≈5 minutes)

1. `php artisan migrate:status` — the new migration shows `Ran`.
2. `curl -F "image=@test.jpg" https://<host>/api/v1/reading-uploads` → `200` with a token and public URL
   (confirm the multipart field name against `ReadingImageUploadRequest`).
3. Open the returned `/reading-uploads/{token}` link in a browser → image renders; a wrong token → `404`.
4. Admin: open a delivery detail page → the uploaded image is shown via the admin viewer.
5. Place a test order with an image answer → delivery generates; check the log for OpenAI vision call success.
6. Send 11 uploads in a minute from one IP → the 11th returns `429`.
7. `php artisan reading-images:purge` → prints `Purged 0 reading image upload(s).` (no errors).

Run the feature tests before releasing:

```bash
php artisan test --compact tests/Feature/Api/V1/ReadingImageUploadEndpointTest.php
php artisan test --compact tests/Feature/EmailReading/ReadingImageGenerationTest.php
```

---

## 8. Rollback / kill switch

- Remove or disable the image question slot on the product in admin → checkout stops showing the uploader. Existing orders keep working.
- Full rollback: redeploy the previous release, `queue:restart`. The extra table is harmless to leave in place.

---

## 9. Troubleshooting

| Symptom | Check |
|---|---|
| `413` / upload fails for large photos | Nginx `client_max_body_size`, `post_max_size`, CDN limit |
| `500` on upload | GD extension missing; `storage/app/private` not writable |
| Images disappear after deploy | `storage/` not persistent/shared (see §2) |
| Images never purged | Purge cron not running (check the log file) and `READINGS_IMAGE_RETENTION_DAYS` |
| `429 Too Many Requests` for real customers | Many users behind one IP (shared NAT) — tune limiter `reading-image-upload` in `AppServiceProvider` |
| Reading generated without image context | Queue worker not restarted / old code; check `readings` worker logs |
