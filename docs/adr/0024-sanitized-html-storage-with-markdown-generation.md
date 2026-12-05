# Store Email Response Body as Sanitized HTML with Markdown Generation

Status: accepted

## Context
Previously, email reading responses (AI-generated per customer) and campaign email responses (shared per campaign product, AI-generated or manually authored) were stored as plain text. The application converted them to identical unstyled `<p>` tags at mail delivery time. The system prompt explicitly forbade headings, formatting, and markdown, resulting in monotone walls of text that read as obviously machine-generated. Furthermore, admins could not format headings, emphasis, or lists when hand-authoring campaign responses or editing readings.

We needed designed, hand-crafted email bodies (headings per question/card, key message beats, personal details, closing "From My Heart to Yours" blessing) that could be both AI-generated and admin-edited via CKEditor, while ensuring strict security against HTML/XSS injection in emails and mail clients.

## Decision
1. **AI writes Markdown, server converts to sanitized HTML.** OpenAI prompts are instructed via a structured Formatting Contract to return CommonMark markdown (headings `##`, bold `**`, blockquotes, lists). The server converts this once at generation time using Laravel's CommonMark pipeline (`MarkdownMailBody`), strictly strips any raw HTML tags emitted by the model, applies an allowlist sanitizer (`SafeHtml`), and inlines email-safe typography/CSS (`InlineEmailStyles`).
2. **Single storage representation: HTML only.** Both `email_reading_deliveries.ai_response` and `campaign_product_responses.body` store sanitized, valid HTML only. No `format` column, format enum, or dual-storage (markdown + HTML) flag exists. Legacy rows were converted once via database migrations to escaped paragraph HTML.
3. **Shared Formatting Contract with per-product override.** Default markdown formatting rules are defined in configuration (`email_reading.formatting_contract` and `campaign_email.formatting_contract`) and can be overridden per product via a dedicated `formatting_contract` column on `email_reading_products` and `campaign_products`.
4. **Validation with one retry (readings) or human accept gate (campaigns).** Generated bodies are checked by a dedicated validator (`GeneratedBodyValidator`) for structural completeness (truncation, missing closing section, leftover raw HTML/markdown, duplicate greetings). Readings retry generation once (with bumped tokens if truncated) before failing permanently with an admin alert. Campaign AI generation displays issues for admin review before saving.
5. **Real Mailable preview and test sends.** Admins preview the actual rendered `Mailable` (`EmailReadingMail`, `CampaignEmailMail`) in sandboxed iframes across delivery and product admin pages. A "Send Test to Me" button dispatches the email strictly to `auth()->user()->email` without persisting delivery rows or triggering webhook/fulfillment side effects.

## Considered Options
- **Store as JSON / structured block schema (e.g. AST or ProseMirror JSON):** rejected — added complexity across storage, migrations, and APIs without benefit. Email mailables ultimately require flat HTML, and CKEditor operates natively on HTML.
- **Have AI generate raw HTML directly:** rejected — LLMs frequently generate broken or unclosed HTML tags, unpredictable inline styles, or unsafe attributes. Markdown is more concise, less token-intensive, and produces deterministic, safe HTML when parsed server-side.
- **Dual storage (Markdown source + compiled HTML cache):** rejected — introduces cache synchronization bugs, especially when admins edit responses in WYSIWYG CKEditor (which produces HTML, not markdown). HTML is the universal source of truth.
- **Store format flag (`format = 'markdown' | 'html' | 'plain'`):** rejected — creates branching across mailables, views, editors, and search queries. One canonical format avoids cognitive overhead and branching bugs.

## Consequences
- AI output is strictly bound to server-side CommonMark and allowlist rules; prompt injection attempting raw `<script>` or arbitrary HTML tags is harmlessly stripped.
- Admins edit real HTML using CKEditor across all admin interfaces.
- Prompt token usage is reduced compared to generating repetitive HTML syntax.
- Migrations in this release permanently upgraded legacy plain-text rows to HTML paragraphs.
