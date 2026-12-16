# Klaviyo → Push Notification: Full Setup & Safe Testing Guide

You already have FCM/Firebase working (direct pushes send fine). This doc is
everything else: wiring Klaviyo to this Laravel app, what the "sweep" is, and
— most importantly — how to test the whole pipeline without any risk of a
real customer receiving a test push or a real campaign being affected.

Code referenced below: [config/push.php](../config/push.php), [KlaviyoApiClient.php](../app/Clients/Klaviyo/KlaviyoApiClient.php), [KlaviyoFlowWebhookController.php](../app/Http/Controllers/Webhook/KlaviyoFlowWebhookController.php), [SendPushToRecipientJob.php](../app/Jobs/Push/SendPushToRecipientJob.php), [SweepCampaignRecipientsJob.php](../app/Jobs/Push/SweepCampaignRecipientsJob.php), [SweepKlaviyoCampaignsCommand.php](../app/Console/Commands/SweepKlaviyoCampaignsCommand.php).

---

## Part 1 — How this actually works

Klaviyo sends marketing emails two different ways, and each needs a
different detection mechanism because Klaviyo's API doesn't expose "an email
was sent" as one universal event:

### Path A — Flows (Welcome emails, abandoned cart, post-purchase, etc.)

Klaviyo lets you attach a **Webhook action** directly inside a flow, right
after the Email action. Every time that flow sends the email to a profile,
Klaviyo also fires an HTTP POST to a URL you configure, with a JSON body you
write. This is **real-time** — the webhook fires within seconds of the email
being sent.

```
Flow: Welcome Series
  [Email action: "Welcome!"]
  [Webhook action]  ──POST──▶  https://your-app/webhook/klaviyo-flow-email
                                    │
                                    ▼
                          our Laravel app queues a push
```

### Path B — Campaigns (one-off broadcast emails/newsletters)

Klaviyo has **no webhook or flow trigger for campaign sends** on a standard
plan (only the paid "Advanced KDP" add-on offers that). So instead, our app
**polls** Klaviyo every 10 minutes asking two questions:

1. "Campaigns API: any campaign that became `Sent` recently?"
2. "Events API: who has a `Received Email` event for that campaign?"

That polling job is what "**the sweep**" means — `push:sweep-klaviyo-campaigns`
sweeps through recently-sent campaigns and, for each one, pages through its
recipient list and dispatches a push per recipient. It's not instant (roughly
10–25 minutes after send, because it waits an extra "settle" window for
Klaviyo's Events API to catch up), but it needs zero configuration inside
Klaviyo — you don't touch anything per-campaign.

```
Every 10 min: SweepKlaviyoCampaignsCommand
  → GET /api/campaigns  (find newly "Sent")
  → for each: SweepCampaignRecipientsJob
       → GET /api/events (metric=Received Email, paged)
       → per recipient: queue a push
```

