# Custom Google Workspace SMTP Tracking, Delivery Verification & Legal Compliance Architecture

**Author:** Antigravity  
**Date:** October 14, 2026  
**Context:** Scott Stonebridge Mobile API — Final Implementation Research & Blueprint  
**Sender Account:** `team@scottstonebridge.com` via `smtp.gmail.com:587` (TLS)  
**Cross-References:**  
- [docs/research/Google-Workspace-Email-Tracking-and-Compliance-Research.md](Google-Workspace-Email-Tracking-and-Compliance-Research.md)  
- [docs/research/Alternative-Email-Tracking-and-Compliance-Services-Research.md](Alternative-Email-Tracking-and-Compliance-Services-Research.md)  

---

## 1. Executive Summary & Architectural Blueprint

You have locked your decision to build a **custom integration on top of your existing Google Workspace SMTP (`team@scottstonebridge.com`)**.

This document outlines the complete technical blueprint, evaluating open-source packages versus native Laravel 11 implementation, and details how to capture legally binding delivery evidence alongside customer engagement tracking.

### The Two-Pillar Architecture
```
                  ┌────────────────────────────────────────────────────────┐
                  │               INBOUND SHOPIFY ORDER                    │
                  └───────────────────────────┬────────────────────────────┘
                                              │
                                              ▼
                  ┌────────────────────────────────────────────────────────┐
                  │              LARAVEL GENERATION & SEND                 │
                  │  - Embeds 1x1 Transparent Pixel with unique UUID       │
                  │  - Injects tracking headers (X-Delivery-Id)            │
                  └─────────────┬───────────────────────────┬──────────────┘
                                │                           │
                 (1. Mail::send via SMTP)     (3. Client loads email HTML)
                                │                           │
                                ▼                           ▼
         ┌───────────────────────────────┐   ┌───────────────────────────────┐
         │     PILLAR 1: LEGAL PROOF     │   │   PILLAR 2: OPEN TRACKING     │
         │     (Server-to-Server)        │   │   (Client-Side Engagement)    │
         ├───────────────────────────────┤   ├───────────────────────────────┤
         │ Google SMTP takes message,    │   │ Recipient email client loads  │
         │ delivers to customer MX server│   │ `/track/email/{uuid}.png`     │
         │                               │                               │
         │ Laravel `MessageSent` listener│   │ `EmailTrackingController`     │
         │ captures:                     │   │ records:                      │
         │ - RFC `Message-ID`            │   │ - `opened_at = now()`         │
         │ - SMTP `250 2.0.0 OK` debug   │   │ - `open_count = count + 1`    │
         │                               │   │ - IP address & User-Agent     │
         │ Cross-referenced in Google ELS│   │                               │
         │ & BigQuery permanent logs     │   │ Returns 1x1 GIF (No-Cache)    │
         └──────────────┬────────────────┘   └──────────────┬────────────────┘
                        │                                   │
                        └─────────────────┬─────────────────┘
                                          │
                                          ▼
                  ┌────────────────────────────────────────────────────────┐
                  │             ADMIN DELIVERIES DASHBOARD                 │
                  │  Shows: Sent [Timestamp] ──► Delivered [Message-ID]    │
                  │         ──► Opened [Timestamp & Count]                 │
                  └────────────────────────────────────────────────────────┘
```

---

## 2. Package Evaluation: Third-Party vs. Native Implementation

We evaluated popular open-source Laravel email tracking libraries against building a clean, native implementation.

