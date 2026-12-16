# Bi-Directional Google Calendar Synchronization & Booking Engine
## Operations, Production Setup, and Manual Testing Guide

---

## 1. Feature Architecture Overview

This feature provides **two-way synchronization** between the Laravel appointment booking database and Google Calendar (mobile and desktop apps), eliminating the limitations of single-direction, synchronous booking systems.

```mermaid
flowchart TD
    subgraph Shopify & Storefront
        Customer["Customer Checkout"] --> ShopifyWebhook["Shopify Webhooks\n(orders/paid & orders/cancelled)"]
        ShopifyWebhook --> WebhookInbox["WebhookInbox & DB Event Store\n(< 50ms response)"]
    end

    subgraph Laravel Engine
        WebhookInbox --> QueueWorker["Queued Handlers\n(BookingOrderPaidHandler)"]
        QueueWorker --> DB[("Database\n(scheduled_meetings, time_slots)")]
        Admin["Admin Slot CRUD\n(AvailabilityCalendarController)"] --> SlotJob["SyncSlotsToGoogleSubCalendarJob\n(Chunked Rate-Limited Batches)"]
        Cron["Laravel Scheduler\n(routes/console.php)"] --> WatchCron["calendar:renew-watch (Daily)"]
        Cron --> DeltaCron["calendar:sync-delta (Every 30m)"]
    end

    subgraph Google Calendar Ecosystem
        SlotJob --> SubCal["🟢 'Stonebridge - Available Slots'\n(Secondary Sub-Calendar)"]
        QueueWorker --> PrimaryCal["📅 Scott's Primary Calendar\n(Confirmed Meetings + Google Meet)"]
        GooglePush["Google Push Webhook\n(events.watch)"] --> SyncController["GoogleCalendarWebhookController"]
        SyncController --> SyncJob["ProcessGoogleCalendarSyncJob"]
        SyncJob --> DB
        SyncJob --> SubCal
        SyncJob --> PrimaryCal
    end

    PrimaryCal -.-> ScottMobile["Scott's Mobile Google Calendar App"]
    SubCal -.-> ScottMobile
```

### Key Concepts

1. **Two Distinct Calendars**:
   - **`Stonebridge - Available Slots` (Secondary Sub-Calendar)**: Displays all unbooked `TimeSlot`s as green `🟢 Available (HH:MM - HH:MM)` transparent placeholders.
   - **`Primary Calendar` (`primary`)**: Contains confirmed customer bookings with Google Meet video conference links and customer attendee emails.
2. **Dual-Entry Booking**:
   - Customers book via Shopify storefront checkout.
   - Scott can book directly inside his Google Calendar app by either editing a green placeholder or creating an event directly on his primary calendar at an open slot time.
3. **Collision Protection (Strict Revert)**:
   - If a meeting is dragged onto an already occupied time slot in Google Calendar, Laravel detects the collision, snaps the event back to its original time slot, and emails Scott an alert.
4. **Resilience & Watch Automation**:
   - Webhooks respond in `< 50ms` using the transactional `WebhookInbox`.
   - Watch channels are checked and renewed daily before their 7-day TTL (`calendar:renew-watch`).
   - Incremental delta sync runs every 30 minutes via Google's `syncToken` (`calendar:sync-delta`) to catch any events missed during network interruptions.

---

## 2. Google Cloud Setup from Scratch (Your Own Google Account)

Follow these steps to set up Google Calendar API credentials with your personal Google account for testing.

