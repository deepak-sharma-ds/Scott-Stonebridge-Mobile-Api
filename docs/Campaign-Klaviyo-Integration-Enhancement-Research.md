# Campaign Email × Klaviyo API — Integration Enhancement Research

Research date: 2026-07-21. All claims below are sourced from developers.klaviyo.com (cited inline) unless explicitly marked as a secondary source (help.klaviyo.com) or flagged as unconfirmed.

## Current State

Running a campaign today requires the same admin to perform two disconnected manual steps. First, in this Laravel app's admin, they create a `MarketingCampaign` row (a `campaign_key` slug plus `klaviyo_campaign_id` stored only as a free-text cross-reference string with no FK and no API read/write against it), link one or more Shopify products to it, trigger AI-generation of the follow-up email body (stored in `campaign_product_responses`, generated ahead of time via OpenAI), and generate a Shopify cart permalink per product (`https://{domain}/cart/{variant_id}:{qty}?properties={base64+urlencoded JSON containing "_campaign_key"}`) — the mechanism that later lets the `orders/paid` webhook attribute a sale back to the campaign and fire a separate post-purchase email via this app's own SMTP. Second, in Klaviyo's own UI, the admin manually builds and sends the actual outbound marketing email (audience, design, subject, send time) and manually copy-pastes the Laravel-generated permalink into that email. There is currently zero live Klaviyo API integration for this feature — `klaviyo_campaign_id` is never read or written via API.

## Viable Enhancement Options (ranked by effort vs. benefit)

### 1. Push the cart-permalink as a Klaviyo profile custom property, referenced via a merge tag (LOW effort, narrow but real benefit)

**What it removes:** only the manual copy-paste of the URL into the Klaviyo email body/button. Everything else in step 2 (audience/segment selection, email design, subject line, send timing, hitting send) still happens by a human inside Klaviyo, exactly as today.

**What it requires:** when this Laravel app generates the cart permalink for a given customer/campaign, it calls Klaviyo's Update Profile / Create or Update Profile endpoint (Profiles API) to set a custom property (e.g. `campaign_link`) on that customer's Klaviyo profile. The admin then inserts the merge tag once into the relevant email template block, and Klaviyo renders the value per-recipient at send time.

**Why this is the only "auto-inject URL" option that works inside a human-built *campaign* email:** Klaviyo's templating language exposes two personalization variables — `person` (profile data) and `event` (event data). Per developers.klaviyo.com's message-design docs, profile custom properties are read with `{{ person|lookup:'Custom Property Name' }}` syntax (example given: `{{ person|lookup:'Favorite Color' }}`) — https://developers.klaviyo.com/en/docs/django_message_design. Event-based tags use `{{ event|lookup:'property_name' }}`, but the docs are explicit that these "can only be used in flows triggered by that event" (help.klaviyo.com's personalization reference, https://help.klaviyo.com/hc/en-us/articles/4408802648731 — secondary source, corroborating the developers.klaviyo.com syntax page). That rules out pushing the link as an *event* property and reading it in a *campaign* email — campaigns have no single "triggering event" per recipient, so only the profile-property route works there.

**Risk to flag:** a profile custom property is a single mutable field per profile, not scoped per campaign. If the same customer is ever a candidate for two overlapping product campaigns, or the property gets overwritten before the relevant send goes out, the rendered link could be stale or wrong. Klaviyo's docs describe no campaign-scoped or versioned merge-field equivalent — this is an application-level risk to design around (e.g., only ever using this for single-campaign-at-a-time customers, or accepting the copy-paste step is still safer at higher campaign volume).

### 2. Fully automate campaign creation, content, and send via the Campaigns API (HIGH effort, but per docs, technically feasible)