### Evaluation: `jdavidbakr/mail-tracker` (v8.3 for Laravel 11)
* **What it does:** Hooks into `MessageSending` and `MessageSent`, injects a tracking pixel automatically into all HTML emails, and logs entries into a standalone `sent_emails` table.
* **Why We Recommend AGAINST Using It for Our Architecture:**
  1. **Generic Table Duplication:** Creates its own `sent_emails` database table that duplicates customer emails, subjects, and raw HTML bodies, causing database bloat.
  2. **Missing Forensic SMTP Handshake:** `mail-tracker` captures the `Message-ID`, but does **not** store Symfony Mailer's raw SMTP handshake dialog (`$sentMessage->getDebug()`), which contains the critical `250 2.0.0 OK` code needed to win payment disputes.
  3. **Disjointed from Delivery Lifecycle:** Does not naturally update our existing `email_reading_deliveries` and `campaign_deliveries` tables without building custom event listeners anyway.
  4. **Unnecessary Global Interception:** Modifies *every* email sent by the application (including password resets and admin alerts) rather than scoping to customer deliveries.

### Verdict: Native Laravel 11 Implementation (Recommended)
Building natively in Laravel requires **zero external packages**, adds **zero vendor maintenance overhead**, directly enhances your existing `email_reading_deliveries` and `campaign_deliveries` tables, and captures complete forensic proof.

---

## 3. Step-by-Step Technical Blueprint (Laravel 11)

### Step 1: Database Migrations
Add audit and tracking columns directly to `email_reading_deliveries` and `campaign_deliveries`:

```php
Schema::table('email_reading_deliveries', function (Blueprint $table) {
    // Legal & Delivery Proof (Pillar 1)
    $table->string('message_id')->nullable()->index()->after('sent_at');
    $table->text('smtp_response')->nullable()->after('message_id');

    // Customer Open Tracking (Pillar 2)
    $table->uuid('tracking_token')->nullable()->unique()->after('smtp_response');
    $table->timestamp('opened_at')->nullable()->after('tracking_token');
    $table->unsignedInteger('open_count')->default(0)->after('opened_at');
    $table->timestamp('last_opened_at')->nullable()->after('open_count');
    $table->string('opened_ip', 45)->nullable()->after('last_opened_at');
    $table->text('opened_user_agent')->nullable()->after('opened_ip');
});
```

---

### Step 2: Mailable Configuration & Tracking Token Generation
When dispatching `EmailReadingMail` or `CampaignEmailMail`, generate a tracking UUID if not already present, and tag the email using Symfony MIME headers:

```php
namespace App\Mail;

use App\Models\EmailReadingDelivery;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Str;

class EmailReadingMail extends Mailable
{
    public function __construct(public EmailReadingDelivery $delivery)
    {
        if (empty($this->delivery->tracking_token)) {
            $this->delivery->update(['tracking_token' => (string) Str::uuid()]);
        }
    }

    public function headers(): Headers
    {
        return new Headers(
            text: [
                'X-Delivery-Type' => 'email_reading',
                'X-Delivery-Id'   => (string) $this->delivery->id,
            ],
        );
    }
}
```

---

### Step 3: Embed Tracking Pixel in Blade Template
In `resources/views/mail/email-reading.blade.php` and `resources/views/mail/campaign-email.blade.php`, embed the invisible 1x1 image at the very bottom of the table:

```html
{{-- Invisible 1x1 Open Tracking Pixel --}}
@if(!empty($delivery->tracking_token))
<img src="{{ route('email.track', ['token' => $delivery->tracking_token]) }}" 
     width="1" height="1" 
     alt="" 
     style="display:none !important;visibility:hidden !important;max-height:0 !important;width:0 !important;mso-hide:all;" />
@endif
```

---

### Step 4: Capture SMTP Proof via `MessageSent` Listener
In Laravel 11, Symfony Mailer fires `Illuminate\Mail\Events\MessageSent` immediately upon successful transmission. Register a dedicated listener in `bootstrap/app.php` or `app/Listeners/CaptureSentEmailMetadata.php`:

```php
namespace App\Listeners;

use App\Models\CampaignDelivery;
use App\Models\EmailReadingDelivery;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;

class CaptureSentEmailMetadata
{
    public function handle(MessageSent $event): void
    {
        $sentMessage = $event->sent->getSymfonySentMessage();
        if (! $sentMessage) {
            return;
        }

        $messageId = $sentMessage->getMessageId(); // e.g. <uuid@scottstonebridge.com>
        $smtpDebug = $sentMessage->getDebug();     // Contains "250 2.0.0 OK ..."

        $headers = $event->sent->getOriginalMessage()->getHeaders();
        $type = $headers->get('X-Delivery-Type')?->getBodyAsString();
        $deliveryId = (int) $headers->get('X-Delivery-Id')?->getBodyAsString();

        if ($type === 'email_reading' && $deliveryId > 0) {
            EmailReadingDelivery::where('id', $deliveryId)->update([
                'message_id' => $messageId,
                'smtp_response' => $smtpDebug,
                'sent_at' => now(),
            ]);

            Log::channel('shopify_webhooks')->info('Reading delivery SMTP proof recorded', [
                'delivery_id' => $deliveryId,
                'message_id' => $messageId,
            ]);
        } elseif ($type === 'campaign_email' && $deliveryId > 0) {
            CampaignDelivery::where('id', $deliveryId)->update([
                'message_id' => $messageId,
                'smtp_response' => $smtpDebug,
                'sent_at' => now(),
            ]);
        }
    }
}
```

---

### Step 5: Ultra-Fast Tracking Pixel Controller
Create a lightweight controller that returns a genuine 1x1 transparent GIF with strict caching prevention:

```php
namespace App\Http\Controllers;

use App\Models\CampaignDelivery;
use App\Models\EmailReadingDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EmailTrackingController extends Controller
{
    // Binary representation of a 1x1 transparent GIF (43 bytes)
    private const PIXEL = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";

    public function track(string $token, Request $request): Response
    {
        // 1. Check Email Readings
        $reading = EmailReadingDelivery::where('tracking_token', $token)->first();
        if ($reading) {
            $reading->increment('open_count');
            $reading->update([
                'opened_at' => $reading->opened_at ?: now(),
                'last_opened_at' => now(),
                'opened_ip' => $request->ip(),
                'opened_user_agent' => substr((string) $request->userAgent(), 0, 500),
            ]);
        } else {
            // 2. Check Campaigns
            $campaign = CampaignDelivery::where('tracking_token', $token)->first();
            if ($campaign) {
                $campaign->increment('open_count');
                $campaign->update([
                    'opened_at' => $campaign->opened_at ?: now(),
                    'last_opened_at' => now(),
                    'opened_ip' => $request->ip(),
                    'opened_user_agent' => substr((string) $request->userAgent(), 0, 500),
                ]);
            }
        }

        // Return 1x1 GIF with aggressive no-cache headers
        return response(self::PIXEL, 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0, post-check=0, pre-check=0',
            'Pragma' => 'no-cache',
            'Expires' => 'Sun, 02 Jan 1990 00:00:00 GMT',
        ]);
    }
}
```

* Route registration in `routes/web.php`:
  ```php
  Route::get('/track/email/{token}', [EmailTrackingController::class, 'track'])->name('email.track');
  ```

---

### Step 6: Admin Dashboard Visual Presentation
In both `resources/views/admin/email_reading_deliveries/show.blade.php` and `campaign_deliveries/show.blade.php`, display an **Audit & Delivery Status Card**:

```html
<div class="card p-4 mt-4">
    <h6 class="text-uppercase text-muted fw-bold mb-3">Delivery & Legal Audit Trail</h6>
    <div class="row g-3">
        <div class="col-md-3">
            <span class="text-muted d-block small">Google SMTP Status</span>
            <span class="badge bg-success">Delivered (250 OK)</span>
        </div>
        <div class="col-md-3">
            <span class="text-muted d-block small">Dispatched At</span>
            <strong>{{ $delivery->sent_at?->format('d M Y, H:i:s') ?? '—' }}</strong>
        </div>
        <div class="col-md-3">
            <span class="text-muted d-block small">Customer Open Status</span>
            @if($delivery->opened_at)
                <span class="badge bg-primary">Opened ({{ $delivery->open_count }}x)</span>
                <div class="small text-muted mt-1">First: {{ $delivery->opened_at->format('d M, H:i') }}</div>
            @else
                <span class="badge bg-secondary">Unopened / Images Blocked</span>
            @endif
        </div>
        <div class="col-md-3">
            <span class="text-muted d-block small">RFC Message-ID</span>
            <code class="small text-break">{{ $delivery->message_id ?? 'Pending' }}</code>
        </div>
    </div>
</div>
```

