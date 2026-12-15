# Global AI Chatbot Assistant — Laravel Implementation Plan

**The same Basic → Intermediate → Advanced roadmap, mapped onto a modern, secure Laravel stack using first-party AI SDKs.**

> Prepared for: Team Lead & Client Review
> Stack focus: **Laravel 13 (PHP 8.3+)** with the official **Laravel AI SDK**, **Prism**, **pgvector**, **Reverb**, **Horizon**, and **Sanctum**.

---

## 1. Executive Summary

This is the Laravel-native version of our phased chatbot plan. The structure is identical — three shippable tiers — but every component maps to a concrete, current, well-supported Laravel package. We deliberately favor **first-party and battle-tested tools** so the platform stays secure, maintainable, and easy to hire for.

| Tier | What you get | Timeline | Core Laravel pieces |
|------|-------------|----------|---------------------|
| **Basic** | Knowledge-grounded web chat, streaming, grounded in your content | 4–6 weeks | Laravel AI SDK, pgvector, Reverb, Sanctum |
| **Intermediate** | Multilingual, multi-channel, action-taking + human handoff | 8–12 weeks | AI SDK Tools, Horizon, Pennant, webhook controllers |
| **Advanced** | Autonomous agents, memory, governance, eval & analytics | 16–24 weeks | AI SDK Agents, MCP, Pulse, policies/RBAC, Langfuse |

**Why Laravel-native matters:** the official Laravel AI SDK gives us Agent classes, conversation persistence, streaming, RAG, tools, and queue integration out of the box — so we build features, not plumbing.

---

## 2. The Modern, Secure Laravel AI Stack

| Concern | Tool | Why |
|---------|------|-----|
| **AI orchestration** | **Laravel AI SDK** (`laravel/ai`) | First-party; Agent classes, RAG, tools, streaming, testing, queueing |
| **LLM provider layer** | **Prism** (under the SDK) | Unified driver for Anthropic, OpenAI, Gemini, Mistral, Groq, Ollama |
| **Embeddings & vector search** | **PostgreSQL + pgvector** | Required by the AI SDK for vector stores / RAG |
| **Async LLM jobs** | **Laravel Horizon** (Redis queues) | Heavy calls run via `queue()`, not in the request cycle |
| **Real-time streaming** | **Laravel Reverb** + Echo | Token-by-token streaming to the browser over WebSockets |
| **Auth & API security** | **Laravel Sanctum** (or Passport) | SPA/token auth, scoped abilities |
| **Authorization / RBAC** | **Policies & Gates** (+ spatie/laravel-permission) | Per-role, per-tool access control |
| **Observability** | **Laravel Pulse** + **Langfuse** (axyr/laravel-langfuse) | App health + full LLM tracing & token/cost tracking |
| **Feature flags** | **Laravel Pennant** | Roll out languages/channels/models per market safely |
| **Agent tooling protocol** | **MCP** (Model Context Protocol) | Standardized, scoped tools for agents |
| **Dev quality** | **Laravel Boost** | Sharper AI-assisted Laravel code in the editor |
| **Testing** | **Pest** + AI SDK fakes | Fake LLM responses, assert tool calls, no live API in CI |
| **Frontend** | **Livewire / Volt** or **Inertia (React/Vue)** | Embeddable widget; Blade for drop-in script |

> Local/offline option: the SDK supports **Ollama** for self-hosted models, and **OpenRouter** for multi-provider access through one key — useful for data-sensitive or cost-sensitive deployments.

---

## 3. Phased Approach at a Glance

```mermaid
graph TD
    subgraph BASIC[" BASIC  •  Weeks 1-6 "]
        B1[Livewire chat widget]
        B2[AI SDK RAG over your docs]
        B3[pgvector store]
        B4[Reverb streaming]
    end
    subgraph INTER[" INTERMEDIATE  •  Weeks 7-18 "]
        I1[Multilingual]
        I2[WhatsApp / Slack channels]
        I3[AI SDK Tools to Eloquent]
        I4[Human handoff console]
    end
    subgraph ADV[" ADVANCED  •  Weeks 19-42 "]
        A1[Agentic workflows + MCP]
        A2[Memory & personalization]
        A3[RBAC, audit, data residency]
        A4[Eval, Pulse, Langfuse BI]
    end
    BASIC --> INTER --> ADV
    style BASIC fill:#dbeafe
    style INTER fill:#ede9fe
    style ADV fill:#fce7f3
```

