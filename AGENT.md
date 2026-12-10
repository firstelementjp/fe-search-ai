# AGENT.md - AI Assistant Guide for FE Search AI

> Read this file first when working on this project.

## Project Overview

**FE Search AI** is a WordPress plugin that provides AI-powered semantic search.
Uses vector embeddings and AI reranking for intelligent content discovery.

- **Version**: 1.5.0
- **License**: GPL-2.0+
- **PHP**: >= 7.4
- **Repository**: https://github.com/firstelementjp/fe-search-ai

## Architecture

```
fe-search-ai.php                                    # Entry point, constants, bootstrap
includes/
  admin/
    class-fe-search-ai-admin.php                   # Admin bootstrap
    class-fe-search-ai-settings.php                 # Plugin settings UI
    class-fe-search-ai-license-settings.php         # License management UI
    class-fe-search-ai-privacy-policy.php           # WordPress Privacy Policy guide content
  ajax/
    class-fe-search-ai-chat-handler.php             # Chat AJAX request handling
    class-fe-search-ai-sync-handler.php             # Sync AJAX request handling
  core/
    class-fe-search-ai-activator.php                # Plugin activation/deactivation
    class-fe-search-ai-assets.php                   # Script/style registration
    class-fe-search-ai-cohere-reranker.php          # Cohere AI reranking
    class-fe-search-ai-defaults.php                 # Default settings
    class-fe-search-ai-encryption-helper.php        # Encryption utilities
    class-fe-search-ai-license-handler.php          # License validation
    class-fe-search-ai-license.php                  # License model
    class-fe-search-ai-logger.php                   # Logging utilities
    class-fe-search-ai-multilingual.php             # Polylang/WPML/Bogo string-translation integration for chat UI texts
    class-fe-search-ai-privacy.php                  # Privacy registry, notices, and consent versioning
    class-fe-search-ai-retrieval-trace.php          # Retrieval trace data model
    class-fe-search-ai-retrieval-trace-recorder.php # Retrieval trace recording
    class-fe-search-ai-sync-hooks.php               # Sync hooks; queued background indexing via WP-Cron
    class-fe-search-ai-tokenizer.php                # Shared tokenizer (Yahoo MA batch API + TinySegmenter fallback)
    class-fe-search-ai-contextual-retrieval.php     # Context-aware retrieval gate and query expansion
  frontend/
    class-fe-search-ai-chat-ui.php                  # Frontend chat UI rendering
  i18n/                                             # Translation dictionaries
  update/
    class-fe-search-ai-github-update-checker.php    # GitHub Releases updater
assets/
  js/
    admin-scripts.js                                 # Admin JavaScript
    frontend-scripts.js                              # Frontend JavaScript
  css/
    admin-styles.css                                 # Admin styles
    frontend-styles.css                              # Frontend styles
  vendor/
    dompurify.min.js                                 # Sanitizer for frontend AI-generated HTML
languages/                                          # i18n files
vendor/                                             # Composer dependencies (php-stemmer, tinysegmenter-php)
```

## Key Features

- **Hybrid Search**: Vector retrieval, BM25 keyword ranking, RRF fusion, and optional reranking
- **Retrieval Trace**: Debug traces with BM25, Qdrant, RRF, and Cohere score metadata
- **AI Reranking**: Cohere API for result reranking
- **Multi-language Support**: Japanese (TinySegmenter) and other languages (php-stemmer)
- **Sync System**: WordPress content synchronization with index health metrics
- **GitHub Updates**: GitHub Releases updater for non-WordPress.org distribution
- **License Management**: Pro version with license validation

## Build & Dev Commands

```bash
npm run build          # Build all minified assets
npm run dev            # Watch mode for JS + CSS
composer phpcs         # Run PHP CodeSniffer
composer phpcbf        # Auto-fix PHP style
npm run lint:js        # ESLint
npm run format         # Prettier
./test-release.sh      # Build a local release ZIP
```

**After editing JS/CSS, always rebuild the minified files.**

## Coding Rules

