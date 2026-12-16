# AI Chatbot & Sales Agent — Documentation Index

## Summary

This system is a Shopify-integrated AI backend built on Laravel 11, OpenAI GPT-4.1-mini, Redis queues, and the Shopify Storefront/Admin GraphQL APIs. Phase 1 delivers a fully-featured conversational chatbot: session management, hybrid regex + OpenAI intent detection, Blade-driven system-prompt assembly, streamed OpenAI completions over SSE, human-escalation, and analytics. Phase 2 extends that foundation into a proactive sales agent with trigger-based welcome messages, lead capture and abandon-recovery emails, an upsell/cross-sell engine, store-knowledge sync from Shopify, conversion-event tracking, and multi-locale support — all running asynchronously via dedicated job queues.

---

## Documentation Files

| File | Description |
|---|---|
| `architecture.md` | System architecture, data flow, service map |
| `phase-1-chatbot.md` | Phase 1: core chatbot implementation |
| `phase-2-sales-agent.md` | Phase 2: sales agent phases A–F |
| `api-reference.md` | Full REST API endpoint reference |
| `configuration.md` | All config keys and environment variables |
| `queue-setup.md` | Job queue configuration and worker setup |
| `deployment-dev.md` | Development server setup guide |
| `deployment-production.md` | Production deployment guide |
| `testing.md` | Running and writing tests |
| `troubleshooting.md` | Common issues and fixes |

---

## Quick Start

**First time? Start here:**

1. **[Development setup](deployment-dev.md)** — get the app running locally, configure environment variables, seed the database, and start queue workers.
2. **[API reference](api-reference.md)** — explore every endpoint with request/response examples before integrating the mobile client.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Language | PHP 8.5 |
| Framework | Laravel 11 |
| AI model (chat/intent) | OpenAI `gpt-4.1-mini` |
| AI model (knowledge summary) | OpenAI `gpt-4.1` |
| Shopify product/cart data | Shopify Storefront GraphQL API |
| Shopify admin data (orders, blogs) | Shopify Admin GraphQL API |
| Queue & cache backend | Redis |
| Primary database | MySQL |