---

## 4. Reference Architecture (Target State, Laravel)

```mermaid
graph TB
    subgraph Channels["Channels"]
        WEB[Livewire/Inertia Widget]
        WA[WhatsApp Webhook]
        SLACK[Slack / Teams]
    end

    subgraph App["Laravel Application"]
        RL[Rate Limiter + Sanctum Auth]
        CTRL[Chat Controller / Livewire]
        AGENT[AI SDK Agent]
        GUARD[Guardrails + PII Redaction]
        TOOLS[AI SDK Tools / MCP]
        QUEUE[Horizon Queue Jobs]
    end

    subgraph AI["AI & Data"]
        PRISM[Prism Provider Driver]
        LLM[Claude / GPT / Gemini / Ollama]
        PG[(PostgreSQL + pgvector)]
        KB[Knowledge / Docs]
    end

    subgraph Systems["Your Systems"]
        ELOQUENT[(Eloquent Models)]
        EXT[(External APIs / CRM)]
    end

    subgraph Ops["Ops & Governance"]
        REVERB[Reverb Streaming]
        PULSE[Laravel Pulse]
        LF[Langfuse Tracing]
        HANDOFF[Human Handoff]
        AUDIT[Audit Logs]
    end

    WEB & WA & SLACK --> RL --> CTRL --> AGENT
    AGENT --> GUARD --> PRISM --> LLM
    AGENT --> TOOLS --> ELOQUENT & EXT
    AGENT --> PG
    PG --- KB
    AGENT --> QUEUE
    AGENT --> REVERB --> WEB
    AGENT --> HANDOFF
    AGENT --> LF
    CTRL --> PULSE
    AGENT --> AUDIT
    style AGENT fill:#4f46e5,color:#fff
    style LLM fill:#db2777,color:#fff
```

### How a single message flows through Laravel

```mermaid
sequenceDiagram
    participant U as User
    participant L as Livewire Widget
    participant C as Controller
    participant A as AI SDK Agent
    participant V as pgvector
    participant M as LLM (Prism)
    participant R as Reverb

    U->>L: Sends question
    L->>C: HTTP (Sanctum auth)
    C->>A: Dispatch to Agent
    A->>V: Retrieve relevant chunks (RAG)
    V-->>A: Top-k context
    A->>M: Prompt + context + tools
    M-->>A: Streamed tokens
    A->>R: Broadcast tokens
    R-->>U: Live streaming reply
```

---

## 5. BASIC Level — Prove the Value (Laravel)

> **Goal:** A trustworthy, streaming Q&A assistant on your site, grounded in your own content, built entirely with first-party Laravel tools.

### Scope & Features
- **Livewire/Volt chat widget** (or Blade embed script) matching your brand.
- **RAG via the Laravel AI SDK**: documents ingested, embedded, and stored in **pgvector**; answers grounded in *your* content.
- **Streaming responses** through **Laravel Reverb** for a fast, live-typing feel.
- **Guardrails**: system-prompt scoping + **structured output validation** so replies stay on-topic and well-formed.
- **Sanctum-secured API** with **rate limiting** to prevent abuse.
- **Source citations** and **feedback capture** (👍/👎) stored in the database.
- **Pest tests** using AI SDK **response fakes** — no live API calls in CI.

### Build Outline
| Week | Milestone |
|------|-----------|
| 1 | Discovery, content audit, Laravel 13 + pgvector setup |
| 2 | Ingestion + embeddings pipeline (AI SDK), vector store |
| 3 | Agent + RAG + guardrails + citations |
| 4 | Livewire widget + Reverb streaming + Sanctum + rate limits |
| 5–6 | Pest test suite, Pulse monitoring, UAT, soft launch |

