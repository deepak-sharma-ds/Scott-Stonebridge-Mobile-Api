# Symmetrical Google SMTP Delivery Proof, Smart Open Tracking, and Audit Architecture

Status: accepted

## Context
Personalized email readings and VIP campaign emails sent from `team@scottstonebridge.com` via Google Workspace SMTP (`smtp.gmail.com:587`) require verifiable proof of delivery and recipient engagement to defend against customer chargebacks, bank disputes (e.g. "order never received"), and compliance audits.

Google Workspace does not natively track email opens or post-delivery client engagement for external recipients (Outlook, Yahoo, Apple Mail, personal Gmail). Conversely, open tracking pixels alone are vulnerable to false negatives (image blocking) and false positives (Apple Mail Privacy Protection pre-fetching), making them legally weak on their own.

We needed a unified, cross-domain architecture for both Email Reading Automation and Campaign Email Automation that captures legally binding server-to-server delivery proof alongside high-fidelity engagement telemetry without adding third-party vendor lock-in or degrading email deliverability.

## Decision
1. **Symmetrical Dual-Domain Tracking directly on delivery models:**
   - Both `email_reading_deliveries` and `campaign_deliveries` store: `message_id`, `smtp_response`, `send_history`, `tracking_token`, `opened_at`, `last_opened_at`, `open_count`, `opened_client_type`, `opened_ip`, and `opened_user_agent`.
   - Avoids extra join overhead and centralizes all audit data on the unit-of-work delivery record.
2. **Server-to-Server Delivery Proof via Global `MessageSent` Listener:**
   - Mailables attach metadata headers (`X-Delivery-Type`, `X-Delivery-Id`).
   - A dedicated listener (`CaptureSentEmailMetadata`) intercepts Laravel 11's `Illuminate\Mail\Events\MessageSent` event upon successful transport dispatch.
   - Extracts the RFC `Message-ID` (`$sentMessage->getMessageId()`) and the raw Google SMTP handshake dialog (`$sentMessage->getDebug()`, containing Google's `250 2.0.0 OK`).
   - Stores these synchronously on the delivery record as primary legal fulfillment proof.
3. **Smart Proxy Classification (`Direct Open` vs. `Proxy Open`):**
   - An invisible 1x1 transparent binary GIF (`/track/email/{token}`) is embedded at the footer of email templates.
   - The controller inspects the incoming `User-Agent`:
     - Requests from privacy proxies (Apple Mail Privacy Protection, Google Image Proxy) are recorded with `opened_client_type = 'proxy'`.
     - Direct client fetches are recorded with `opened_client_type = 'direct'`.
   - Proxy requests are never discarded (ensuring Gmail users are accurately tracked), but are tagged so support staff understand automated pre-fetch behavior.
   - Responses return aggressive `Cache-Control: no-cache, no-store, must-revalidate` headers.
4. **Persistent Tracking Token + Versioned Send History on Resends:**
   - When an administrator resends an email, the delivery preserves its original `tracking_token` so opening either email copy records engagement.
   - Previous send timestamps, Message-IDs, and SMTP responses are archived in a JSON `send_history` array, preserving proof of timely initial fulfillment.
5. **Open Tracking Only for V1 (Clean URLs):**
   - Links inside emails remain clean, direct destination URLs to protect domain reputation and avoid phishing/spam heuristic penalties. Link click tracking is deferred to V2.
6. **Admin Dashboard Separation of Fulfillment vs. Engagement:**
   - Delivery `Status` remains the immutable fulfillment state (`Sent`, `Failed`, `Cancelled`).
   - Engagement is displayed as a distinct badge: `Opened (Direct)` [Green], `Opened (Proxy)` [Blue], or `Unopened` [Gray].
   - Filter controls on the admin deliveries index allow filtering by engagement.
   - A dedicated "Delivery & Legal Audit Trail" card on the show page presents the SMTP `250 OK` status, Message-ID, and full send history.
7. **Explicit Exemption for Admin Test Sends:**
   - Admin preview test emails ("Send Test to Me") omit the tracking pixel and lack delivery tracking headers. The `MessageSent` listener ignores them, ensuring test emails never pollute customer delivery audit logs.
8. **Smart 5-Second Debouncing and Route Throttling:**
   - The `/track/email/{token}` route is protected with `throttle:60,1`.
   - Repeated requests within a 5-second cooldown window return the 1x1 GIF immediately without incrementing `open_count` or performing database updates, preventing artificial open count inflation from scrolling or multi-part client rendering.
9. **Clean Backfill for Pre-Launch Deliveries:**
   - Because both modules are pre-production with local/staging test data, the migration backfills clean UUID `tracking_token` values across all rows so that every delivery is tracked from production launch.
10. **Graceful Transport Fallback for Local/CI Testing:**
   - When running automated test suites under `MAIL_MAILER=array` or `log`, the listener captures the generated Message-ID and records a fallback transport string if `$sentMessage->getDebug()` is empty, guaranteeing that all PHPUnit tests pass offline without throwing null exceptions.


## Considered Options
- **Third-party package (`jdavidbakr/mail-tracker`):** rejected — creates a redundant global `sent_emails` table, does not capture Symfony Mailer's raw `250 OK` SMTP handshake dialog, and intercepts all application emails indiscriminately.
- **Inline send capture inside job handle methods:** rejected — requires duplicated code across reading and campaign jobs, and fails to capture synchronous admin test sends or resends.
- **Blocking or filtering out proxy opens:** rejected — Gmail webmail strictly routes images through `GoogleImageProxy`; discarding proxy fetches would falsely mark all Gmail users as unopened.
- **Wrapping links with redirect click tracking in V1:** rejected — redirect tracking introduces spam-filter penalties and redirect latency; open tracking and SMTP handshakes fully satisfy all legal dispute requirements.

## Consequences
- Every reading and campaign email sent through Google Workspace has immediate, verifiable proof of acceptance by the recipient's mail exchange server.
- Chargeback disputes on Stripe, Shopify, or PayPal can be defended instantly using stored RFC Message-IDs and Google SMTP `250 OK` timestamps.
- Customer support gains accurate visibility into whether emails are opened directly or cached via privacy proxies.
- Zero external package dependencies are introduced.
