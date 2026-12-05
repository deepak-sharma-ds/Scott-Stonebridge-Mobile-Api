
# Chatbot system-prompt text stays git-tracked, not DB-editable

Context: while migrating chatbot config into the `configurations` table ([ADR 0006](0006-chatbot-config-via-typed-repository-not-model-changes.md)), the full persona/system-prompt text in `resources/views/ai/prompts/system.blade.php` (brand voice, HARD RULES, tool-usage/auth-gating instructions) was considered as a candidate for the same treatment, since the admin panel already supports large free-text config values (e.g. `Site.footer_text`, `Site.copyright`).

Decision: the system prompt stays in the git-tracked Blade template, requiring a code change + review to modify. It is deliberately **not** moved into a `configurations` row.

Why: unlike the numeric/threshold values in ADR 0006, this text directly controls model behavior that has security consequences — including the rules that gate when tools run and when customer-auth is required. The `configurations` table has a plaintext admin textarea with no diff history, no test coverage, and no code review gate. Letting prompt/policy text be edited that way would mean the assistant's operating rules could change silently, with no record of what changed or why — the opposite of the "everything recorded" goal driving this work.
