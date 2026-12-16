# Domain Docs

How the engineering skills should consume this repo's domain documentation when exploring the codebase.

## Before exploring, read these

- **`CONTEXT-MAP.md`** at the repo root — this repo is multi-context. It points at one `CONTEXT.md` per context. Read each one relevant to the topic.
- **`docs/adr/`** — system-wide ADRs. Read any that touch the area you're about to work in.

If any of these files don't exist for a given area, **proceed silently**. Don't flag their absence; don't suggest creating them upfront. The `/domain-modeling` skill (reached via `/grill-with-docs` and `/improve-codebase-architecture`) creates them lazily when terms or decisions actually get resolved.

## File structure (this repo's actual layout)

This app doesn't split code into per-context directories (`app/` is a single Laravel tree shared by every feature), so context docs live under `docs/domain/<context-slug>/` instead of alongside source:

```
/
├── CONTEXT-MAP.md
├── docs/
│   ├── adr/                                        ← system-wide decisions
│   └── domain/
│       ├── email-reading-automation/
│       │   └── CONTEXT.md
│       └── campaign-email-automation/
│           └── CONTEXT.md
└── app/
```

Contexts identified so far:

- **Email Reading Automation** — the existing, production psychic-reading email flow.
- **Campaign Email Automation** — the Klaviyo-campaign-driven flow, sibling to and isolated from the above.

New contexts get their own `docs/domain/<context-slug>/CONTEXT.md`, added to `CONTEXT-MAP.md` when they're identified.

## Use the glossary's vocabulary

When your output names a domain concept (in an issue title, a refactor proposal, a hypothesis, a test name), use the term as defined in the relevant context's `CONTEXT.md`. Don't drift to synonyms the glossary explicitly avoids — check the `_Avoid_` line before reusing a word that already means something else in a sibling context (e.g. "Campaign" means something different in Campaign Email Automation than it does in the unrelated push-notification feature's `KlaviyoCampaignSweep`).

If the concept you need isn't in the glossary yet, that's a signal — either you're inventing language the project doesn't use (reconsider) or there's a real gap (note it for `/domain-modeling`).

## Flag ADR conflicts

If your output contradicts an existing ADR, surface it explicitly rather than silently overriding:

> _Contradicts ADR-0002 (campaign attribution via line-item property) — but worth reopening because…_
