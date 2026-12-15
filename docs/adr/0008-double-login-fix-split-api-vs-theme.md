
# Double-login fix is split: API-side token support now, theme-side sourcing deferred

Context: a customer already logged into the storefront is asked to log in again inside the chat widget, because `ChatSessionContext.customerAccessToken` is never populated from the storefront's known identity — the widget only ever sends a cosmetic `logged_in` flag, never a usable Shopify Customer Account access token, so `ToolExecutor` always falls through to the OAuth popup on a new chat session. Whether the storefront theme (a separate codebase from this API) can actually obtain and hand over a live customer access token to the widget was unconfirmed at the time of this decision.

Decision: this repo implements only the API-side half of the fix — accept an optional customer access token in the chat-start/message payload and, when present, seed `ChatSessionContext.customerAccessToken` with it, skipping the OAuth popup for that turn. Sourcing and sending that token from the storefront theme is explicitly **out of scope** here and tracked as a separate, external dependency.

Why record this: without this note, the API-side change alone will look like "the double-login bug is fixed" in this repo's history, while the bug persists in production until the theme is also updated. This ADR exists so that gap isn't silently assumed closed.