Both paths converge on the same two jobs after detection —
`SendPushToRecipientJob` (looks up the recipient's registered devices) →
`SendPushNotificationJob` (actually calls FCM). Nothing below differs between
the two paths once a recipient email is known.

---

## Part 2 — Klaviyo account setup

### 2.1 API key

You said you already created a private API key with **full access**. That
works, but it's more privilege than this integration needs and is worth
tightening:

1. Klaviyo → **Settings → API Keys**.
2. Create a **new** private key scoped to only:
   - **Campaigns: Read**
   - **Events: Read**
   - **Metrics: Read**
3. Put it in `.env`, and revoke the full-access one once the new one works:
   ```
   KLAVIYO_API_KEY=pk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
   KLAVIYO_API_REVISION=2025-04-15
   ```
   (Leave the revision at the default unless you have a specific reason to pin a different one — it must be a revision string Klaviyo still supports for your account.)

### 2.2 Resolve the "Received Email" metric ID

Only needed for Path B (sweep). The sweep filters events by metric **ID**,
not name, so resolve it once:

```bash
php artisan tinker --execute 'echo app(App\Contracts\Klaviyo\KlaviyoApiClientInterface::class)->getMetricId("Received Email");'
```

Paste the result into `.env`:

```
KLAVIYO_RECEIVED_EMAIL_METRIC_ID=<id-printed-above>
```

If it prints nothing, the account has never had a "Received Email" event
recorded (no campaign or flow has ever gone out) — send anything first, then
retry.

### 2.3 Webhook secret (Path A only)

Klaviyo flow webhooks carry no signature, so we authenticate with a shared
secret header instead ([VerifyKlaviyoWebhookSecret.php](../app/Http/Middleware/VerifyKlaviyoWebhookSecret.php)).

```bash
php artisan tinker --execute 'echo bin2hex(random_bytes(32));'
```

```
KLAVIYO_WEBHOOK_SECRET=<generated-value>
KLAVIYO_WEBHOOK_AUTH_ENABLED=true
```

### 2.4 Full `.env` block for this feature

```
PUSH_ENABLED=true
PUSH_QUEUE_CONNECTION=database
PUSH_TEST_EMAILS=you@example.com          # see Part 3 — this is your safety net
PUSH_SWEEP_ENABLED=false                  # turn on only in Part 5, step 2

KLAVIYO_API_KEY=pk_...
KLAVIYO_API_REVISION=2025-04-15
KLAVIYO_WEBHOOK_SECRET=<generated>
KLAVIYO_WEBHOOK_AUTH_ENABLED=true
KLAVIYO_RECEIVED_EMAIL_METRIC_ID=<resolved-id>
```

Run `php artisan config:clear` after any `.env` edit — queue workers cache
config in memory and won't see changes until restarted too:

```bash
php artisan config:clear
php artisan queue:restart
```

---

## Part 3 — The safety net: `PUSH_TEST_EMAILS`

This is the answer to "how do I test without touching production campaigns
or shooting anything to live users." It's already built into both code
paths, not something you need to add:

- [KlaviyoFlowWebhookController.php:42-49](../app/Http/Controllers/Webhook/KlaviyoFlowWebhookController.php#L42-L49) — every flow webhook call is checked against the allowlist **before** anything is queued.
- [SweepCampaignRecipientsJob.php:63-65](../app/Jobs/Push/SweepCampaignRecipientsJob.php#L63-L65) — every recipient the sweep discovers is checked against the allowlist **before** a push job is dispatched.

**As long as `PUSH_TEST_EMAILS` is set to your own email(s), no other
recipient can ever receive a push from this system — no matter what happens
on the Klaviyo side.** This means:

- You _can_ safely attach the webhook action to a real, live, production
  flow while testing — real customers who trigger that flow will just be
  silently skipped (logged at `info` level, no push, no error) because their
  email isn't in the allowlist.
- You _can_ safely turn on `PUSH_SWEEP_ENABLED=true` even if a real campaign
  goes out to your full customer list during testing — the sweep will find
  it, count every recipient in `klaviyo_campaign_sweeps.recipients_found`,
  but only ever dispatch a push for emails in the allowlist. Everyone else is
  just a number in that count, never touched.

The only two ways to accidentally reach real customers are: clearing
`PUSH_TEST_EMAILS` entirely, or a recipient's email happening to already be
in the allowlist. Neither happens by accident.

**Recommendation:** keep `PUSH_TEST_EMAILS` set for the entirety of Part 4
and Part 5's testing, even though Part 4 also uses an isolated test list/flow
as a second, independent layer of safety (belt and suspenders).

---

## Part 4 — Build an isolated test rig (no risk, no production flows touched)

You don't need to touch any real flow or send a real campaign to test the
mechanics. Build a throwaway rig once:

### 4.1 A private test list

Klaviyo → **Lists & Segments → Create List** → name it e.g. `QA - Push
Notification Test`. Do not subscribe anyone but yourself and any teammate
emails to it.

### 4.2 A throwaway test flow (for Path A / webhook testing)

1. **Flows → Create Flow → Build your own** (blank).
2. Trigger: **"Added to List"** → select `QA - Push Notification Test`.
3. Add an **Email** action (any placeholder content — this email actually
   sends, so keep it obviously a test, e.g. subject "QA test — ignore").
4. Add a **Webhook** action right after it, configured exactly as it will be
   in production:
   - Method: `POST`
   - URL: `https://<your-app-host>/webhook/klaviyo-flow-email`
   - Headers: `Content-Type: application/json`, `X-Klaviyo-Webhook-Secret: <your secret>`
   - Body:
     ```json
     {
       "email": "{{ person.email }}",
       "flow_id": "qa-test-flow",
       "message_id": "qa-test-message",
       "title": "QA Test Push",
       "body": "If you see this, the pipeline works.",
       "deep_link": "app://home"
     }
     ```
5. **Publish** the flow (draft flows never fire).

### 4.3 A throwaway test campaign (for Path B / sweep testing)

Reuse the same list:

1. **Campaigns → Create Campaign** → name it e.g. `QA Sweep Test`.
2. Recipients: the `QA - Push Notification Test` list (not "All customers").
3. Write anything as content, obviously marked as a test.
4. **Send now** (not "Send test email" — that preview feature does not
   reliably produce a `Sent`-status campaign or real `Received Email`
   events; you need an actual send, just scoped to a list of only your own
   addresses).

This _is_ a real Klaviyo send — but only to addresses you control, so it is
not "shooting a campaign to live users." Nobody outside the QA list is ever
contacted.

---

## Part 5 — Step-by-step testing

Make sure a queue worker is running throughout:

```bash
php artisan queue:work --queue=push,push-fanout
```

Register a device token for your own account first (from the mobile app, or
manually):

```bash
curl -X POST https://<host>/api/v1/push/device-tokens \
  -H "Authorization: Bearer <shopify-customer-token>" \
  -H "Content-Type: application/json" \
  -d '{"fcm_token":"<real-fcm-token-from-your-device>","platform":"android"}'
```

### 5.1 Test Path A (flow webhook)

1. Add your own email to the `QA - Push Notification Test` list (this fires the trigger).
2. Watch `storage/logs/push.log` (the `push` log channel) — no warnings expected.
3. Check `klaviyo_webhook_events` table → new row for your email.
4. Check `push_notifications` table → row present, `status` goes `pending` → `sent`.
5. Your device receives the push; tapping should route via `data.deep_link`.

### 5.2 Test Path B (sweep)

1. Send the `QA Sweep Test` campaign (Part 4.3).
2. Wait `PUSH_SWEEP_SETTLE_MINUTES` (default 15 min) after send — Klaviyo's Events API populates asynchronously; sweeping earlier just finds nothing yet.
3. Turn the sweep on and run it manually instead of waiting for the schedule:
   ```
   PUSH_SWEEP_ENABLED=true
   ```
   ```bash
   php artisan config:clear
   php artisan push:sweep-klaviyo-campaigns
   ```
4. Check:
   - Command prints `Dispatched 1 campaign sweep(s).`
   - `klaviyo_campaign_sweeps` row for `QA Sweep Test`: `status` → `pending` → `sweeping` → `completed`, with `recipients_found`/`pushes_dispatched` populated.
   - `push_notifications` row for your email, push received on device.

Once confirmed, the schedule in [routes/console.php](../routes/console.php) (`everyTenMinutes()`) takes over automatically — no extra cron setup beyond Laravel's scheduler already running (`* * * * * php artisan schedule:run` in the server crontab).

### 5.3 Troubleshooting

| Symptom                                                                            | Likely cause                                                              | Fix                                                                                             |
| ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| `401`, "Klaviyo webhook secret rejected" in `push` log                             | Header name/value mismatch                                                | Confirm header is exactly `X-Klaviyo-Webhook-Secret`; value matches `.env` after `config:clear` |
| `200 OK` but nothing in `klaviyo_webhook_events`                                   | `PUSH_ENABLED` is false                                                   | Set `true`, `config:clear`                                                                      |
| Row in `klaviyo_webhook_events`, nothing in `push_notifications`                   | Email not in `PUSH_TEST_EMAILS`, or no device token registered            | Confirm both                                                                                    |
| `push_notifications.status=failed`, `error_code=token_invalid`                     | Stale/wrong FCM token                                                     | Re-register token from the actual test device                                                   |
| Nothing happens, no log entry at all                                               | Flow still in draft, or webhook URL unreachable from the internet         | Publish the flow; `curl` the URL from an external network to confirm it resolves                |
| Sweep command prints `Push sweep disabled.`                                        | `PUSH_ENABLED` or `PUSH_SWEEP_ENABLED` false                              | Set both true                                                                                   |
| Sweep completes but `pushes_dispatched` stays `0` while `recipients_found` is high | Working as intended — none of those recipients were in `PUSH_TEST_EMAILS` | Expected during testing; this is the safety net from Part 3                                     |
| `getMetricId('Received Email')` returns null                                       | Account has no such event yet                                             | Send anything through Klaviyo once, then retry                                                  |

---

## Part 6 — Rolling out to real flows/campaigns

Once Parts 4–5 pass:

1. Add the same **Webhook action** (Part 4.2 config, with the real flow's
   own `flow_id`/`message_id` values instead of `qa-test-*`) to each
   production flow you want mirrored as a push — one at a time, checking the
   `push` log after publishing each. `PUSH_TEST_EMAILS` still protects real
   customers at this stage.
2. Leave `PUSH_SWEEP_ENABLED=true` — it now also watches real campaigns, but
   again only pushes to the allowlist.
3. When ready for all real customers: clear `PUSH_TEST_EMAILS` (empty value
   = no restriction). Do this last, deliberately, not by accident.
4. Ensure a queue worker for `push`/`push-fanout` runs permanently in
   production under a process manager (supervisor/systemd) — not just your
   manual `queue:work` from testing.
5. Optionally delete the QA test list/flow/campaign once satisfied, or leave
   them — they cost nothing and are handy for regression-testing after any
   future change to this pipeline.

---

## Part 7 — Kill switches

| Env var                              | Effect when `false`                                                                                                                 |
| ------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------- |
| `PUSH_ENABLED`                       | Entire pipeline no-ops: webhook returns 200 without queuing, sweep command exits immediately, send jobs return without calling FCM. |
| `PUSH_SWEEP_ENABLED`                 | Only Path B (campaigns) stops; flow webhooks keep working.                                                                          |
| `KLAVIYO_WEBHOOK_AUTH_ENABLED=false` | **Local testing only** — disables secret verification on the webhook endpoint. Never disable in production.                         |

Any of these can be flipped from the environment with no deploy and no
Klaviyo-side changes.