### KPIs
- Answer rate, deflection rate, CSAT (👍 ratio), top-20 FAQ containment, p95 response latency.

---

## 6. INTERMEDIATE Level — Scale Across Markets (Laravel)

> **Goal:** Global reach and real usefulness — many languages, many channels, and the ability to *act* on your systems via Eloquent and external APIs.

### New Capabilities (on top of Basic)
- **Multilingual**: auto-detect language and respond natively (structured-output controlled).
- **Multi-channel**: one Agent serving **Web + WhatsApp + Slack/Teams** through dedicated **webhook controllers** — a single brain, many front doors.
- **Actions / Tools**: **AI SDK Tools** that call your **Eloquent models and services** — check order status, create tickets, book appointments — with authorization checks per tool.
- **Async processing**: heavy or multi-step calls run on **Horizon** queues via `queue()` so requests stay snappy.
- **Human handoff**: a **Reverb-powered live agent console** with full conversation context.
- **Feature flags** with **Pennant**: roll out a language or channel to one market first.
- **LLM tracing** with **Langfuse**: per-conversation traces, token usage, and cost.

### Architecture (Intermediate)

```mermaid
graph TB
    subgraph CH[Channels]
        W[Web Widget]
        WA[WhatsApp Webhook]
        SL[Slack/Teams]
    end
    W & WA & SL --> AUTH[Sanctum + Rate Limit]
    AUTH --> LD[Language Detection]
    LD --> AG[AI SDK Agent + Guardrails]
    AG --> TOOLS[AI SDK Tools]
    TOOLS --> ELO[(Eloquent Models)]
    TOOLS --> API[(CRM / Booking APIs)]
    AG --> HZ[Horizon Queues]
    AG --> HH[Reverb Handoff Console]
    AG --> LF[Langfuse Traces]
    PEN[Pennant Flags] -.controls.-> AG
    style AG fill:#7c3aed,color:#fff
```

### Build Outline (after Basic)
| Phase | Weeks | Focus |
|-------|-------|-------|
| Multilingual | 1–3 | Detection, locale prompts, per-language tests |
| Channels | 3–6 | WhatsApp/Slack webhook controllers + verification |
| Tools/Actions | 5–9 | AI SDK Tools → Eloquent/services, authorization |
| Handoff + Tracing | 9–12 | Reverb console, Langfuse, Pennant rollout |

### KPIs
- Per-language accuracy, channel adoption, action completion rate, handoff context retention, cost per resolved conversation.

---

## 7. ADVANCED Level — Autonomous & Enterprise-Grade (Laravel)

> **Goal:** A self-improving, personalized, governed agent that automates multi-step work and runs safely at global scale.

### New Capabilities (on top of Intermediate)
- **Agentic multi-step workflows**: AI SDK **Agents** chaining tools (e.g., refund → verify order → check policy → process → notify), with scoped **MCP** servers to avoid tool/context bloat.
- **Personalization & long-term memory**: AI SDK **conversation persistence** + a per-user memory store (consent-gated) for tailored responses across sessions.
- **Proactive assistance**: scheduled jobs / notifications for reminders and updates.
- **Enterprise governance**: **RBAC** via Policies/Gates (+ spatie/laravel-permission), **audit logs**, **PII redaction**, **encryption at rest**, and **data-residency** via region-pinned databases. Built on Laravel's native CSRF/encryption foundations.
- **Quality eval & self-improvement**: automated **Pest-based eval suite**, **A/B testing via Pennant**, and **Langfuse/Inspector** analytics feeding tuning.
- **Advanced analytics / BI**: **Laravel Pulse** dashboards + custom ROI reporting.
- **Voice (optional)**: audio transcription through the AI SDK for phone/voice channels.

### Architecture (Advanced — full state)

