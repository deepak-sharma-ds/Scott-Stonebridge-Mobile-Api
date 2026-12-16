# Appointment Booking & Calendar Synchronization Domain

## Ubiquitous Language

### Availability Date
A specific calendar day (`YYYY-MM-DD`) on which Scott is open to taking appointments. Has many Time Slots.

### Time Slot
A discrete window of time on an Availability Date (e.g. 11:00 - 11:30 Europe/London) that can hold at most one Scheduled Meeting.

### Scheduled Meeting
A confirmed customer appointment booked for a specific Time Slot. Has customer contact details (name, email, phone), an associated Google Calendar Event ID, and a Google Meet conference link.

### Available Slots Sub-Calendar
A dedicated secondary Google Calendar (`Stonebridge - Available Slots`) managed by Laravel. It displays open, unbooked Time Slots as visual placeholder events so Scott can see available capacity in his Google Calendar app.

### Primary vs Sub-Calendar Separation
Confirmed customer meetings reside exclusively on Scott's Primary Calendar (`primary`), enabling default Google Calendar device notifications and smartwatch alerts. The Available Slots Sub-Calendar acts purely as an unbooked inventory layer: when a slot is booked, its placeholder is removed from the sub-calendar and created on the primary calendar; when cancelled, it is removed from the primary calendar and restored to the sub-calendar.

### Dual-Entry Google Booking Workflow
Scott can book appointments directly from Google Calendar via either of two paths:
1. Placeholder Conversion: Adding a guest attendee to an existing `🟢 Available` placeholder on the sub-calendar. Laravel promotes it to a confirmed meeting on the Primary Calendar and deletes the placeholder.
2. Direct Primary Booking: Creating an event directly on the Primary Calendar matching an open Time Slot. Laravel claims the slot, records the Scheduled Meeting, and deletes the corresponding placeholder from the sub-calendar.

For Placeholder Conversion, Laravel creates the primary event and deletes the placeholder with `sendUpdates: 'all'`. Google itself emails the guest a 🟢 invitation the moment Scott saves the placeholder; the guest then also receives the 🔴 invitation with the Meet link, and the original 🟢 invitation is withdrawn so no stale green copy remains.

### Asynchronous Availability Projection
Bulk generation, modification, or deletion of Time Slots in the Laravel Admin responds immediately (< 100ms). A background queued job (`SyncSlotsToGoogleSubCalendarJob`) projects the availability into the Available Slots Sub-Calendar in chunked batches, avoiding HTTP gateway timeouts and honoring Google API rate limits.
- A multi-day range is split into one small job per date (single-date jobs run inline and never split again), so no job outlives the worker timeout and a failed day retries on its own.
- Projection pauses briefly between Google calls, and a Google rate-limit error (HTTP 429, or 403 `rateLimitExceeded`) is rethrown by `projectSlotPlaceholder(..., throwOnRateLimit: true)` so the job releases itself back to the queue for 30s instead of silently dropping slots.
- Only today onward is projected; past dates are never shown on the sub-calendar.

### Deferred Notification Hooks
Domain events (`AppointmentBooked`, `AppointmentRescheduled`, `AppointmentCancelled`) are emitted upon state changes. Klaviyo SMS listener integration is deferred to Phase 2, keeping the core 2-way synchronization build lean and isolated.

### Idempotent Calendar Provisioning
An Artisan command (`calendar:setup`) automates initialization:
1. Validates Google OAuth credentials from `google_tokens`.
2. Locates or creates the `Stonebridge - Available Slots` secondary calendar in `Europe/London` timezone.
3. Subscribes Google push webhook watch channels (`events.watch`) on both the Primary Calendar and the Available Slots Sub-Calendar.
4. Backfills existing unbooked Time Slots as visual `🟢 Available` placeholders.

### Token Revocation Buffer & Auto-Replay
If Google OAuth credentials become invalid (e.g., password change or grant revocation):
1. Inbound Shopify orders remain buffered in `shopify_webhook_events` (status: `received`).
2. An urgent administrator alert is dispatched requiring re-authentication at `/admin/google-calendar/auth`.
3. Upon successful re-authentication, the pending inbox queue automatically drains and synchronizes all buffered meetings without data loss.

### Slot Placeholder Event
A temporary Google Calendar event on the Available Slots Sub-Calendar representing an unbooked Time Slot. Contains private metadata (`slot_id`) linking it to the database row. When booked, it is converted into a confirmed Scheduled Meeting.

