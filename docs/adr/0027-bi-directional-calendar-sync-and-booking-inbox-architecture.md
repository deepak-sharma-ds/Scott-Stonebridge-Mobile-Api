# Bi-Directional Google Calendar Sync and Transactional Booking Inbox Architecture

**Context**: The legacy appointment booking flow ran synchronously inside a Shopify webhook controller (`ShopifyController::handleAppointmentBookingWebhook`), creating timeouts, duplicate events, and line-item property bleed across multi-product carts. Cancellations only deleted database rows without purging Google Calendar events. Furthermore, Scott (admin) needs to view open availability and book/manage appointments directly from his Google Calendar mobile and desktop apps with full bi-directional synchronization back to Laravel.

**Decision**:
1. **Asynchronous Transactional Inbox**: Migrate Shopify booking webhooks (`orders/paid` and `orders/cancelled`) to the proven `WebhookInbox` pattern. Webhooks store raw events in `shopify_webhook_events` and return `200 OK` in < 50ms, delegating work to queued background handlers (`BookingOrderPaidHandler`, `BookingOrderCancelledHandler`).
2. **Sequential Product Resolution**: Replace loose line-item property loops with strict item-level isolation using a 3-tier matching hierarchy: Primary `product_id`, Fallback 1 `handle`, Fallback 2 `sku`. Line-item properties (`time_slot_id`, `availability_date`) are evaluated only on the resolved line item.
3. **Dedicated "Available Slots" Sub-Calendar & Primary Separation**: Provision a secondary Google Calendar (`Stonebridge - Available Slots`) populated with placeholder events (`🟢 Available`) representing unbooked `TimeSlot`s. Confirmed meetings live on Scott's Primary Calendar (`primary`) with full notification support; the sub-calendar stays 100% open capacity inventory.
4. **Dual-Entry Google Booking Workflow**: Scott books by either editing the green sub-calendar placeholder (which transitions to primary) OR creating an event directly on his primary calendar at slot time. Both paths claim the slot and remove the sub-calendar placeholder.
5. **Zero-Migration Multi-Slot Blocking**: For meetings spanning multiple 30-minute intervals (1 to 3 hours), the start slot receives the primary `ScheduledMeeting`, and subsequent intervals receive linked records with `status = 'blocked_by_calendar'`, preventing double-booking on Shopify without database migrations.
6. **Collision Protection (Strict Revert)**: If an event is dragged in Google Calendar onto an already-occupied slot, Laravel automatically reverts the event to its original time slot and alerts Scott.
7. **Watch Channel & Polling Safety Net**: Maintain a long-lived Google push webhook (`events.watch`) with daily automated renewal (`calendar:renew-watch`) and a 30-minute delta sync (`calendar:sync-delta`) using Google `syncToken` stored in `configurations`.
8. **Asynchronous Availability Projection**: Admin UI slot generation and deletion responses return in < 100ms. A queued job (`SyncSlotsToGoogleSubCalendarJob`) projects placeholders to Google Calendar in chunked batches.
9. **Fail-Safe Token Buffer & Idempotent Setup**: Token failures buffer webhooks in `shopify_webhook_events` without data loss until re-authenticated; a single Artisan command (`calendar:setup`) automates provisioning and repairs.

**Why**:
- Guarantees zero Shopify webhook timeouts or duplicate Google Calendar events.
- Gives Scott a native visual workflow in his Google Calendar app without requiring custom mobile apps.
- Eliminates ghost meetings on cancellation by syncing deletions to Google Calendar with `sendUpdates: 'all'`.
- Preserves all existing database schemas, table structures, and frontend API contracts.

**Addendum (Dec 2026 — production fixes)**:
- Delta sync now paginates `events.list` and saves `nextSyncToken` from the last page; before this, only the first 250 events were ever seen and Google bookings after that point never synced.
- Rate-limit errors (429 / 403 `rateLimitExceeded`) are rethrown by projection and delta sync so the queue retries instead of silently dropping work; projection pauses briefly between calls and splits multi-day ranges into one job per date.
- Deleting an open 🟢 placeholder in Google restores it (slot stays open); deleting a booked meeting cancels it and also releases its multi-slot blocks.
- Placeholder conversion notifies the guest (`sendUpdates: 'all'`) so they receive the 🔴 invitation and the stale 🟢 invitation is withdrawn.

**Considered and rejected**:
- *Direct Free-form Booking on Primary Calendar*: Rejected because Scott would have no visual indicator of open vs. closed slots in the Google Calendar app.
- *Database schema migrations (e.g. `is_blocked` flag)*: Rejected per explicit architectural rule to avoid altering existing tables for this feature.
- *Silent event deletion*: Rejected because paying customers must receive formal calendar cancellation notices when bookings are cancelled.