```mermaid
graph TB
    U[Global Users] --> OM[Omnichannel + Sanctum + Rate Limits]
    OM --> RES[Data Residency Router]
    RES --> AG[AI SDK Agent Orchestrator]
    AG --> MEM[(Conversation + User Memory)]
    AG --> GUARD[Guardrails + PII Redaction]
    GUARD --> PRISM[Prism]
    PRISM --> LLM[LLM Providers]
    AG --> PLAN[Multi-step Planner]
    PLAN --> MCP[MCP Tool Servers]
    MCP --> SYS[(CRM / ERP / Billing)]
    AG --> HZ[Horizon Workers]
    AG --> AUDIT[Audit Logs]
    AG --> LF[Langfuse]
    LF --> EVAL[Eval + A/B via Pennant]
    EVAL -->|continuous improvement| AG
    AG --> PULSE[Pulse + BI Dashboards]
    style AG fill:#db2777,color:#fff
    style LLM fill:#4f46e5,color:#fff
```

### Self-Improvement Loop (Laravel)

```mermaid
graph LR
    C[Conversations] --> LF[Langfuse traces]
    LF --> E[Pest eval suite]
    E --> G[Identify gaps]
    G --> T[Tune prompts / update KB / swap model via Prism]
    T --> AB[A/B test with Pennant]
    AB --> C
    style LF fill:#16a34a,color:#fff
```

### Build Outline (after Intermediate)
| Phase | Weeks | Focus |
|-------|-------|-------|
| Agentic workflows | 1–6 | Multi-step Agents, MCP tool servers, safety |
| Memory & personalization | 5–10 | Persistence, per-user memory, consent |
| Governance & compliance | 9–16 | RBAC, audit, PII redaction, residency |
| Eval & optimization | 14–22 | Eval suite, A/B, Pulse + Langfuse BI |
| Hardening & rollout | 20–24 | Horizon scaling, security, multi-region |

### KPIs
- End-to-end automation rate, personalization lift, compliance/audit pass rate, eval-score trend, total ROI.

---

## 8. Feature Comparison Across Tiers

| Capability | Basic | Intermediate | Advanced |
|-----------|:-----:|:------------:|:--------:|
| RAG over your content (pgvector) | ✅ | ✅ | ✅ |
| Streaming replies (Reverb) | ✅ | ✅ | ✅ |
| Guardrails + structured output | ✅ | ✅ | ✅ |
| Sanctum auth + rate limiting | ✅ | ✅ | ✅ |
| Multilingual | — | ✅ | ✅ |
| Multi-channel (WhatsApp/Slack) | — | ✅ | ✅ |
| AI SDK Tools → Eloquent/APIs | — | ✅ | ✅ |
| Human handoff console | — | ✅ | ✅ |
| Horizon async jobs | — | ✅ | ✅ |
| Agentic multi-step workflows + MCP | — | — | ✅ |
| Long-term memory & personalization | — | — | ✅ |
| RBAC, audit, PII redaction, residency | Basic | Partial | ✅ Full |
| Eval suite + A/B (Pennant) | — | — | ✅ |
| Pulse + Langfuse BI | Basic | Standard | ✅ Advanced |
| Voice / transcription (optional) | — | — | ✅ |

---

## 9. End-to-End Roadmap

```mermaid
gantt
    title Global AI Chatbot (Laravel) — Delivery Roadmap
    dateFormat  YYYY-MM-DD
    axisFormat  %b

    section Basic
    Discovery & Laravel/pgvector setup :b1, 2026-01-05, 1w
    Ingestion + RAG + Agent            :b2, after b1, 2w
    Widget + Reverb + Sanctum          :b3, after b2, 1w
    Pest tests, UAT, soft launch       :b4, after b3, 2w

    section Intermediate
    Multilingual                       :i1, after b4, 3w
    WhatsApp/Slack channels            :i2, after b4, 3w
    AI SDK Tools + Eloquent            :i3, after i1, 4w
    Handoff + Langfuse + Pennant       :i4, after i3, 3w

    section Advanced
    Agentic workflows + MCP            :a1, after i4, 6w
    Memory & personalization           :a2, after i4, 5w
    RBAC, audit, residency             :a3, after a1, 7w
    Eval, Pulse BI, rollout            :a4, after a3, 6w
```