### Watch Channel
A long-lived Google Calendar webhook subscription (`events.watch`) through which Google sends real-time push notifications to Laravel whenever events are created, updated, or deleted.

### Transactional Webhook Inbox
An append-only database table (`shopify_webhook_events` / `google_webhook_events`) that records raw inbound webhook pings immediately, responds 200 OK within 50ms, and offloads heavy synchronization work to asynchronous background queues.

### Multi-Slot Block
When an appointment booked by Scott spans multiple 30-minute intervals (e.g. 1 hour or 3 hours), the start slot holds the primary Scheduled Meeting, and all subsequent overlapping Time Slots hold linked Scheduled Meeting records with `status = 'blocked_by_calendar'`. This prevents customer booking on Shopify without requiring database migrations.

### Extended Properties
Private metadata (`slot_id`, `date_id`, `managed_by`, `customer_name`) attached to Google Calendar events by Laravel, enabling deterministic mapping between Google Calendar events and local database records.

### Sequential Product Resolution
The deterministic hierarchy used by the webhook handler to identify a booking line item within a multi-item order:
1. Primary: `product_id` match against configured booking product IDs.
2. Fallback 1: Product `handle` match against configured handles.
3. Fallback 2: Item `sku` match against configured SKUs.
Once resolved, the item's own isolated line-item properties (`time_slot_id`, `availability_date`) are parsed, preventing cross-item property bleed.

### Soft Cancellation & Calendar Purge
When a booking is cancelled (via Admin, Shopify `orders/cancelled` webhook, or Google Calendar deletion):
1. `ScheduledMeeting.status` transitions to `cancelled` without dropping the database row.
2. The associated `TimeSlot` is freed and immediately made available again on the storefront.
3. The event is removed from Google Calendar via `events.delete` with `sendUpdates: 'all'`, ensuring attendees receive official cancellation notices.
4. The unbooked `Slot Placeholder Event` is restored on the Available Slots Sub-Calendar.
5. For a Multi-Slot Block, the linked `blocked_by_calendar` records (event ids `<eventId>_block_<slotId>`) are cancelled too and each slot's placeholder is restored.

### Deleted Placeholder Restoration
If Scott deletes an open `🟢 Available` placeholder from the Available Slots Sub-Calendar, Laravel puts it back (the slot stays open in the database and on the storefront):
1. Google reports the deletion without the event's `extendedProperties`, so the deleted event is fetched by id to read its `slot_id`.
2. The placeholder is re-projected only if the slot exists and has no `confirmed` or `blocked_by_calendar` meeting. Placeholders removed by Laravel itself (slot booked, converted, or deleted in Admin) are therefore never restored.
3. Deleting a *booked* meeting is a different path: see Soft Cancellation & Calendar Purge.

### Strict Revert on Collision
If an event is rescheduled via Google Calendar to a Time Slot already occupied by another customer booking:
1. The requested move is rejected to protect existing customer bookings.
2. Laravel automatically patches Google Calendar to revert (snap-back) the event to its original valid time.
3. An administrative alert email is dispatched to Scott explaining the collision.

### Watch Channel Renewal & Safety Net Polling
1. Watch subscriptions are automatically renewed via a daily scheduled command (`calendar:renew-watch`) before their 7-day TTL expires.
2. Subscription state (`channel_id`, `resource_id`, `expiration`, `sync_token`) is persisted in the existing `configurations` table without new database migrations.
3. A lightweight periodic delta-sync command (`calendar:sync-delta`) runs every 30 minutes via the `syncToken` incremental sync protocol as a safety net against transient Google webhook delivery outages.
4. `events.list` is paginated (250 events per page). `ProcessGoogleCalendarSyncJob::listAllEvents()` follows every `nextPageToken`, because Google only returns `nextSyncToken` on the last page; reading only the first page leaves the token unsaved and hides every event beyond the first 250 (the sub-calendar holds thousands of placeholders).
5. A Google rate-limit error while listing events is rethrown so the queue retries with backoff (`60s`, `180s`) instead of discarding that push.

### Concurrency & First-Committed Slot Locking
1. Time Slot bookings acquire pessimistic database row locks (`lockForUpdate()`) inside atomic database transactions.
2. If concurrent requests compete for the same Time Slot, the first committed request claims the slot.
3. The trailing request is safely captured with `status = 'needs_reschedule'`, creating no duplicate Google Calendar event and dispatching an immediate administrative alert for manual slot reallocation.