### Step 2.1: Create a Google Cloud Project
1. Go to the [Google Cloud Console](https://console.cloud.google.com/).
2. Click the project dropdown at the top left and click **New Project**.
3. Name your project (e.g., `Stonebridge Booking Dev`) and click **Create**.

### Step 2.2: Enable Google Calendar API
1. In the left navigation menu, go to **APIs & Services** > **Library**.
2. Search for **Google Calendar API**.
3. Click on **Google Calendar API** and click **Enable**.

### Step 2.3: Configure OAuth Consent Screen
1. Go to **APIs & Services** > **OAuth consent screen**.
2. Select **External** (or **Internal** if using Google Workspace) and click **Create**.
3. Fill in the required fields:
   - **App name**: `Stonebridge Calendar Sync`
   - **User support email**: Your Google email.
   - **Developer contact information**: Your Google email.
4. Click **Save and Continue**.
5. In the **Scopes** step, click **Add or Remove Scopes**:
   - Filter or look for: `.../auth/calendar` (`https://www.googleapis.com/auth/calendar` — *See, edit, share, and permanently delete all the calendars you can access using Google Calendar*).
   - Check the box and click **Update**, then **Save and Continue**.
6. In the **Test users** step:
   - Click **Add Users**.
   - Enter your personal Google email address (the one you will authenticate with).
   - Click **Add**, then **Save and Continue**.

### Step 2.4: Create OAuth 2.0 Web Client Credentials
1. Go to **APIs & Services** > **Credentials**.
2. Click **Create Credentials** > **OAuth client ID**.
3. Application type: Select **Web application**.
4. Name: `Stonebridge Local Dev`.
5. Under **Authorized redirect URIs**, click **Add URI**:
   - For local development: `http://localhost:8000/admin/google-calendar/auth` (or your local domain, e.g. `http://scott-stonebridge-mobile-api.test/admin/google-calendar/auth`).
   - For staging/production: `https://your-domain.com/admin/google-calendar/auth`.
6. Click **Create**.
7. Copy the **Client ID** and **Client Secret**.

---

## 3. Environment Configuration (`.env`)

Add or update the following keys in your `.env` file:

```env
# -----------------------------------------------------------------------------
# Google Calendar & Booking Configuration
# -----------------------------------------------------------------------------
GOOGLE_CLIENT_ID="YOUR_CLIENT_ID.apps.googleusercontent.com"
GOOGLE_CLIENT_SECRET="YOUR_CLIENT_SECRET"
GOOGLE_REDIRECT_URI="http://localhost:8000/admin/google-calendar/auth"

# Base Application Timezone (adheres to UK Europe/London)
APP_TIMEZONE="Europe/London"

# Secondary Calendar Name
GOOGLE_SLOTS_CALENDAR_NAME="Stonebridge - Available Slots"

# Public URL for Google Calendar Push Notifications (must be HTTPS; use ngrok for local)
GOOGLE_CALENDAR_WEBHOOK_URL="https://your-tunnel.ngrok-free.app/webhook/google-calendar"
GOOGLE_CALENDAR_CHANNEL_TOKEN="make_a_random_secure_secret_token_here_32_chars"

# Admin alert recipients (set BOTH: collision alerts read CONTACT_ADMIN_EMAIL, watch-renewal alerts read ADMIN_EMAIL)
ADMIN_EMAIL="your-email@example.com"
CONTACT_ADMIN_EMAIL="your-email@example.com"

# Shopify Booking Targeting (comma-separated IDs, Handles, or SKUs for testing)
SHOPIFY_BOOKING_PRODUCT_IDS="101,202"
SHOPIFY_BOOKING_PRODUCT_HANDLES="private-reading,consultation"
SHOPIFY_BOOKING_PRODUCT_SKUS="APPT-1ON1"
SHOPIFY_BOOKING_HMAC_ENABLED=false
```

---

## 4. Initial Authentication & Provisioning

### Step 4.1: Authorize Google Account

> [!IMPORTANT]
> The URL `http://127.0.0.1:8000/admin/google-calendar/auth` is the **OAuth Callback URL** (where Google returns after sign-in with `?code=...`). Navigating directly to it without logging in through Google will show `{"error": "Authorization code missing"}`.

To authorize, choose either **Method A (CLI)** or **Method B (Browser)**:

#### Method A: Built-in Artisan Command (Recommended)
1. Run in your terminal:
   ```bash
   php artisan google:admin-login
   ```
2. The command outputs a link starting with `https://accounts.google.com/o/oauth2/v2/auth?...`.
3. Open that link in your browser, sign into your Google Account, and click **Allow**.
4. When Google redirects back to your browser with `?code=...`, the browser will display:
   ```json
   {
       "message": "Admin Google Calendar token stored successfully"
   }
   ```
5. You can now press `Ctrl + C` in Cmder to exit the CLI prompt (the token is already in the database).

#### Method B: Browser Direct Link
1. Construct this URL by replacing `YOUR_CLIENT_ID` with the `GOOGLE_CLIENT_ID` from your `.env`:
   ```text
   https://accounts.google.com/o/oauth2/v2/auth?response_type=code&client_id=YOUR_CLIENT_ID&redirect_uri=http://127.0.0.1:8000/admin/google-calendar/auth&scope=https://www.googleapis.com/auth/calendar&access_type=offline&prompt=consent
   ```
2. Open it in Chrome, click your Google account, and grant Calendar permissions.
3. Google redirects back to `http://127.0.0.1:8000/admin/google-calendar/auth?code=...` and saves the encrypted tokens to `google_tokens`.

---

### Step 4.2: Provision the Secondary Sub-Calendar & Backfill Slots
Run:
```bash
php artisan calendar:setup
```

**What this command does:**
1. Validates the Google OAuth token.
2. Checks Google Calendar for `Stonebridge - Available Slots`. If not found, creates it automatically.
3. Saves the sub-calendar ID in the `configurations` table under `GoogleCalendar.slots_calendar_id`.
4. Queries all future unbooked `TimeSlot`s from the database and projects them as `🟢 Available (HH:MM - HH:MM)` placeholders on the sub-calendar.

---

### Step 4.3: Initialize Watch Channels (Google Push Webhooks)
Run:
```bash
php artisan calendar:renew-watch --force
```

**What this command does:**
1. Subscribes Google Calendar `events.watch` on both your Primary Calendar and `Stonebridge - Available Slots`.
2. Sets webhook destination to `GOOGLE_CALENDAR_WEBHOOK_URL`.
3. Stores channel IDs, resource IDs, and 7-day expiration timestamps in the `configurations` table.

---

## 5. How Customer Name and Details are Passed from Google Calendar

When Scott books or converts a slot in Google Calendar, Laravel uses a smart multi-tier parser to capture the customer's name, email, and phone:

```mermaid
flowchart TD
    Event["Google Calendar Event Created / Edited"] --> CheckDesc{"Does Description contain\n'Name: ...'?"}
    CheckDesc -- Yes --> UseDescName["Extract Name from Description\n(e.g. 'Name: Ajay Yadav')"]
    CheckDesc -- No --> CheckGuest{"Is there a Guest / Attendee\nwith Display Name?"}
    CheckGuest -- Yes --> UseGuestName["Extract Name from Google Guest Profile\n(e.g. 'Ajay Yadav')"]
    CheckGuest -- No --> ParseTitle["Parse Event Title / Summary\nStrip '🟢', 'Meeting with', '(10:00 - 10:30)'\nExtract clean name: 'Ajay Yadav'"]
    
    UseDescName --> SaveMeeting["Save ScheduledMeeting to Database"]
    UseGuestName --> SaveMeeting
    ParseTitle --> SaveMeeting
```

### Where You Can Put the Customer Name:

1. **Option 1: In the Event Description Box (Most Explicit & Recommended)**:
   Below the existing slot text in Google Calendar's description, add:
   ```text
   Name: Ajay Yadav
   Phone: +447123456789
   ```
   *Laravel automatically parses the `Name:` and `Phone:` fields from the description.*

2. **Option 2: In the "Add Guests" Field**:
   In the **Guests** panel on the right, add their email:
   ```text
   ajay.yadav@dotsquares.com
   ```
   *Google Calendar automatically passes their account Display Name (`Ajay Yadav`) and email to Laravel.*

3. **Option 3: In the Event Title**:
   You can change the title to any of the following:
   - `Ajay Yadav`
   - `Meeting with Ajay Yadav`
   - `🟢 Meeting with Ajay Yadav (10:00 - 10:30)`
   *Laravel automatically strips emojis (`🟢`), common prefixes (`Meeting with`), and time ranges `(10:00 - 10:30)` to isolate `"Ajay Yadav"` as the customer's name!*

---

## 5. Production Setup Checklist

When deploying to production, follow this checklist:

- [ ] **Google Cloud Project**:
  - Switch OAuth Consent Screen from **Testing** to **In Production** (or verify the app if required for external public users; internal Google Workspace users do not require verification).
  - Add production redirect URI: `https://production-domain.com/admin/google-calendar/auth`.
- [ ] **Server `.env`**:
  - Ensure `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, and `GOOGLE_REDIRECT_URI` use production values.
  - Set `GOOGLE_CALENDAR_WEBHOOK_URL=https://production-domain.com/webhook/google-calendar`.
  - Set `SHOPIFY_BOOKING_HMAC_ENABLED=true` and configure `SHOPIFY_BOOKING_WEBHOOK_SECRET`.
  - Set `ADMIN_EMAIL` and `CONTACT_ADMIN_EMAIL` to Scott's email (renewal alerts and collision alerts read different keys).
- [ ] **Cron Configuration**:
  Verify the Laravel scheduler is running in `/etc/crontab`:
  ```bash
  * * * * * cd /var/www/your-app && php artisan schedule:run >> /dev/null 2>&1
  ```
  This automatically drives:
  - `calendar:renew-watch` (Daily at midnight).
  - `calendar:sync-delta` (Every 30 minutes).
- [ ] **Queue Worker**:
  Ensure a background queue worker is active (e.g. via Supervisor) **and that it processes the `default` queue**. The calendar jobs (`ProcessGoogleCalendarSyncJob`, `SyncSlotsToGoogleSubCalendarJob`) have no named queue, so a worker started with only named queues (`--queue=shopify-webhooks,readings,...`) never runs them:
  ```bash
  php artisan queue:work --queue=default --tries=3 --timeout=120
  ```
  After every deployment that touches calendar code, run `php artisan queue:restart` so long-running workers load the new code.
- [ ] **Run Setup Command Once on Deployment**:
  ```bash
  php artisan calendar:setup
  php artisan calendar:renew-watch --force
  ```

---

## 6. Manual Testing Playbook (Step-by-Step Scenarios)

> [!NOTE]
> For local webhook testing, expose your local server using **ngrok**:
> ```bash
> ngrok http 8000
> ```
> Update `GOOGLE_CALENDAR_WEBHOOK_URL` in `.env` to `https://<your-subdomain>.ngrok-free.app/webhook/google-calendar` and re-run `php artisan calendar:renew-watch --force`.

---

### Scenario 1: Visual Verification on Google Calendar
1. Open [Google Calendar Web](https://calendar.google.com/) or the Google Calendar app on your phone.
2. In the left panel under "My calendars", verify that **`Stonebridge - Available Slots`** appears with its own color checkbox (e.g. green).
3. Ensure the calendar is toggled **on**.
4. Look at upcoming days where you have configured time slots:
   - **Expected**: Every unbooked time slot appears as an event titled:
     `🟢 Available (10:00 - 10:30)` with transparency set to free.

---

### Scenario 2: Admin Availability CRUD Sync
1. Open your Admin dashboard at `/admin/availability-calendar`.
2. **Add a new slot** (e.g., tomorrow at 15:00 - 15:30).
   - In background, `SyncSlotsToGoogleSubCalendarJob` runs.
   - Refresh Google Calendar -> see `🟢 Available (15:00 - 15:30)` appear on the sub-calendar.
3. **Delete the slot** in the Admin dashboard.
   - In background, `SyncSlotsToGoogleSubCalendarJob` runs.
   - Refresh Google Calendar -> see `🟢 Available (15:00 - 15:30)` removed.
4. **Generate a multi-day range** (Availability Templates → Generate Slots). The log shows one `Split … into N per-date job(s)` line, then one `Finished sync successfully` line per date. Past dates are never projected. Use this (not `calendar:setup`) to re-project a large range such as the rest of a month.

---

### Scenario 3: Storefront Shopify Booking Simulation
Simulate a customer completing an order on Shopify:

1. Send a POST request to `/webhook/order-paid-booking` (or use Postman/curl):
   ```bash
   curl -X POST http://localhost:8000/webhook/order-paid-booking \
     -H "Content-Type: application/json" \
     -d '{
       "id": 88001,
       "email": "customer@example.com",
       "customer": {"first_name": "Alice", "last_name": "Smith"},
       "line_items": [
         {
           "id": 1001,
           "product_id": 101,
           "properties": [
             {"name": "availability_date", "value": "2026-10-30"},
             {"name": "time_slot_id", "value": "1"}
           ]
         }
       ]
     }'
   ```
2. If queue is asynchronous, run `php artisan queue:work --once`.
3. **Check Results**:
   - Database: `scheduled_meetings` has a new record for order `88001` with `status = 'confirmed'`.
   - Google Calendar:
     - The `🟢 Available` placeholder for that slot is **removed** from `Stonebridge - Available Slots`.
     - A new confirmed meeting appears on **Primary Calendar** titled `Meeting with Alice Smith` with a Google Meet link.

---

### Scenario 4: Scott Books Directly from Google Calendar (Dual-Entry)
**Option A (green placeholder):** open a `🟢 Available` entry on the sub-calendar and add a guest. Expected: a `scheduled_meetings` row, a 🔴 event with a Meet link on the primary calendar, and the placeholder deleted. The guest receives Google's original 🟢 invitation immediately, then the 🔴 invitation, and the 🟢 one is cancelled (conversion uses `sendUpdates: 'all'`). The meeting only appears if the delta sync reaches the event (all pages are read); log line: `Sub-calendar placeholder conversion detected`.

**Option B (direct on primary):**
1. In your Google Calendar app, navigate to a future date with open slots.
2. Create an event **directly on your Primary Calendar** at the exact time of an open slot (e.g., 11:00 - 11:30 tomorrow) with title `Coffee with VIP Client` and add attendee `vip@example.com`.
3. Save the event.
4. Google triggers the push webhook to `/webhook/google-calendar`.
5. Process the queue (`php artisan queue:work --once` if not running daemon).
6. **Check Results**:
   - The slot is automatically claimed in Laravel: `scheduled_meetings` has a record for `vip@example.com` with `status = 'confirmed'`.
   - The green `🟢 Available` placeholder on `Stonebridge - Available Slots` for that time slot is automatically **removed**.

---

### Scenario 5: Meeting Reschedule & Collision Snap-Back Revert
1. In Google Calendar, click the confirmed meeting on your primary calendar and drag it to another unbooked slot on the same day.
   - Google push webhook arrives.
   - Database `scheduled_meetings` updates to the new date/time slot.
   - The old slot gets its `🟢 Available` placeholder restored on the sub-calendar; the new slot has its placeholder removed.
2. **Test Collision Snap-Back**:
   - Drag the meeting onto a slot that is **already booked**.
   - Process the webhook job.
   - **Expected**: Laravel detects collision, refuses to overwrite the existing booking, snaps the event back to its original time in Google Calendar, and sends an alert email: `Calendar Move Collision Prevented - Reverted`.

---

### Scenario 6: Cancellation Sync (Two-Way)
1. **Google Calendar Side**:
   - Delete the meeting event directly in your Google Calendar app.
   - Google sends push webhook.
   - Laravel soft-cancels the meeting: `scheduled_meetings.status = 'cancelled'`.
   - The `🟢 Available` placeholder immediately reappears on `Stonebridge - Available Slots`.
   - For a multi-slot meeting (> 30 min), the linked `blocked_by_calendar` rows are cancelled too and every covered slot gets its placeholder back.
2. **Admin Panel Side**:
   - Go to `/admin/scheduled-meetings` and click **Cancel/Close** on a booking.
   - The meeting is soft-cancelled in the database.
   - Google Calendar primary event is deleted with `sendUpdates: 'all'` (customer gets official Google cancellation email).
   - The `🟢 Available` placeholder reappears on the secondary sub-calendar.

---

### Scenario 6b: Scott Deletes an Open Green Slot
1. In Google Calendar, delete a `🟢 Available` entry on `Stonebridge - Available Slots` (a slot with no booking).
2. After the push (or next delta sync) the log shows `Restoring placeholder for slot N deleted from the sub-calendar` and the green entry reappears. The slot stays open in Admin and on the storefront.
3. Deleting the green entry of a **booked** slot restores nothing (the slot is occupied). Deleting the **meeting** itself is Scenario 6.
4. If the log instead shows `Could not read deleted sub-calendar event …`, Google did not return the deleted event; re-project the date from Admin → Generate.

---

### Scenario 7: Watch Renewal & Delta Sync Commands
Test the console maintenance commands:
1. **Watch Renewal**:
   ```bash
   php artisan calendar:renew-watch
   ```
   - Skips renewal if channels have > 48 hours remaining.
   - Run with `--force`:
     ```bash
     php artisan calendar:renew-watch --force
     ```
     Forces renewal and outputs new Channel IDs.
2. **Delta Sync Safety Net**:
   ```bash
   php artisan calendar:sync-delta --now
   ```
   - Queries Google Calendar for any changes since the last `sync_token`.
   - Reconciles any changes and updates `GoogleCalendar.primary_sync_token` / `GoogleCalendar.slots_sync_token` in `configurations`.
   - Reads every page of results; the token is saved only after the last page. A log line `Received N event(s)` with N exactly 250 and no token update indicates the pre-pagination bug.

---

## 7. Troubleshooting & FAQ

| Problem | Cause | Solution |
|---|---|---|
| `Token expired or credentials missing` | OAuth token in `google_tokens` expired or refresh token revoked. | Visit `/admin/google-calendar/auth` to re-authenticate with your Google account. |
| Placeholders not showing on mobile | Secondary calendar is hidden or unchecked. | Open Google Calendar Mobile App > Settings > Tap `Stonebridge - Available Slots` > Enable **Sync**. |
| Webhook returns 403 Forbidden | `GOOGLE_CALENDAR_CHANNEL_TOKEN` does not match the header token. | Ensure `.env` has matching token or leave token empty in `.env` during local testing. |
| Webhooks not arriving locally | Localhost is not publicly accessible to Google. | Run `ngrok http 8000`, set `GOOGLE_CALENDAR_WEBHOOK_URL` to your ngrok URL, and re-run `php artisan calendar:renew-watch --force`. |
| Booking made from Google never appears in Scheduled Meetings | (1) Sync read only the first page of events (older code), (2) queue worker not running the `default` queue or not restarted after deploy, (3) watch channel expired / wrong token, (4) event start does not exactly match a slot. | Check `appointment_slots.log` for `push notification received`, `Received N event(s)` and `Sub-calendar placeholder conversion detected` / `Ignoring`. Run `php artisan queue:restart`; inspect `jobs` and `failed_jobs`; run `calendar:renew-watch --force`. |
| `Rate Limit Exceeded` (403 `usageLimits`) in the log | Bulk projection exceeded Google's per-user quota; the quota is shared with sync. | Projection now pauses between calls, releases itself for 30s, and splits ranges per date. Avoid `calendar:setup` for large ranges; use Admin → Generate. |
| Slots missing from Google for some dates | Dates before today are never projected; slots created by the `GenerateWeeklyAppoinmentSlots` command are not projected; a green slot was deleted before restoration existed. | Re-run Admin → Generate for the missing future range. |
| Collision email not received | Mail driver is set to `log` or `smtp` credentials invalid. | Check `storage/logs/laravel.log` or set `MAIL_MAILER=log` to inspect sent mail locally. |
