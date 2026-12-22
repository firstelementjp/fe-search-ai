=== FE Search AI ===
Contributors: firstelementjp
Tags: ai, search, chat, semantic, vector
Requires at least: 6.6
Tested up to: 7.2
Stable tag: 1.6.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered, conversational search for your WordPress site.

== Description ==

FE Search AI transforms your WordPress site into an intelligent conversational experience. Replace traditional search with a smart AI chat that understands your content and provides accurate, context-aware answers.

Built on RAG (Retrieval-Augmented Generation) architecture, this plugin ensures responses are grounded in your actual website content—eliminating AI hallucinations while delivering helpful, precise answers to your visitors' questions.

**Key capabilities:**

* Indexes posts, pages, and custom post types with vector embeddings and keyword search
* Retrieves relevant content in real-time to generate accurate answers
* Supports multiple AI providers (OpenAI, Google, Anthropic) for flexibility
* Advanced Japanese language support with built-in tokenization
* Privacy-focused with optional debug logging and rate limiting
* Fully customizable via extensive filter hooks

Perfect for knowledge bases, documentation sites, e-commerce support, and any WordPress site where visitors need quick, accurate answers from your content.

== Features ==

* **RAG-Powered Search**: Uses Retrieval-Augmented Generation to provide accurate answers based only on your website's content, preventing AI hallucinations
* **Conversational AI Chat UI**: Customizable chat bubble and window (via Shortcode, Block, or PHP function)
* **Multiple AI Providers**: Supports major LLMs out of the box
  * OpenAI (GPT-4o mini, etc.)
  * Google (Gemini)
  * Anthropic (Claude)
* **Multiple Embedding Models**: Supports major vectorization models
  * OpenAI (text-embedding-3-small)
  * Google (text-embedding-004)
* **Hybrid Search**: Combines keyword search with vector search for optimal results
* **Content Synchronization**:
  * **Manual Sync**: Dashboard to build or rebuild the entire search index
  * **Smart Sync**: Processes only new, updated, or deleted content to save time and API costs
  * **Real-time Sync**: Automatically indexes new or updated posts when published
* **Advanced Japanese Support**:
  * Built-in TinySegmenter for Japanese word segmentation
  * Optional Yahoo! Japanese MA API for higher-accuracy tokenization
* **Privacy & Security**:
  * Debug mode with privacy-protected logging (no sensitive data by default)
  * Rate limiting (IP-based and global)
  * PII filtering for conversation logs
* **Developer Friendly**: Extensive filter hooks for customization
* **Prompt Customization**: Adjustable system prompts for fine-tuned responses

== Installation ==

1. Download the latest stable release from the GitHub Releases page or the WordPress.org Plugin Directory when available
2. Go to your WordPress Admin > Plugins > Add New > Upload Plugin
3. Upload the .zip file, install, and activate

== External Services ==

FE Search AI communicates with the following external services to provide AI-powered search functionality:

= AI Providers =

The plugin sends user questions and relevant content chunks to your chosen AI provider for answer generation. No data is stored on AI provider servers.

* **OpenAI** - Used for chat completions (GPT models) and text embeddings
* **Google** - Used for chat completions (Gemini models) and text embeddings
* **Anthropic** - Used for chat completions (Claude models)

= Vector Database =

* **Qdrant** - Used for storing and retrieving vector embeddings. Can be self-hosted or use Qdrant Cloud. When using Qdrant Cloud, vector data is stored on their servers.

= Japanese Morphological Analysis =

* **Yahoo! Japanese MA API** - Optional service for Japanese word segmentation. Only used when explicitly configured for Japanese sites. Query text is sent to Yahoo! for tokenization.

= Reranking Service =

* **Cohere** - Optional service for reranking search results to improve answer quality. Content chunks are sent to Cohere for reranking when enabled.

= Plugin Updates =