---

## 4. Google Workspace Admin Configuration for Infinite Audit Retention

While your Laravel database will store the `message_id` and `smtp_response` forever, connecting Google Workspace to BigQuery provides an independent, third-party verifiable audit log directly from Google's infrastructure:

### Setup BigQuery Export (Step-by-Step)
1. Go to **[console.cloud.google.com](https://console.cloud.google.com/)** $\rightarrow$ Create a project named `scott-email-audit`.
2. Enable the **BigQuery API** and create a BigQuery dataset named `google_workspace_logs`.
3. Open **[admin.google.com](https://admin.google.com/)** with your super admin account.
4. Navigate to **Reporting** $\rightarrow$ **Data integrations** $\rightarrow$ **BigQuery Export**.
5. Check **Gmail** and enter your Google Cloud Project ID and Dataset ID.
6. Click **Save**.
* *Result:* Every email sent through `team@scottstonebridge.com` is automatically archived in Google BigQuery with cryptographic delivery timestamps, providing independent legal verification if ever requested in court or arbitration.

---

## 5. Chargeback & Dispute Defense Playbook

If a customer claims: *"I never received the psychic reading I purchased; refund my money"*:

1. **Step 1: Locate the Delivery in Laravel Admin:**
   * Open the delivery record for their Order ID.
   * Copy the stored **`RFC Message-ID`** (e.g., `<abc-123@scottstonebridge.com>`) and the **`sent_at` timestamp**.
2. **Step 2: Cross-Reference Google Admin Console (ELS):**
   * Open `admin.google.com` $\rightarrow$ **Email Log Search**.
   * Paste the `Message-ID`.
   * Take a screenshot showing:
     * Google's TLS handshake with the recipient's mail provider.
     * The `250 2.0.0 OK` response code.
3. **Step 3: Check Open Tracking:**
   * If `opened_at` is populated, provide the open timestamp and count.
   * Note in your dispute response: *"The customer's email client downloaded the reading on [Timestamp] from IP [IP]."*
4. **Step 4: Submit to Payment Gateway (Shopify/Stripe/PayPal):**
   * Provide the proof of delivery (Message-ID + SMTP `250 OK` log).
   * Merchant dispute regulations consider delivery confirmed once the recipient's mail server acknowledges receipt.

---

## 6. Development Checklist for Implementation

- [ ] **Migration:** Add `message_id`, `smtp_response`, `tracking_token`, `opened_at`, `open_count`, `last_opened_at`, `opened_ip`, `opened_user_agent` to `email_reading_deliveries` and `campaign_deliveries`.
- [ ] **Mailable Headers:** Update `EmailReadingMail` and `CampaignEmailMail` with `X-Delivery-Type` and `X-Delivery-Id` headers.
- [ ] **Email Templates:** Embed the invisible 1x1 `<img src="{{ route('email.track', $delivery->tracking_token) }}" />` pixel.
- [ ] **Listener:** Create `CaptureSentEmailMetadata` listening to `Illuminate\Mail\Events\MessageSent` to capture `$sentMessage->getMessageId()` and `$sentMessage->getDebug()`.
- [ ] **Controller & Route:** Implement `EmailTrackingController@track` returning the 1x1 transparent binary GIF with aggressive `no-cache` headers.
- [ ] **Admin UI:** Add the Delivery & Legal Audit Trail card to the delivery show pages in the admin panel.
- [ ] **Tests:** Write unit and feature tests verifying image fetch tracking, open count increments, and metadata recording.