### PHP

- Follow WordPress Coding Standards (WPCS)
- Add PHPDoc to all classes, functions, and methods
- Comments in English
- Use `sanitize_text_field()`, `intval()`, `check_ajax_referer()` for security
- AJAX nonces are split: `fe_search_ai_ajax_nonce` is public (localized to all visitors, for `nopriv` chat endpoints only); admin-only AJAX must verify `fe_search_ai_admin_nonce` (sent via `fe_search_ai_sync_obj.nonce`) and must also check `current_user_can( 'manage_options' )`
- Use `wp_send_json_success()` / `wp_send_json_error()` for AJAX responses
- Use Yoda conditions where appropriate (e.g., `0 === $var`)

### JavaScript

- Add JSDoc to all functions
- Comments in English
- Use `fetch()` for AJAX (no jQuery dependency)
- Always check DOM element existence before use

### CSS

- Use `.fe-search-ai-` prefix for all custom classes
- Follow WordPress admin UI conventions

## Critical Constraints

### AI API Integration

**Always handle API errors gracefully and provide user feedback.**

```php
// Example: Cohere Reranker error handling
try {
    $results = $reranker->rerank($query, $documents);
} catch ( Exception $e ) {
    error_log( 'Cohere Reranker error: ' . $e->getMessage() );
    return $original_results; // Fallback to original results
}
```

### Sync System

**Sync operations must be idempotent and handle interruptions gracefully.**

- Use batch processing for large content sets
- Implement progress tracking
- Support resume capability
- Log sync errors for debugging

### Encryption

**Sensitive data (API keys) must be encrypted before storage.**

```php
// Use Encryption_Helper for API keys
$encrypted = Encryption_Helper::encrypt( $api_key );
$decrypted = Encryption_Helper::decrypt( $encrypted );
```

- New values use libsodium `sodium_crypto_secretbox()` (XSalsa20-Poly1305) with a `feai:v2:` prefix; legacy AES-256-CBC values are decrypted transparently by trying every candidate key.
- Key material: `FE_SEARCH_AI_ENCRYPTION_KEY` constant → legacy `FE_AI_SEARCH_ENCRYPTION_KEY` (pre-rename constant) → `AUTH_KEY` fallback. Recommend the constant in docs/UI since AUTH_KEY rotation breaks stored ciphertext.
- `FE_Search_AI_Encryption_Helper::migrate_stored_secrets()` re-encrypts stored secrets on plugin upgrade; `sanitize_encrypted_secret()` also upgrades the format on save.
- Add-ons (e.g. Pro) can declare secret locations via the `fe_search_ai_migrate_secret_targets` filter (option name => list of key paths; `[]` = the option value itself, `'*'` = iterate all elements) or call `FE_Search_AI_Encryption_Helper::migrate_option_secrets()` directly.

## UI Structure

- **Admin Settings**: Tabs for General, Sync, License
- **Sync Progress**: Progress bar + real-time log
- **Log levels**: `info`, `success`, `warning`, `error`, `debug`

## Workflow Checklists

### Adding New AI Provider

1. Create provider class in `includes/core/`
2. Implement interface for consistency
3. Add settings fields in `includes/admin/class-fe-search-ai-settings.php`
4. Add error handling and fallback logic
5. Test with real API calls
6. Update documentation

### Modifying Sync Logic

1. Update sync hooks in `includes/core/class-fe-search-ai-sync-hooks.php`
2. Ensure batch processing is efficient
3. Add progress tracking
4. Test with large content sets
5. Verify resume capability works

### Debugging AI Search

1. Check API key configuration
2. Review error logs in `wp-content/debug.log`
3. Test API calls independently
4. Verify vector embeddings are generated correctly
5. Check reranking API responses

## Related Files

- `README.md` — Project overview and setup instructions
- `readme.txt` — WordPress.org readme
- `phpcs.xml.dist` — PHP CodeSniffer configuration
- `.gitattributes` — Git archive export rules for releases
- `test-release.sh` — Local release testing script