* **GitHub API** (`api.github.com`) - The site fetches release metadata from the plugin's public GitHub repository to provide plugin update checks while WordPress.org distribution is pending. No visitor data, questions, or conversation content is sent; only the site's standard request metadata reaches GitHub. Update checks can be disabled entirely with the `fe_search_ai_enable_github_updates` filter.

= License Validation (Pro Version) =

FE Search AI Pro uses an external license API service for license validation and activation. This service is used solely for:

* License key validation
* License activation and deactivation
* License status checks

[Privacy Policy](https://www.firstelement.co.jp/en/legal/privacy-policy/privacy-statement-eu/)
[Terms of Service](https://www.firstelement.co.jp/en/legal/terms-of-use/fe-search-ai-pro/)

The license API service is operated by FirstElement K.K. and is used exclusively for license management purposes. No content data is transmitted to this service.

== Pro Version ==

FE Search AI works completely on its own with the free version and provides sufficient functionality, but when used with the Pro version, you can access these advanced features:

* **Advanced Model Selection** - Access to premium AI models including GPT-5.4, Claude Sonnet 4.6, Gemini 2.5 Pro, and Rerank 4.0 with per-model custom system prompts
* **Custom OpenAI-Compatible Endpoints** - Support for self-hosted solutions including Ollama, LocalAI, and other OpenAI-compatible API endpoints
* **Additional AI Providers** - Support for DeepSeek and Mistral (planned)
* **AI Provider Failover** - Automatic failover to backup AI providers when primary provider fails (planned)
* **Custom Field Indexing** - Include custom fields in sync targets for comprehensive search coverage
* **Fullscreen Chat Mode** - Fullscreen chat interface for immersive user experience
* **User Consent (Opt-in)** - Privacy-compliant user consent functionality for conversation logging
* **Enhanced API Management** - Advanced rate limiting, cost tracking and notifications, usage analytics and reporting
* **Security Features** - Securely encrypted "Forbidden Words" list, enhanced content filtering, and advanced access controls
* **MCP Server Integration** - Act as a tool for external AI agents
* **API Token Management** - Generate and manage API tokens for using site search from headless CMSs and external applications
* **Advanced Logging** - Detailed communication logs in dedicated log table with view and download functionality. Conversation logs can be exported for evaluation purposes
* **User Feedback System** - End-user feedback functionality for AI responses to improve answer quality
* **Priority Support** - Dedicated technical assistance from the development team
* **Automatic Updates** - Seamless updates from our update server

[Pro Version](https://www.firstelement.co.jp/en/products/fe-search-ai-plugin/)

== Frequently Asked Questions ==

= Does this plugin work with any WordPress theme? =

Yes, FE Search AI is theme-independent and works with any WordPress theme.

= Do I need an API key? =

Yes, you need an API key from at least one of the supported AI providers (OpenAI, Google, or Anthropic).

= Is my data sent to third-party services? =

Yes, this plugin communicates with external services to provide AI-powered search functionality. Please see the "External Services" section below for detailed information about which services are used and what data is transmitted. For details on the plugin's Zero Data Retention posture and full data processing map, see the `docs/privacy.md` file in the plugin directory.

= Can I customize the chat interface? =

Yes, the plugin includes numerous customization options and filter hooks for developers.

== Screenshots ==

1. Admin dashboard with settings and sync options
2. Frontend chat interface example
3. Configuration settings for AI providers

== Changelog ==

= 1.6.0 =
* Added OpenAI Decisions (GPT-6 Luna) as a rerank provider option, delivering reranking accuracy approaching Cohere Rerank at lower latency and cost, with chat, embedding, and reranking all running on a single API key
* Reorganized settings navigation: a new Search tab consolidates retrieval settings (reranker tuning, search term expansion), the Sync tab is now the Data tab, and tab order follows the configuration flow
* Redesigned the Providers tab with expandable provider rows: API keys start collapsed, model selection moved above the keys, providers in use without an API key are flagged with a red badge, and external services (Japanese tokenizer, Qdrant) share the same layout
* Reranker activation and provider selection moved to the Providers tab, with a shared candidate limit setting for reranking
* Overhauled settings wording throughout: sync and indexing terminology replaced with plainer "search data" language, long explanations condensed into help tooltips, and API cost notes added to cost-incurring options
* Unified accordion styling across the Data and Display tabs, moved Japanese tokenizer settings to the Data tab, and consolidated specific post ID filtering

= 1.5.2 =
* Fixed chunk summaries silently failing to generate since 1.5.0 when OpenAI is the chat provider: summary requests sent a sampling parameter that reasoning models reject, so chunks were embedded from raw text with empty summaries; sites using OpenAI should rebuild the index after updating
* Answer context is now built from the original chunk text instead of generated summaries, so answers stay grounded in the source content (summaries remain the embedding and reranking input); the fe_search_ai_context_prefer_summary filter restores the previous behavior, and Qdrant users should rebuild the index to refresh payloads
* Fixed real-time indexing permanently dropping posts when an embedding API call failed; failed posts are now retried in the background with an attempt cap instead of disappearing from the index
* Summary generation and real-time indexing failures are now recorded in the system log when debug mode is enabled
* Added a persistent summary cache keyed by chunk content: unchanged chunks no longer require summary API calls when the index is rebuilt, greatly reducing rebuild time and API cost (the fe_search_ai_summary_cache_enabled filter disables it)
* Added the fe_search_ai_summary_model filter to override the model used for chunk summaries on each provider
* Added banner and icons to the plugin details modal in the admin plugin list

= 1.5.1 =
* Added a targeted admin security notice for sites configured with Qdrant Cloud, guiding administrators through Qdrant's recommended database and management API key rotation after the [December 2026 Qdrant Cloud incident](https://qdrant.tech/security/incidents/qdrant-cloud-december-2026/)

= 1.5.0 =
* Added context-aware retrieval: a decision gate routes each question to index search, a direct answer, or a clarifying prompt, and vague follow-up questions are expanded with entities from the conversation history
* Added Automatic Indexing settings: real-time indexing on post save can be disabled (on by default), and bulk imports from FE CSV Import & Export can be queued for background indexing (opt-in)
* Pro now supports custom Cohere-compatible rerank endpoints such as Jina AI, with a connection test and configurable model name
* Updated the default chat model to gpt-6-luna and refreshed Gemini and Claude model lineups; added a reasoning effort control and token usage logging for OpenAI-compatible providers
* Keyword search initial candidates are now configurable, upstream HTTP errors surface in Claude/Gemini streams, and unreachable AI endpoints fail fast
* Conversation logs now carry sequence IDs and the rewritten retrieval query for end-to-end observability; the sync screen gained a cancel button and unsaved-changes guard
* Security: removed the unused @wordpress/scripts dev dependency, bumped dompurify to 3.5.0, and pinned serialize-javascript

= 1.4.1 =
* Fixed a cost-amplification (denial of wallet) issue where anonymous visitors could send unbounded questions and conversation history to paid AI providers; questions and history are now capped, with limits adjustable via the fe_search_ai_chat_input_limits filter
* Fixed an admin-side XSS vector in the API key connection test by returning structured status data rendered via textContent instead of inserting remote endpoint output as HTML
* Split admin and public AJAX nonces and added missing manage_options capability checks to admin-only endpoints
* Password-protected posts are no longer indexed or used as chat context, and stale index rows and Qdrant points are removed when posts become protected or unpublished
* Realtime indexing now mirrors vectors to Qdrant so stale chunks are not retained in the external vector store

= 1.4.0 =
* Added a stop button to the chat form that aborts streaming responses; aborting also cancels the upstream AI provider request so no further tokens are consumed
* Aborted responses render any partially received text with a "Response stopped." note and are removed from session history, logging, and feedback
* Fixed the answer language not being detected on multilingual sites: chat requests now carry the page language via a lang parameter, and language resolution checks the question's script, the active multilingual plugin, and the WordPress locale
* Moved the forced language rule into the default system prompt as a "Language Rule" section with an {answer_language} placeholder; custom prompts can now keep, move, rewrite, or remove it
* Added an opt-in announcement job to the release workflow for WordPress draft posts and X posts

= 1.3.0 =
* Migrated secret storage to libsodium authenticated encryption (sodium_crypto_secretbox) with a versioned feai:v2 format; stored API keys and license keys are re-encrypted transparently on upgrade or the next settings save
* Added the FE_SEARCH_AI_ENCRYPTION_KEY constant as the canonical encryption key source, falling back to legacy FE_AI_SEARCH_ENCRYPTION_KEY and then AUTH_KEY; defining the constant keeps stored secrets valid across WordPress salt rotation
* Changed real-time post indexing to run in the background via WP-Cron so publishing no longer waits on embedding or summary API calls
* Added a page context bar in the chat window showing the current post/page as a removable chip
* Added the fe_search_ai_display_texts filter and automatic Polylang/WPML/Bogo String Translation integration for custom chat UI texts
* Registered [fe-search-ai] as the canonical chat shortcode
* Changed the user message bubble background to reuse the chat input background and renamed the "Bubble Color" setting to "Bubble / Send Button Color"
* Improved chat context chip styling, consent overlay readability, and admin API status message wrapping
* Expanded the documentation site with Pro feature configuration, MCP integration, external service setup, and troubleshooting guides

= 1.2.0 =
* Added a dedicated Privacy settings tab with a current data-handling summary
* Added persistent frontend disclosure of active AI services and browser session storage
* Added versioned consent integration with withdrawal, local history deletion, and purpose-specific log modes
* Fixed "Delete Data on Uninstall" never taking effect; uninstall now removes all plugin tables, options, transients, and hashed-IP rate-limit counters
* Fixed the Log Retention setting, which was displayed but never saved or applied to system log rotation
* Added a Retrieval Trace Persistence toggle with configurable retention and a delete action
* Made the conversation history sanitizer a shared entry point so REST and MCP integrations apply the same PII masking as the chat UI
* Extended system log filtering so response bodies and message payloads can never be persisted
* Switched rate-limit counters to a salted HMAC of the IP address and stopped transmitting answer text in diagnostic-only logging
* Added suggested Privacy Policy content via the WordPress Privacy Policy guide
* Added a server-side retention summary to the Privacy tab and marked which external services receive visitor input
* Documented the Zero Data Retention posture, data processing map, and complete external endpoint list
* Reworked the chat options menu into a scrollable overlay with grouped controls and clearer privacy notices
* Made Bubble Color configurable with optional gradient and animation, applied to the floating bubble and send button
* Improved chat window readability: adaptive input background, footer notice, and a draggable input-area resizer
* Fixed versioned consent failing when the administrator's locale differs from the site locale

= 1.1.2 =
* Hardened frontend chat rendering with DOMPurify sanitization for AI-generated Markdown HTML
* Strengthened chat session IDs with cryptographic random generation
* Improved frontend link safety by removing unsafe URL schemes from rendered answers
* Added DOMPurify to the release asset build and frontend script dependency chain
* Limited GitHub Actions workflow permissions to read-only contents access
* Disabled WordPress.org SVN deployment unless explicitly enabled after plugin approval
* Added unit test coverage for the DOMPurify frontend dependency

= 1.1.1 =
* Sanitized conversation history before AI provider calls to strip extra keys and validate message structure
* Hardened system log filtering with recursive removal of sensitive keys and re-application after payload filter hooks
* Removed token text and word samples from Yahoo MA tokenization logs, keeping only metadata
* Redacted injection filter logging to record input length and redacted samples only
* Fixed sync timestamp display timezone offset by replacing date_i18n() with wp_date()
* Expanded developer hooks reference documentation with detailed tables and examples
* Added DeepWiki AI-powered documentation link
* Migrated internal guidance into rules, agent guide, and skill docs

= 1.1.0 =
* Added retrieval trace score details for BM25, Qdrant, RRF, and Cohere ranking diagnostics
* Added sync index health metrics to help identify stale or incomplete keyword indexes
* Added source count metadata to retrieval traces for easier search quality troubleshooting
* Added a hybrid candidate limit setting for tuning rerank quality and performance
* Improved autoloader compatibility and namespace matching
* Improved documentation navigation and Japanese documentation updates
* Updated CI dependency maintenance and audit behavior

= 1.0.0 =
* Added GitHub Releases-based automatic updates for installations distributed outside WordPress.org
* Added BM25 keyword ranking with term frequency indexing for improved keyword search relevance
* Improved sync status tracking by separating full sync and real-time sync timestamps
* Added Cohere Rerank reference link to API key settings
* Improved admin UI styling and header layout
* Updated Japanese translations and POT files
* Updated WordPress Coding Standards to 3.4.1 security release

= 0.9.1 =
* Fixed last sync timestamp display to show correct local time instead of UTC
* Fixed missing vendor assets in release ZIP
* Fixed JS translation for consent pages warning
* Restructured documentation with focused guides and improved navigation

= 0.9.0 =
* Initial release
* Core AI search functionality
* Multiple AI provider support
* Japanese language support
* Developer hooks and filters

== Upgrade Notice ==

= 1.5.1 =
Security notice release. Adds an admin notice for sites configured with Qdrant Cloud so administrators rotate Qdrant database API keys and update the plugin setting. This release does not fix a vulnerability in the plugin itself; review [Qdrant's advisory](https://qdrant.tech/security/incidents/qdrant-cloud-december-2026/) for the current incident status.

= 1.5.0 =
Feature release. Adds context-aware retrieval (questions are routed to search, direct answers, or clarifying prompts, and vague follow-ups are expanded from conversation context), configurable automatic indexing including an opt-in bulk-import hook, and Pro support for custom Cohere-compatible rerank endpoints. Review the new settings after updating.

= 1.4.1 =
Security release. Bounds chat input sizes to prevent AI API cost amplification, fixes an admin XSS vector in the API key connection test, splits admin/public AJAX nonces, and excludes password-protected posts from indexing. Updating is recommended.

= 1.4.0 =
Feature release. The chat UI gains a stop button for streaming responses, and the answer language is now resolved from the question text and the active multilingual plugin. Sites using a custom system prompt should review the new "Language Rule" section and the {answer_language} placeholder.

= 1.3.0 =
Security and workflow release. Stored secrets migrate to libsodium authenticated encryption transparently (no re-entry needed); consider defining FE_SEARCH_AI_ENCRYPTION_KEY in wp-config.php. Real-time indexing now runs via WP-Cron in the background.

= 1.2.0 =
Privacy release. Fixes uninstall cleanup and log retention settings, adds retrieval trace lifecycle controls, and documents the Zero Data Retention posture. Consent versions change on upgrade, so Pro visitors will be asked to re-accept.

= 1.1.2 =
This release hardens frontend chat rendering with DOMPurify sanitization, safer links, and cryptographic chat session IDs.

= 1.1.1 =
This release hardens privacy by sanitizing chat history and reducing sensitive data in logs, and fixes a sync timestamp timezone display issue.

= 1.0.0 =
This release improves keyword relevance, sync status tracking, and GitHub-based automatic updates for non-WordPress.org installations.

= 0.9.0 =
Initial release of FE Search AI.

== Arbitrary section ==

This plugin is designed to be highly extensible and developer-friendly. For detailed documentation and API reference, please visit the plugin's GitHub repository.