*Dates illustrative; confirmed at kickoff.*

---

## 10. Security & Compliance Built-In

```mermaid
graph LR
    A[Sanctum / Passport auth] --> B[Policies & Gates RBAC]
    B --> C[Rate limiting + throttling]
    C --> D[PII redaction before LLM]
    D --> E[Encryption at rest + audit logs]
    E --> F[Data residency per region]
    style D fill:#db2777,color:#fff
    style F fill:#16a34a,color:#fff
```

- Secrets in `.env` / secret manager, never in code.
- Tool calls are authorized per role — the LLM can't reach data the user can't.
- All AI interactions traced (Langfuse) and audited.
- Self-hostable models (Ollama) available where data cannot leave the perimeter.

---

## 11. Cost Drivers

```mermaid
pie showData
    title Typical cost distribution (Advanced tier)
    "Engineering & delivery" : 55
    "LLM / API usage" : 20
    "Infrastructure (DB, Redis, Reverb)" : 12
    "Tooling (Langfuse, monitoring)" : 8
    "Compliance & security" : 5
```

**Laravel-specific cost levers:** route simple intents to cheaper/local models via **Prism**; cache embeddings and frequent answers; run heavy work on **Horizon** to control concurrency; cap usage with **rate limiters** and **Pennant** flags.

---

## 12. Risks & Mitigations

| Risk | Mitigation (Laravel) |
|------|----------------------|
| Hallucinations | RAG grounding + citations + structured output validation + eval suite |
| API cost spikes | Model routing via Prism, caching, Horizon concurrency caps, rate limits |
| Data privacy / residency | PII redaction, region-pinned DBs, Ollama for on-prem, audit logs |
| Long requests blocking app | Offload to Horizon queues; stream via Reverb |
| Risky rollouts | Pennant feature flags + A/B before full release |
| Scope creep | Tiered delivery — each tier is a clean, shippable boundary |
| SDK maturity (newer package) | Pin versions, lean on Prism where stable, comprehensive Pest coverage |

---

## 13. Why This Stack Wins

```mermaid
graph LR
    A[First-party Laravel AI SDK] --> B[Less plumbing, more features]
    B --> C[Secure, testable, hire-able]
    C --> D[Ship Basic fast, scale with data]
    style A fill:#dbeafe
    style D fill:#16a34a,color:#fff
```

- **First-party & current** — the official AI SDK + Prism means long-term support and a familiar Laravel feel.
- **Secure by default** — Sanctum, policies, rate limiting, encryption, and audit are framework-native.
- **Provider-flexible** — switch between Claude, GPT, Gemini, or local Ollama by changing one config value.
- **Phased & low-risk** — every tier is a working product; analytics justify the next step.

---

## 14. Next Steps

1. Confirm **Laravel 13 + PHP 8.3+** environment and a **PostgreSQL + pgvector** instance.
2. Agree **success metrics** for a 90-day Basic pilot.
3. Content & systems audit (docs to ingest, Eloquent models/APIs to expose later).
4. Approve **Basic** as a fixed-scope pilot; kickoff workshop.
5. **Review gate** on Basic results before committing to Intermediate.

---

## References

- Laravel AI SDK — official docs: https://laravel.com/docs/ai-sdk
- Laravel AI SDK / Boost / MCP overview: https://laravel.com/blog/laravel-ai-sdk-boost-or-mcp-which-tool-do-you-need
- Prism (LLM provider layer): https://prismphp.com/ • https://github.com/prism-php/prism
- Neuron AI (alternative agent framework): https://github.com/neuron-core/neuron-ai
- Langfuse for Laravel (LLM observability): https://github.com/axyr/laravel-langfuse

*Prepared as a discussion document. Timelines, costs, and package versions are indicative and finalized at kickoff.*