**What it would require:** this is a real integration project, not a small addition:
- Create the HTML email template via the Templates API (`CODE` editor type accepts raw HTML directly) — confirmed at https://developers.klaviyo.com/en/reference/templates_api_overview.
- Create the campaign. The documented resource hierarchy is `campaign → campaign-audience (1..N) → campaign-message (1..N) → campaign-variation (1..N, one per channel)`, and the current (preview) revision of the overview describes creating this entire tree — audiences (with `included`/`excluded` list/segment IDs, at least one audience required), messages, and channel variations (subject, from_email, preview_text, `template_id`, etc.) — inline in a single `POST /api/campaigns` call. Source: https://developers.klaviyo.com/en/reference/campaigns_omni_api_overview. Note this overview page is explicitly versioned as revision `2026-04-15.pre` — a **pre-release/preview revision name**, so this atomic-create shape should not be assumed stable; the long-standing stable pattern is the separate, multi-call flow: `POST /api/campaigns` (https://developers.klaviyo.com/en/reference/create_campaign) → `POST /api/campaign-message-assign-template` to attach template content (https://developers.klaviyo.com/en/reference/assign_template_to_campaign_message, which explicitly states "if you do not add a template to your email campaign, you will not be able to schedule a campaign send job" — https://developers.klaviyo.com/en/reference/campaigns_api_overview) → `POST /api/campaign-send-jobs`.
- Trigger the send via `POST /api/campaign-send-jobs`, documented as triggering "a campaign to send asynchronously" (https://developers.klaviyo.com/en/reference/create_campaign_send_job). Nothing in the docs describes an approval gate — a successful call returns 202 and the send proceeds; you poll `Get Campaign Send Job` for status (`queued`/`processing`/`cancelled`/`complete`). In neither the stable nor preview docs is there any language suggesting the API only "queues for human approval" rather than actually sending.
- Content is never inline HTML in the campaign/variation object itself — variations reference a `template_id`, so a template must always be created/updated via the separate Templates API first.

**What it would actually remove vs. not remove:** it would remove the human's act of clicking through Klaviyo's UI to build and press send, but it does **not** remove the underlying decisions currently made by a human in that UI — audience/segment targeting, subject line, design/copy choices, and send timing. Those judgment calls would have to be re-implemented as rules or a new approval UI *inside this Laravel app*, which is a relocation of the manual step, not an elimination of it. Given this app already AI-generates the follow-up email body text, a comparable "who is the audience / what segment" decision engine and a from-scratch email-design pipeline would need to be built to make this option genuinely hands-off — a significant scope increase beyond what's described in the background.

### 3. Flows API triggered by a custom event (NOT RECOMMENDED for this use case)

**What Klaviyo's own docs say:** the Flows API overview explicitly frames flows as recurring/lifecycle automation — "A flow is a sequence of automated actions that is triggered when a person performs a specific action" — contrasted against campaigns, which the same docs describe as "one-time scheduled actions" (https://developers.klaviyo.com/en/reference/flows_api_overview). Metric-triggered flows can be launched off any event created via the Events API (`POST /api/events`, https://developers.klaviyo.com/en/reference/events_api_overview), so technically this app could emit a custom event and have a flow key off it. But three things make this a poor fit for "one admin runs one campaign for one product, right now":
  - Klaviyo's own docs actively discourage this pattern: "Klaviyo does not recommend pre-creation of flows in customer accounts" (https://developers.klaviyo.com/en/reference/flows_api_overview).
  - There is no ad-hoc "run this flow once against this audience snapshot" endpoint equivalent to Create Campaign Send Job — flows run continuously against anyone who trips the trigger metric going forward, they don't target a fixed audience picked at send time the way a campaign does.
  - Each new flow message still has its own independent draft/manual/live send status (per Update Flow Status, https://developers.klaviyo.com/en/reference/update_flow) that would need to be flipped live, and a brand-new flow (with a brand-new trigger metric and template) would be needed per product/campaign rather than reusing one artifact — worse ergonomics than campaigns for a one-off send, not better.
  - Event-based personalization tags (`{{ event|lookup:'...' }}`) *do* work naturally in this shape (the triggering event carries the campaign_link property, and the flow email reads it directly) — but this only pays off if the "one-off per-product-campaign" shape were abandoned in favor of a single standing "campaign purchase" flow, which is a different feature, not an enhancement of the one described.

### 4. Catalog API — checked, not relevant to the URL-injection problem

The Catalogs API syncs product data (price, image, stock status, etc.) into Klaviyo so email blocks — specifically the drag-and-drop product block — can pull live product data by product ID, usable in both flow and campaign emails (https://developers.klaviyo.com/en/reference/catalogs_api_overview). It exists to keep product *data* fresh in templates, not to carry an arbitrary attribution/tracking URL with encoded cart properties. It would not replace or simplify the permalink-injection mechanism discussed above; it's a parallel, unrelated mechanism for product imagery/pricing.

## Rate Limits / Plan Restrictions (risk flags)

- All Campaigns-API-relevant endpoints checked (Create Campaign, Assign Template to Campaign Message, Create Campaign Send Job) sit in the "M" rate-limit tier: burst 10/s, steady 150/m, and require the `campaigns:write` scope. Source: https://developers.klaviyo.com/en/reference/create_campaign, https://developers.klaviyo.com/en/reference/assign_template_to_campaign_message, https://developers.klaviyo.com/en/reference/create_campaign_send_job.
- General tier table (XS/S/M/L/XL) with burst/steady values per endpoint is documented at https://developers.klaviyo.com/en/docs/rate_limits_and_error_handling. Limits there are described as applied per-account/per-endpoint, not per pricing plan; OAuth apps get their own quota per installed instance, private-API-key integrations share one account-level quota.
- **Unconfirmed:** I could not find any developers.klaviyo.com page stating that Campaigns API access (or any endpoint used above) is gated to specific paid account tiers/plans. This should not be treated as "confirmed unrestricted" — it means the official docs I could locate simply don't address plan-gating one way or the other. Verify directly with Klaviyo (or a live API key against the account's own plan) before committing engineering effort to Option 2.
- Templates API has a hard cap: "Cloning and creating templates will fail if your account contains 1,000 or more templates" (https://developers.klaviyo.com/en/reference/templates_api_overview) — a real constraint if this feature generates one template per product/campaign at volume.

## Recommendation

The two-step process cannot be honestly collapsed into one step with the effort level implied by "enhancement" — Option 2 (full Campaigns API automation) is technically supported by Klaviyo's documented endpoints, but it does not remove the human decision-making currently happening in Klaviyo's UI, it only relocates it into this Laravel app, and it depends partly on an API surface (the atomic omni-channel create) that is currently documented under a `.pre` (preview) revision tag rather than the stable API.

The pragmatic next step is **Option 1**: push the cart-permalink to Klaviyo as a profile custom property via the Profiles API at the same point this app already generates the permalink, and have the admin add a single `{{ person|lookup:'campaign_link' }}` merge tag once into the reusable Klaviyo email template/block. This is a small, well-bounded change (one outbound API call added to existing permalink-generation code, one one-time template edit by the admin) that removes exactly the manual copy-paste step and its associated risk of pasting a stale or wrong URL — while being explicit that the admin still fully owns building, targeting, and sending the campaign inside Klaviyo's UI, unchanged. Before implementing, decide how to handle the profile-property-collision risk (concurrent overlapping campaigns targeting the same customer) called out above, since Klaviyo has no campaign-scoped merge-field equivalent to fall back on.

## Sources

- https://developers.klaviyo.com/en/reference/campaigns_api_overview
- https://developers.klaviyo.com/en/reference/campaigns_omni_api_overview
- https://developers.klaviyo.com/en/reference/create_campaign
- https://developers.klaviyo.com/en/reference/create_campaign_send_job
- https://developers.klaviyo.com/en/reference/assign_template_to_campaign_message
- https://developers.klaviyo.com/en/reference/templates_api_overview
- https://developers.klaviyo.com/en/reference/flows_api_overview
- https://developers.klaviyo.com/en/reference/update_flow
- https://developers.klaviyo.com/en/reference/events_api_overview
- https://developers.klaviyo.com/en/reference/profiles_api_overview
- https://developers.klaviyo.com/en/reference/catalogs_api_overview
- https://developers.klaviyo.com/en/docs/django_message_design
- https://developers.klaviyo.com/en/docs/rate_limits_and_error_handling
- https://help.klaviyo.com/hc/en-us/articles/4408802648731 (secondary/corroborating source — Klaviyo Help Center, not developers.klaviyo.com, cited only to confirm the event-vs-campaign personalization restriction alongside the primary developers.klaviyo.com templating doc)