## Release Process

When preparing a release, update the canonical versioned files:

- `fe-search-ai.php` plugin header `Version` and `FE_SEARCH_AI_VERSION`
- `package.json` and `package-lock.json` `version`
- `readme.txt` `Stable tag` and changelog section
- `README.md` version badge and recent highlights if behavior changed
- `docs/changes.md` and `docs/ja/changes.md`
- `SECURITY.md` supported versions table
- `docs/README.md` current release and highlights
- `AGENT.md` and `.github/skills/SKILL.md` when architecture or troubleshooting guidance changes
- `test-release.sh` `TAG` and `ZIP_NAME`

Validation command sequence:

```bash
composer test
composer phpcs
npm ci
npm run lint
npm run build
./test-release.sh
git diff --check
```

Notes:

- Do not update `@since` tags globally just because the release version changed.
- Do not treat `composer.json` as a required release-version file unless it later adds a top-level `version` field.
- Ignore generated files under `test-release/`.

## GitHub Actions Workflows

- **ci.yml**: Code quality checks (push/PR)
- **release.yml**: Release ZIP creation and GitHub Release (tags), plus WordPress.org SVN deploy
- **dependency-review.yml**: Dependency vulnerability checks (PR)
- **deploy-staging.yml**: Staging/production deployment (optional, requires server)

Required GitHub Secrets for WordPress.org SVN deploy:

- `SVN_USERNAME`
- `SVN_PASSWORD`

Optional announcement integrations (announce job in release.yml, all opt-in):

- Runs on a self-hosted macOS runner (`runs-on: [self-hosted, macOS]`) because the company site blocks overseas IPs and GitHub-hosted runners run in Azure US regions
- Variables: `WP_BASE_URL` (company site URL), `WP_CATEGORY_ID` (fallback post category), `WP_JA_CATEGORY_ID` / `WP_EN_CATEGORY_ID` (per-language categories), `ENABLE_X_POST` (`true` to post to X; otherwise draft texts go to the job summary)
- Secrets: `WP_USERNAME` + `WP_APP_PASSWORD` (WordPress Application Password; creates JA/EN draft posts, linked via Polylang Pro REST `translations` field), `X_API_KEY`, `X_API_SECRET`, `X_ACCESS_TOKEN`, `X_ACCESS_TOKEN_SECRET` (X API OAuth 1.0a user context)
- Scripts: `.github/scripts/announce-release.sh`, `.github/scripts/post-x.mjs`
- Post title highlight: `.github/announce/<tag>.ja.txt` and `.github/announce/<tag>.en.txt` (single-line text created during release prep; appended after a pipe, omitted when absent). Use only user-facing changes — exclude internal items such as license server internals, deployment mechanics, or dependency bumps

## BM25 Keyword Search

- DB schema uses `fe_search_ai_vectors.keyword_token_count` and `fe_search_ai_keyword_index.term_frequency`.
- `SyncHandler` builds keyword index data during batch sync.
- `find_similar_chunks_via_keyword_index()` ranks results by BM25.
- Filters: `fe_search_ai_bm25_candidate_limit`, `fe_search_ai_bm25_k1`, `fe_search_ai_bm25_b`.
- Realtime indexing in `SyncHooks` stores the same metadata.
- Realtime indexing is queued (`fe_search_ai_sync_queue` option) and processed in the background by the `fe_search_ai_process_sync_queue` WP-Cron event, so `save_post` never blocks on embedding/summary API calls. Set `fe_search_ai_realtime_sync_background` to `false` to index synchronously.
- Automatic indexing triggers: `sync.realtime_sync` gates the `save_post` handler and defaults to on (pre-option behavior); `sync.import_sync` is opt-in and subscribes to the `fe_csv_import_export_import_batch_completed` action fired by FE CSV Import & Export. Removing deleted or unpublished posts from the index always runs regardless of these settings.

## GitHub Releases Updater

