# Changelog

## 1.6.0 (2026-12-22)

### Features

- Added OpenAI Decisions (GPT-6 Luna) as a rerank provider option, delivering reranking accuracy approaching Cohere Rerank at lower latency and cost; chat, embedding, and reranking can all run on a single OpenAI API key, reducing management overhead
- Reranker activation and provider selection moved to the Providers tab, with a shared candidate limit setting for reranking

### Settings UI

- Reorganized settings navigation: a new Search tab consolidates retrieval settings (reranker tuning, search term expansion), the Sync tab is now the Data tab, and tab order follows the configuration flow
- Redesigned the Providers tab with expandable provider rows: API keys start collapsed, model selection moved above the keys, providers in use without an API key are flagged with a red badge, and external services (Japanese tokenizer, Qdrant) share the same layout
- Overhauled settings wording throughout: sync and indexing terminology replaced with plainer "search data" language, long explanations condensed into help tooltips, and API cost notes added to cost-incurring options
- Unified accordion styling across the Data and Display tabs, moved Japanese tokenizer settings to the Data tab, and consolidated specific post ID filtering
- No reindexing is required after updating

## 1.5.2 (2026-12-17)

### Bug Fixes

- Fixed chunk summaries silently failing to generate since 1.5.0 when OpenAI is the chat provider: summary requests unconditionally sent a `temperature` sampling parameter that reasoning models such as gpt-6-luna reject with a 400 error, so every summary generation failed and chunks were embedded from raw text with empty summaries. Sampling parameters are now omitted for models that reject them, matching the behavior already used by the chat pipeline. **Sites using OpenAI should rebuild the index after updating** so affected chunks are regenerated with summaries
- Fixed real-time indexing permanently dropping posts when an embedding API call failed: the sync queue removed each post before processing it, so a single transient failure (rate limit, timeout) dropped the post from the index with no record. Failed posts are now re-queued with an attempt cap (default 3, adjustable via the `fe_search_ai_sync_queue_max_attempts` filter) and retries are deferred to a later WP-Cron run (`fe_search_ai_sync_queue_retry_delay`, default 120 seconds) so transient errors have time to recover
- Upstream API error details (HTTP status and provider message) are now attached to summary generation errors in the system log instead of being discarded

### Performance

- Added a persistent summary cache keyed by chunk content hash: unchanged chunks no longer require summary API calls when the index is rebuilt, greatly reducing rebuild time and AI API cost. The cache lives in a dedicated table (the vectors table is truncated by rebuilds), is bypassed automatically on sites that override summary generation through filters, and can be disabled entirely via the new `fe_search_ai_summary_cache_enabled` filter. Sites customizing summary prompts should salt the key via `fe_search_ai_summary_cache_key`
- Added the `fe_search_ai_summary_model` filter to override the model used for chunk summaries on each provider, so a lighter model can be used for the extraction-style summary task
- Tip: the existing `fe_search_ai_openai_reasoning_effort` filter accepts the `summary` purpose, so reasoning effort can be lowered or disabled for summary generation without affecting chat quality

### Search and Retrieval

- Answer context is now built from the original chunk text instead of generated summaries, so answers stay grounded in the source content with full detail; summaries continue to serve as embedding input and reranking material. This applies to both the MariaDB and Qdrant stores. Sites that prefer the previous summary-based context can opt back in via the new `fe_search_ai_context_prefer_summary` filter
- The Qdrant payload now stores the raw chunk text in `content_snippet` and keeps the summary in its own field instead of collapsing both into the same value, and retrieval returns the same chunk shape as the MariaDB store. As a side effect, hybrid search deduplication now works correctly because both pipelines carry the same text. **Qdrant users should rebuild the index after updating** so existing points are refreshed; old-format points continue to work in the meantime
- Indexing errors observed during synchronization (summary generation failures per post, real-time indexing failures and retries) are now recorded in the system log when debug mode is enabled

### Admin UI

- Added banner and icons to the plugin details modal in the admin plugin list, and center-aligned the plugin header title

## 1.5.1 (2026-12-15)

### Security

