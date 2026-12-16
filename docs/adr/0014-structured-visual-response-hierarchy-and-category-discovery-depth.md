# Structured Visual Response Hierarchy and Category Discovery Retrieval Depth

## Context
Following the implementation of ADR 0013, review of live chatbot interactions identified two key customer experience friction points:
1. **Monolithic Text Walls in Responses**: Informational, biographical, and service explanations (e.g. "Who is Scott Stonebridge?", "How do email readings work?", policy explanations) rendered as dense, single-paragraph walls of plain text without visual structure, bullet points, bold accents, or spiritual branding.
2. **Truncated Category Discovery Depth**: Category searches (such as "show me future readings") defaulted to a limit of 6 items, truncating 10-product collections (like `/collections/email-readings/future`), and introduced the product carousel with robotic boilerplate (*"I found 6 future readings for you. Would you like me to list them..."*).

## Decision
1. **Structured Visual Response Hierarchy**:
   - Establish mandatory markdown blueprints in `resources/views/ai/prompts/system.blade.php`:
     - **Hook & Tagline**: Bold header or title for the topic.
     - **Scannable Feature Bullets**: 2–3 categorized bullet points with bold subheadings and spiritual micro-accents (`✨ **Heartfelt Connection**`, `🕊️ **MND Mission & Charity**`, `🔮 **Live & Email Readings**`, `💫 **Guidance & Clarity**`).
     - **Whitespace & Breathing Room**: Enforce clear paragraph breaks between sections.
     - **Action-Oriented Next Step**: Conclude with a warm, specific closing question offering logical next paths.
2. **Curated Category Discovery Lead-in**:
   - When presenting product recommendations or category collections, the AI introduces the cards with a formatted summary highlighting the distinct reading formats (e.g. Quick Spread vs Full Year Ahead vs Targeted Questions) followed by an invitation to explore the cards.
3. **Full-Category Retrieval Limit**:
   - Update default recommendation and catalog discovery limit to 10–12 items across `config/chatbot.php`, `ToolDefinitions.php`, and `system.blade.php`, ensuring complete collections like Future Readings (10 products) are fully surfaced to shoppers.

## Consequences
- Assistant responses become visually appealing, scannable, and branded with Scott Stonebridge's warm spiritual persona.
- Customers exploring store collections see all available products in that category in the carousel rather than truncated subsets.
- Decision points naturally guide users toward relevant next actions without dead ends.