- `includes/update/class-fe-search-ai-github-update-checker.php` provides fallback plugin updates while WordPress.org approval is pending.
- Fetches `https://api.github.com/repos/firstelementjp/fe-search-ai/releases/latest`.
- Prefers release asset ZIPs matching `fe-search-ai(-version).zip`; falls back to `zipball_url`.
- Caches releases in `fe_search_ai_github_latest_release` for one hour.
- Can be disabled with the `fe_search_ai_enable_github_updates` filter (default `true`).
- Registered during `plugins_loaded` in `fe-search-ai.php`.

## Privacy / ZDR invariants

- Never add a Logger payload key that can carry prompt/response text; add such keys to `$forbidden_keys` instead.
- Any new endpoint that forwards conversation history to an AI provider must call `FE_Search_AI_Chat_Handler::sanitize_chat_history()`.
- Any new persistent table needs: a retention period, an admin delete action, an uninstall cleanup entry, and a row in the `docs/privacy.md` data processing map. Evaluation workflow notes must remain operator-entered metadata only; never copy conversation text into them automatically.
- Consent withdrawal, consent-record rotation, and administrative consent deletion must anonymize linked conversation text and remove `consent_record_id` before records are deleted.
- Administrative log surfaces are capability-separated: settings use `FE_Search_AI_Capabilities::manage_settings()`, report/log reads use `view_logs()`, conversation text requires `view_conversation_content()`, and CSV export requires `export_logs()`. Evaluation workflow mutations require `manage_evaluations()`. Keep new admin actions behind the narrowest applicable capability.
- Retrieval trace `query_hash` values are keyed HMAC-SHA256 hashes (`hash_hmac(..., wp_salt())`). Do not revert them to plain SHA-256 hashes of query text.
- Debug Mode expires automatically after 24 hours by default. Expiration and audit events use `FE_Search_AI_Logger::audit()` so they are retained even when Debug Mode is off.
- Related tests: `UninstallTest`, `RetrievalTraceRecorderTest`, `PrivacyPolicyTest`.

## Retrieval Trace Diagnostics

- Retrieval trace logs expose BM25, Qdrant, RRF, and Cohere scores.
- The Sync screen shows index health metrics and retrieval trace `source_counts`.
- If final trace items lack BM25, check whether `wp_fe_search_ai_vectors.keyword_token_count` is zero while `keyword_index` rows exist. Running **Rebuild Index** normally resolves this.
- Typical validation query: `店頭販売` should rank the expected post first/second after the index is rebuilt.

## Roadmap: Observability & Evaluation Loop

Goal: give site owners (and ourselves) enough material to run a measure → evaluate → improve loop for answer quality, presented as a graphical WordPress UI. The initial dashboard/drill-down implementation lives on `feature/observability-evaluation-loop`.

### Data foundation (done)

- Conversation logs (`fe_search_ai_logs`) carry `sequence_id` since Pro DB 1.4.0, so each conversation row joins deterministically to `fe_search_ai_system_logs` events and `fe_search_ai_retrieval_traces`/`_items` on the same key.
- Trace capture records per-candidate `scores`/`ranks`/`source` (BM25, Qdrant, RRF, Cohere) plus `query_hash`, `pipeline` flags, and `candidate_count` — ZDR-safe (no query text).
- Conversation logs already store `context_found`, `rating` (thumbs up/down), `purpose`, and consent-gated `question`/`answer`/`rewritten_query`.
- System logs are a per-request event timeline via `sequence_id` + `sequence_order` (rewrite, embedding, search, rerank, stream timings, fallback reasons).

### Implementation status

