# Dynamic Shipping Profiles and Adaptive Order Delivery Calculation

## Context
1. **Missing Expected Delivery on Customer Orders**:
   `OrderTrackingDTO` previously relied exclusively on Shopify's native `fulfillments[0].estimatedDeliveryAt` field, which Shopify almost always leaves as `null`. Consequently, when customers asked *"Where is my order?"* or *"When will I get my delivery?"*, the chatbot could not state an expected delivery date, and the mobile order card left the delivery window blank.
2. **False Policy Fallback on Shipping Inquiries**:
   When customers asked general shipping questions (*"What shipping options do you have?"*, *"How fast do you deliver?"*), the chatbot had no dedicated shipping tool. It fell back to generic Storefront policy searching, where keyword matching on terms like *"shipping address"* mistakenly matched the **Privacy Policy**, yielding confusing answers like *"check the store's privacy policy"*.
3. **Obsolete Synced Policy Data**:
   The `store_knowledge` database contained obsolete synced drop-shipping text (*"takes 10 to 19 working days... due to pandemic"*), conflicting with real store delivery speeds.
4. **Avoidance of Static Hardcoded Rates**:
   Shipping options and rates must be fetched dynamically from Shopify so that future rate additions, price changes, or profile adjustments made by store administrators in Shopify Admin are immediately reflected without code deployments.

## Decision
1. **Dynamic Shipping Options Tool (`get_shipping_options`)**:
   - Introduce `get_shipping_options` in `ToolDefinitions` and `ToolExecutor`.
   - Queries Shopify's GraphQL Admin API `deliveryProfiles` in real time (cached with a 1-hour TTL).
   - Dynamically extracts active method definitions across all delivery profiles (e.g. Email Readings, Physical Store Goods, Global DSers), including method names, descriptions, zones, and live prices.
   - Emits a structured `shipping_options` SSE chunk to the frontend and provides structured tool feedback in `ToolResult::messageForAi`.
2. **Adaptive Expected Delivery Calculation**:
   - For order tracking queries (`get_order_status`, `get_most_recent_order_status`), calculate the expected delivery date dynamically using the order's `created_at` / `processed_at` timestamp and chosen shipping line title:
     - **24-Hour / Same-Day Detection**: If the shipping line title contains `"SAME DAY"`, `"24hr"`, or `"within 24 hours"`, target is `created_at + 24 hours` (e.g. `"Within 24 hours (by Thursday, 1 Oct at 2:00 PM)"`).
     - **Dynamic Day Range Extraction**: If the shipping title contains explicit day ranges (e.g. `"7 - 10 days"`, `"3 - 7 days"`), parse the digits and calculate the date window (e.g. `created_at + 7 days` to `created_at + 10 days`).
     - **Baseline Fallback**: If no specific timeframe digits are found (e.g. `"Free Shipping"`), apply standard 3–7 calendar days from order purchase.
     - **Status Awareness**: If the order is already `delivered`, display `"Delivered"`. If `cancelled`, omit delivery estimates.
   - Add `createdAt` to `OrderTrackingDTO` and populate `estimatedDelivery` with the human-readable range.
3. **Policy Domain Affinity**:
   - In `ToolExecutor::findPolicySection`, enforce strict policy domain filtering. Queries regarding shipping, delivery, postage, or dispatch are restricted to `shippingPolicy` and `get_shipping_options`, strictly preventing `privacyPolicy` or `termsOfService` from being matched or returned.
4. **Dual Delivery Disclosure**:
   - Both the structured `order_tracking` UI chunk and the AI conversational response disclose the order number, fulfillment status, order date, shipping method, expected delivery timeline, and line items.

## Consequences
- The chatbot dynamically fetches and communicates live Shopify shipping methods and prices with zero hardcoded rates.
- Orders dynamically show expected delivery dates calculated from their purchase date and chosen shipping speed.
- The Privacy Policy leak on shipping questions is completely eliminated.