- Added a targeted, dismissible admin security notice for sites with a Qdrant Cloud endpoint and API key configured, following [Qdrant's December 2026 security incident](https://qdrant.tech/security/incidents/qdrant-cloud-december-2026/)
- If your site uses Qdrant Cloud, rotate the cluster database API key in this order: create a new key in Qdrant Cloud, update the Qdrant API Key setting in FE Search AI, verify search and synchronization, and then revoke the old key
- Also rotate Qdrant Cloud management API keys, rotate any credentials shared with Qdrant support, review account users, enable multi-factor authentication, and restrict cluster access to known IP ranges where possible
- This release does not fix a vulnerability in FE Search AI itself; it helps affected Qdrant Cloud users complete the credential rotation recommended by Qdrant. Check Qdrant's advisory for the current incident status

## 1.5.0 (2026-12-03)

### Search and Retrieval

- Added context-aware retrieval: a pre-retrieval decision gate classifies each question as retrieve (search the index), answer (respond directly for small talk and non-search questions), or clarify (ask a follow-up when the intent is ambiguous), so casual messages no longer trigger pointless searches
- Added Contextual Query Expansion: vague follow-up questions are expanded with entities extracted from the conversation history, so questions like "how about part-time jobs?" keep the context of the previous exchange; the setting moved to the Prompt tab with a test button and model display
- Follow-up expansion uses a shared Japanese tokenizer (Yahoo MA batch API with TinySegmenter fallback) and site-adaptive stop terms derived from per-language i18n files
- Capped the number of chunks a single post can contribute to retrieval so one long post cannot dominate the context
- Exposed the keyword search initial candidate count as a rerank setting (`rerank.keyword_initial_k`) for tuning recall vs. latency
- Explicit answer-language requests ("answer in English") are detected across turns, not only in the latest message
- Filler questions ("and?", "what else?") are routed to clarification instead of polluting the expanded retrieval query
- Retrieval traces now distinguish "retrieval skipped by decision" from "searched but empty" and record a decision reason

### Sync

- Added Automatic Indexing settings: real-time indexing on post save can now be disabled (it remains on by default to preserve existing behavior), and a new opt-in toggle subscribes to bulk imports from FE CSV Import & Export, which writes posts via direct SQL and never fires `save_post`
- Bulk-imported posts are enqueued in a single write and processed by the existing WP-Cron queue; removal of deleted or unpublished posts always runs regardless of these settings
- The sync screen gained a cancel button and an unsaved-changes guard
- Qdrant payload indexes are now auto-created when a filtered delete fails on a missing index

### Providers and Models

- Changed the default chat model to gpt-6-luna and refreshed the Gemini (gemini-3.5-flash-lite) and Claude (claude-sonnet-5-5) default/lineup entries
- Added a reasoning effort control and token usage logging for OpenAI and OpenAI-compatible providers
- Sampling parameters are now omitted for models that reject them (OpenAI reasoning models, newer Claude and Gemini models)
- Upstream HTTP errors are surfaced in Claude and Gemini streams instead of failing silently
- Added support for custom Cohere-compatible rerank endpoints in Pro (e.g. Jina AI), with a dedicated endpoint/API key row, a connection test that reads unsaved field values, and a configurable model name
- AI API connection attempts now fail fast on unreachable endpoints via an `http_api_curl` connect timeout, instead of hanging the request

### Observability

- Conversation logs, system logs, and retrieval traces are now correlated by a shared `sequence_id`, and the rewritten retrieval query is recorded in the conversation log payload (raw query text stays excluded for privacy)
- Added per-provider token usage logging to the chat pipeline

### Security and Build

- Resolved all open Dependabot alerts: removed the unused `@wordpress/scripts` dev dependency (which pulled in the critical cross-spawn advisory chain), pinned `serialize-javascript` via overrides, and bumped `dompurify` to 3.5.0
- Regenerated the Japanese locale files

## 1.4.1 (2026-10-27)

### Security

- Bounded chat request input sizes to prevent cost amplification (denial of wallet): questions are capped at 1000 characters, conversation history is limited to the most recent 10 messages with per-message (2000 characters) and combined (16000 characters) budgets, and the raw history payload is byte-capped before decoding. All limits are adjustable via the new `fe_search_ai_chat_input_limits` filter
- Fixed an admin-side XSS vector in the API key connection test: the AJAX endpoint now returns structured status data and the admin script renders it via `textContent` with `is-success` / `is-error` CSS classes instead of inserting remote endpoint output as HTML
- Split admin and public AJAX nonces: `fe_search_ai_admin_nonce` now guards admin-only endpoints together with `current_user_can( 'manage_options' )` checks, while the public nonce remains only for visitor-facing chat endpoints

### Search and Sync

- Password-protected posts are no longer indexed or returned as chat context, and their index rows and Qdrant points are deleted when a post becomes protected or unpublished
- Realtime post indexing now mirrors vectors to Qdrant (delete-then-upsert), so the external vector store no longer retains stale chunks

### Documentation and Tests

- Documented the `fe_search_ai_chat_input_limits` filter in the hooks reference (English and Japanese)
- Added unit tests covering chat input limits, post visibility exclusion, Qdrant cleanup, and realtime mirroring

## 1.4.0 (2026-10-24)

### Chat UI

- Added a stop button that aborts streaming responses mid-generation; pressing it also cancels the upstream AI provider request, so no further tokens are generated
- Aborted responses render any partially received text with a "Response stopped." note, and the unanswered exchange is removed from session history and excluded from logging and feedback

### Multilingual

- Fixed the answer language not being detected on multilingual sites: chat REST requests now carry the rendered page's language slug via a `lang` parameter, which Polylang, WPML, and Bogo all understand
- Answer language resolution order is now: script detected from the question text (Japanese, Korean, Russian, Arabic), then the multilingual plugin language (`lang` parameter, context post language, runtime API), then the WordPress locale, with Japanese as the final fallback
- Moved the forced language rule into the default system prompt as a "Language Rule" section containing the `{answer_language}` placeholder; sites with custom prompts can keep, move, rewrite, or remove the section, and no language rule is injected when the placeholder is absent

### Build and Release

- Added an opt-in `announce` job to the release workflow that creates WordPress draft posts and posts to X, gated by repository variables and secrets
- Updated development dependencies via Dependabot

### Tests

- Added unit tests for answer-language resolution and `{answer_language}` placeholder replacement

## 1.3.0 (2026-10-21)

### Security

- Migrated secret storage to libsodium authenticated encryption (`sodium_crypto_secretbox`, XSalsa20-Poly1305) with a versioned `feai:v2:` format; API keys, license keys, and the Yahoo! App ID are re-encrypted transparently on upgrade or the next settings save
- Legacy AES-256-CBC values remain decryptable by trying every candidate key, so existing installs keep working without re-entering keys
- Added the `FE_SEARCH_AI_ENCRYPTION_KEY` constant as the canonical key source, falling back to legacy `FE_AI_SEARCH_ENCRYPTION_KEY` and then `AUTH_KEY`; defining the constant keeps stored secrets valid across WordPress salt rotation
- Added the `fe_search_ai_migrate_secret_targets` filter so add-ons (e.g. Pro) can declare encrypted option paths for migration

### Sync

- Real-time post indexing now runs in the background via WP-Cron: `save_post` queues the work and the `fe_search_ai_process_sync_queue` event processes it, so publishing no longer blocks on embedding or summary API calls

### Chat UI

- Added a page context bar that shows the current post/page as a removable chip in the chat window
- Changed the user message bubble background to reuse the chat input background and renamed the "Bubble Color" display setting to "Bubble / Send Button Color"
- Added the `fe_search_ai_display_texts` filter and automatic Polylang/WPML/Bogo String Translation integration for custom chat UI texts
- Registered `[fe-search-ai]` as the canonical chat shortcode
- Allowed context chip labels to wrap, matched the chip remove button hover to the send button accent, added an opaque fallback for the consent overlay, and added word-break to API status messages

### Documentation

- Expanded the docs site: Pro feature configuration reference, Pro Security tab, MCP integration guide, external service setup, settings field reference, index health, and troubleshooting

## 1.2.0 (2026-09-30)

### Zero Data Retention

- Fixed Delete Data on Uninstall never firing and expanded it to cover all plugin tables, options, and transients
- Made the Log Retention (days) setting actually saved and applied to system log rotation
- Added retrieval trace persistence toggle, configurable retention, and a delete action
- Added a shared conversation history sanitizer used by the REST and MCP endpoints
- Extended system log forbidden keys so prompt/response-shaped payloads are never persisted
- Switched rate-limit IP keys to HMAC-SHA256 hashing with the site salt
- Diagnostic conversation logging no longer transmits answer text, only lengths
- Added suggested WordPress Privacy Policy content describing the plugin's data flow
- Documented the data processing map and external endpoints

### Privacy

- Added a dedicated Privacy settings tab and current data-handling summary
- Added persistent frontend disclosure of active AI services and browser session storage
- Added versioned consent integration, withdrawal, local history deletion, and purpose-specific log modes
- Fixed versioned consent always failing for logged-in users whose admin locale differs from the site locale by excluding translated presentation fields (`terms_label`, `analytics_label`, recipient `label`) from the consent version hash
- Changing the consent version hashing scheme invalidates previously issued consent tokens; visitors are asked to consent once again

### Chat UI

- Reworked the options menu into a full-size scrollable overlay with grouped controls, a header, and a close button
- Added Bubble Color gradient support with configurable start/end colors and angle, plus an optional fixed animation, applied to the floating chat bubble and send button
- Wired the Bubble Color setting to the floating chat bubble and send button, replacing the hard-coded blue-purple gradient
- Derived the chat input background from the background lightness (HSL shift) so the input field stays distinguishable on bright or custom colors
- Added a footer notice under the chat input and a draggable input-area resizer
- Showed the consent menu item only when consent is enabled

## 1.1.2 (2026-08-23)

### Security

- Hardened frontend chat rendering with DOMPurify sanitization for AI-generated Markdown HTML
- Strengthened chat session IDs with cryptographic random generation
- Improved frontend link safety by removing unsafe URL schemes from rendered answers
- Limited GitHub Actions workflow permissions to read-only contents access

### Build and Release

- Added DOMPurify to the release asset build and frontend script dependency chain
- Disabled WordPress.org SVN deployment unless explicitly enabled after plugin approval
- Added unit test coverage for the DOMPurify frontend dependency

## 1.1.1 (2026-08-22)

### Privacy and Security

- Sanitized conversation history before AI provider calls to strip extra keys and validate message structure
- Hardened system log filtering with recursive removal of sensitive keys and re-application after payload filter hooks
- Removed token text and word samples from Yahoo MA tokenization logs, keeping only metadata
- Redacted injection filter logging to record input length and redacted samples only

### Bug Fixes

- Fixed sync timestamp display timezone offset by replacing `date_i18n()` with `wp_date()`

### Documentation

- Expanded developer hooks reference documentation with detailed tables and examples
- Added DeepWiki AI-powered documentation link
- Migrated internal guidance into rules, agent guide, and skill docs

## 1.1.0 (2026-08-17)

### Search Observability

- Added retrieval trace score details for BM25, Qdrant, RRF, and Cohere ranking diagnostics
- Added source count metadata to retrieval traces for easier search quality troubleshooting
- Added sync index health metrics to help identify stale or incomplete keyword indexes

### Search Tuning

- Added a hybrid candidate limit setting for balancing rerank quality and performance

### Maintenance

- Improved autoloader compatibility and namespace matching
- Improved documentation navigation and updated Japanese documentation
- Updated CI dependency maintenance and audit behavior

## 1.0.0 (2026-08-10)

### Search Relevance

- Added BM25 keyword ranking with term frequency indexing to improve keyword-based search relevance
- Stored keyword token counts and term frequencies during batch and real-time synchronization

### Updates and Distribution

- Added GitHub Releases-based automatic updates for installations distributed outside WordPress.org
- Added `no_update` support so WordPress can recognize GitHub-distributed installs as update-supported
- Added a filter to disable GitHub updates when switching to WordPress.org distribution

### Sync and Admin Experience

- Separated full sync and real-time sync timestamps for more accurate sync status tracking
- Added a Cohere Rerank reference link to API key settings
- Improved admin UI styling and header layout with WordPress theme colors

### Maintenance

- Updated Japanese translations and POT files
- Updated WordPress Coding Standards to 3.4.1 security release
- Added and updated unit tests for keyword indexing and database schema changes

## 0.9.1 (2026-06-11)

### Bug Fixes

- Fixed last sync timestamp display to show correct local time instead of UTC
- Fixed missing vendor assets in release ZIP (marked.min.js, codemirror, pickr)
- Fixed JS translation for consent pages warning

### Developer Experience

- Added debug logging for context chunks sent to LLM (permalinks and content preview)
- Updated dependency packages (GitHub Actions, Composer, NPM)

### Documentation

- Restructured documentation with focused guides and improved navigation

## 0.9.0

Initial release of FE Search AI.

### Highlights

- AI-powered conversational search for WordPress
- RAG-based answers grounded in site content
- Hybrid vector and keyword search
- OpenAI, Google Gemini, and Anthropic Claude support
- OpenAI and Google embedding support
- Qdrant vector database integration
- Optional Cohere reranking
- Japanese tokenization support
- Customizable chat UI
- Developer hooks and filters

## Release history

See GitHub Releases for downloadable ZIP archives and generated release notes.

[GitHub Releases](https://github.com/firstelementjp/fe-search-ai/releases)