1. **Trace query layer** — implemented in `FE_Search_AI_Observability`: sequence-normalized system-event reads with legacy `extra_data` fallback, plus `get_trace_by_sequence_id()` and trace-item decoding.
2. **Drill-down UI** — implemented in the Pro Observability screen and linked from Pro System Logs sequence cells: retrieval pipeline breakdown, per-candidate score/rank table, consent-gated conversation detail, and the system-log event timeline for that `sequence_id`.
3. **Dashboard** — implemented in the Pro Observability screen: interaction volume, `context_found` rate, feedback distribution, error count, retrieval/external latency, retrieval traces, provider breakdown, storage purposes, and daily interaction trend.
4. **Evaluation workflow v1** — implemented: low-rated and context-missing interactions are surfaced from content-free metrics with conversation-log fallback, linked to sequence drill-down, and can be assigned review status/cause type/operator note. Dashboard filters aggregate workflow state, and cause-specific improvement links point to relevant settings. Replay/tuning actions and LLM-assisted suggestions remain future work.
5. **Future dashboard expansion** — provider-specific error/fallback rates, richer index-health aggregation, and replay/tuning workflows are still pending.

### Design constraints

- Keep ZDR invariants: traces keep hash-only query representation; conversation text stays consent-gated; drill-downs render server-side only (no new outbound data).
- The drill-down must respect existing retention periods — joined data may already be partially rotated.

## Roadmap: Cross-site / Multi-site RAG

Goal: allow a single chatbot experience to answer across sibling sites or subdomains, such as `example.jp`, `blog.example.jp`, and `store.example.jp`, without requiring users to know which site owns the information.

### Architecture options

1. **Federated retrieval** — each site keeps its own index and exposes a retrieval interface; a hub site fans out the query, normalizes the returned chunks, reranks them centrally, and generates one answer. This is the most compatible short-term direction because it preserves the current per-site plugin architecture.
2. **Central index** — all participating sites write tenant-tagged chunks/vectors to a shared Qdrant collection or central search service. This gives the cleanest cross-site ranking and lower retrieval latency, but requires globally unique tenant keys and point IDs, consistent embedding models, stronger deletion propagation, and a centralized keyword/BM25 strategy.
3. **Hub ingestion/crawler** — a central service pulls content through WordPress REST APIs, feeds, sitemaps, or custom connectors. This is the only realistic option when some properties are not WordPress or cannot run the plugin.
4. **WordPress multisite network mode** — when the subdomains are blogs inside one multisite network, a dedicated network-aware implementation can use blog IDs and network administration rather than remote APIs. Treat this as a separate deployment mode, not as a substitute for cross-install federation.
5. **Agentic tool routing** — for commerce and other dynamic data, do not rely only on embedded content. Product prices, stock, shipping, and order status should come from live APIs or MCP tools, while static policy/blog/corporate content remains RAG-backed.

### Current foundations and constraints

- Qdrant payloads already include `site_id`, `post_id`, `permalink`, `title`, and `content_snippet`, but `site_id` is only the numeric blog ID and is not globally unique across independent WordPress installs.
- Current Qdrant point IDs are derived from the local post ID and chunk index, so independent sites would collide in a shared collection. A tenant-aware UUID or hash is required before direct shared-collection writes are safe.
- Retrieval-time visibility validation currently checks post IDs against the current site's database. Remote-site chunks need a tenant-aware visibility/freshness model rather than local post lookups.
- BM25 is local to each site's WordPress database. Sharing Qdrant alone does not provide unified hybrid search; federation, centralized keyword indexing, or an external search engine is required.
- Pro already exposes MCP `site_search` and authenticated REST endpoints. A retrieval-only cross-site endpoint or MCP client/orchestrator is a natural foundation for a federated proof of concept.
- The `fe_search_ai_retrieved_chunks` filter is the short-term integration seam: remote chunks can be merged there before the existing central reranker runs.

### Likely implementation direction

- Start with a small federated-retrieval proof of concept involving two sites, server-to-server authentication, source labels, per-site/per-post caps, central reranking, and tenant-aware retrieval traces.
- Treat a central index as a later advanced deployment option when federated latency, ranking normalization, or operational complexity becomes limiting.
- Keep session continuity, source attribution, consent/versioning, retention, tenant-aware observability, and stale-content deletion as first-class design constraints.
- Do not expose server-to-server API tokens to browser clients. Browser embedding should use a same-site proxy, a centrally hosted iframe/widget, or a carefully designed public remote-embed mode.
