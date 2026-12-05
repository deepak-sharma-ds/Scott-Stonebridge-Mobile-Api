# Always-On Discovery Carousel and Queue-Aligned Admin Knowledge Sync

## Context
1. **Missing Interactive Product Cards on General Guidance**: When customers asked general discovery questions (e.g. *"what readings do you offer, and which one is right for me?"*), the assistant generated a text-only explanation of reading categories without invoking `search_catalog`, leaving the user with zero clickable or swipeable product cards in the UI.
2. **Disconnected Knowledge Sync Queue Default**: `config('sales.queue.connection')` defaulted to `'redis'`. In production and local environments configured with `QUEUE_CONNECTION=database`, knowledge sync jobs (`SyncStoreKnowledgeJob`, `SummariseKnowledgeItemJob`) dispatched to a non-existent Redis queue, preventing store pages, blog articles, and policies from being ingested and embedded into `store_knowledge`.

## Decision
1. **Mandatory Always-On Discovery Carousel**:
   - In `resources/views/ai/prompts/system.blade.php`, explicitly mandate that for any reading discovery, recommendation, or category inquiry (e.g. "what readings do you offer?", "which reading is right for me?", "tell me about heaven readings"), the AI **must call `search_catalog`** in the same turn.
   - Enforce clean inline emoji styling (`✨ **Heading:**`) preventing orphan/floating emoji line breaks.
2. **Queue Driver Alignment & Synchronous Admin Sync**:
   - Update `config/sales.php` so `queue.connection` defaults to `env('QUEUE_CONNECTION', 'database')` instead of hardcoded `'redis'`.
   - Operators can execute `php artisan knowledge:sync {shop} --now` to pull, summarize (gpt-4.1-mini), and embed (text-embedding-3-small) all Shopify Pages, Articles, and Policies synchronously.
   - Disable automatic daily background cron sync per merchant decision (manual admin sync only).

## Consequences
- Every reading discovery and advice conversation is immediately accompanied by the interactive, animated product cards in the storefront carousel.
- Operators can reliably sync and embed store knowledge on any host using `php artisan knowledge:sync {shop} --now` without requiring Redis infrastructure.
