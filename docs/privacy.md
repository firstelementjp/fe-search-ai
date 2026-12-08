# Privacy and Data Handling

FE Search AI sends data to services selected by the site administrator. The **Privacy** settings tab shows the currently active recipients and storage settings.

> The text and settings provided by the plugin are general templates, not legal advice. Site administrators must review them for their actual configuration, users, industry, and applicable laws.

## Zero Data Retention (ZDR) posture

FE Search AI is designed so that the WordPress site itself does not retain visitor conversation content:

- Questions and answers are streamed to the visitor and are **not written to the database** in the default configuration (Free and Pro).
- Server-side records are limited to operational metadata: message lengths, timestamps, hashed identifiers, ranking scores, and error codes. Log payload keys that could carry prompt or response text are stripped before storage.
- Every retained record class has a configurable retention period enforced by a daily cron, an administrator delete action, and is removed on uninstall when **Delete Data on Uninstall** is enabled.
- The same masking and preprocessing pipeline applies to the chat UI, the Pro REST `/query` endpoint, and the Pro MCP endpoint.

ZDR on the **provider side** (for example, Anthropic or OpenAI not storing prompts and completions) is a contractual arrangement between the site operator and the provider. FE Search AI only uses request features that are eligible for such arrangements (the standard Messages / Chat Completions APIs with streaming; no batch, file, or stateful agent APIs), but enabling ZDR with the provider is the operator's responsibility. Some Anthropic models (Covered Models such as Claude Fable 5.1 / 5 and Claude Mythos 5.1 / 5) require 30-day retention and are not ZDR-eligible; choose an eligible model if you rely on a ZDR agreement.

## Data processing map

| Record                  | Where                                             | Contains                                                                  | Default          | Retention                                                                 | Delete                             |
| ----------------------- | ------------------------------------------------- | ------------------------------------------------------------------------- | ---------------- | ------------------------------------------------------------------------- | ---------------------------------- |
| Conversation content    | Not stored server-side                            | —                                                                         | —                | —                                                                         | —                                  |
| Browser session         | `sessionStorage`                                  | session ID, conversation history, feedback log IDs, optional analytics opt-out preference                        | On               | Until tab closes / clear history                                          | Chat menu                          |
| Consent token (Pro)     | `localStorage`                                    | token, version, purposes                                                  | Off              | Until withdrawn or version changes                                        | Chat privacy menu                  |
| System diagnostic logs  | `{prefix}fe_search_ai_system_logs`                | level, message, metadata (no prompt/response text), audit events                        | Off (Debug Mode) | `Log Retention (days)`, default 30                                        | Advanced → Delete System Logs      |
| Retrieval traces        | `{prefix}fe_search_ai_retrieval_traces`, `_items` | keyed HMAC-SHA256 of query, length, post IDs, scores                                | Off              | `Retrieval Trace Persistence`, default 30 days                            | Advanced → Delete Retrieval Traces |
| Conversation logs (Pro) | `{prefix}fe_search_ai_logs`                       | lengths and status (diagnostic) or masked text (analytics, when enabled) | Off              | Pro Privacy → Conversation log retention, default 7 days                  | Pro → Delete Conversation Logs     |
| Consent records (Pro)   | `{prefix}fe_search_ai_consents`                   | token hash, version, purposes, notice snapshot, timestamps                | Off              | Pro Privacy → consent record retention, default 180 days after revocation | Pro → Delete Consent Records       |
| Operational metrics (Pro) | `{prefix}fe_search_ai_interaction_metrics` | session/sequence IDs, lengths, provider, context status, rating | Off | Pro Privacy → operational metrics retention, default 90 days | Pro → Delete Operational Metrics |
| Evaluation workflow items (Pro) | `{prefix}fe_search_ai_evaluation_items` | sequence ID, review status, operator-selected cause, optional operator note, operator user IDs, timestamps | Off until an operator saves one | 180 days by default (`fe_search_ai_pro_evaluation_item_retention_days` filter) | Pro → Delete Evaluation Workflow Items |
| Rate-limit counters     | transients                                        | HMAC-SHA256 of IP (keyed with site salt), request count                   | On               | 1 hour (per IP), 1 day (global)                                           | Automatic                          |

## External endpoints

| Service                                            | Endpoint                                 | Receives visitor input     | When                                                                     |
| -------------------------------------------------- | ---------------------------------------- | -------------------------- | ------------------------------------------------------------------------ |
| OpenAI                                             | `api.openai.com`                         | Yes                        | Chat / embedding provider selected                                       |
| Google Gemini                                      | `generativelanguage.googleapis.com`      | Yes                        | Chat / embedding provider selected                                       |
| Anthropic Claude                                   | `api.anthropic.com`                      | Yes                        | Chat provider selected                                                   |
| Cohere Rerank                                      | `api.cohere.com`                         | Yes                        | Reranking enabled                                                        |
| Yahoo! JAPAN MA API                                | `jlp.yahooapis.jp`                       | Yes (query tokenization)   | Yahoo MA tokenizer selected                                              |
| Qdrant                                             | operator-configured host                 | Query vector only          | Qdrant vector store enabled                                              |
| GitHub API                                         | `api.github.com`                         | No                         | Update check (can be disabled with `fe_search_ai_enable_github_updates`) |
| DeepSeek / custom OpenAI-compatible endpoint (Pro) | `api.deepseek.com` / operator-configured | Yes                        | Pro chat provider selected                                               |
| FirstElement license server (Pro)                  | `download.firstelement.co.jp`            | No (site URL, license key) | Pro license validation / updates                                         |

## Required processing

To generate a response, the plugin may send the visitor's question, recent conversation history, and selected site context to the configured chat provider. When the Page Context feature is enabled, the title, URL, and content excerpts of the page the visitor is currently viewing are also sent; visitors can remove the "viewing" chip in the chat window to exclude the page. Search processing may also use an embedding provider, Yahoo! JAPAN Japanese MA API, Cohere Rerank, or Qdrant when enabled.

Free displays this processing as a persistent notice without blocking chat use. Pro can require acceptance of the site's Terms of Service before chat use.

## Browser storage

The frontend uses browser storage for:

- a random session identifier;
- conversation history for the current browser session;
- feedback log identifiers;
- a versioned consent token when Pro consent is enabled;
- a local analytics opt-out preference when notice-independent opt-out mode is enabled.

Visitors can clear local chat history from the chat settings menu. Pro visitors can also withdraw consent; withdrawal stops future consent-based recording and anonymizes consent-linked conversation text.

## Operational metrics

Pro can store content-free interaction metrics independently of conversation logs. Metrics include the random browser session ID, request sequence ID, provider, question/answer lengths, context-found status, feedback rating, timestamps, and the notice version. They intentionally do not include question text, answer text, prompts, retrieval text, IP addresses, or User-Agent strings. Metrics allow feedback and quality measurement even when conversation logging is disabled, and are governed by their own retention period (90 days by default).

## Optional conversation analytics

Pro administrators can choose how conversation-content analytics is authorized: disabled, visitor opt-in, visitor opt-out, or notice-based recording. Visitor opt-in remains the strictest mode. Opt-out and notice-based modes require the administrator to confirm that the site's privacy notice, retention period, operator visibility, external AI transfer disclosure, and personal-data warning are in place.

When analytics storage applies, only PII- and forbidden-word-masked question and answer text may be stored, along with the retrieval query rewritten from them when LLM query expansion ran for that turn. Rows also carry the analytics mode and notice version under which they were recorded. The plugin's masking is best-effort and does not replace an appropriate privacy policy or access controls. Visitors can change their analytics preference where the selected mode provides that control. Withdrawing all consent stops future consent-based recording, removes question, answer, and rewritten-query text from rows linked to that consent record, and unlinks those rows from the consent record. Automated withdrawal can only affect rows that carry a consent-record link; unlinked rows remain subject to their normal retention period. Content-free metrics are not conversation text and may be retained separately.

## Administrative access and audit events

Administrative access is capability-separated: plugin settings, log/report viewing, stored conversation-text viewing, and CSV export use distinct FE Search AI capabilities granted to administrators by default. Site owners may reassign or remove those capabilities through normal WordPress role management. CSV exports are recorded as audit events in the system diagnostic log with the exporting user ID, selected filters, result count, and whether conversation text was included; export audit events themselves do not include conversation text. Debug Mode expires automatically after 24 hours by default, and its automatic expiration is also recorded as an audit event.

## Evaluation workflow notes

Pro's Answer Quality Report lets operators record review status, a suspected cause type, and an optional note for a sequence. Notes are manually entered operational metadata; the plugin does not automatically copy question or answer text into them. Operators must not enter conversation text, personal data, credentials, or secrets in evaluation notes. Rows are deleted after 180 days by default, or earlier through the Pro data management controls.

## Diagnostic conversation summaries

Diagnostic conversation summaries are separate from analytics. They are disabled by default and require both Debug Mode and the dedicated diagnostic setting. They store operational metadata such as lengths and context status, not question or answer text. They are deleted after the configured conversation log retention period (7 days by default).

## Consent records

Pro stores an anonymous consent record containing a token hash, consent version, selected purposes, the displayed notice snapshot, and acceptance or revocation timestamps. It does not store IP addresses, User-Agent strings, session IDs, or conversation content in the consent table.

Revoked and obsolete records are deleted automatically after the configured retention period (180 days by default). Before consent records are rotated or administratively deleted, conversation rows still linked to them are anonymized and unlinked so deletion cannot leave consent-linked text behind. Conversation logs stored under diagnostic or analytics modes follow the separate conversation log retention setting (7 days by default).

## Suggested privacy-policy topics

A site-specific policy should identify:

1. the site operator and contact details;
2. enabled AI, embedding, tokenization, reranking, and vector services;
3. the data sent to each service and the purpose;
4. browser storage and server-side logging;
5. retention and deletion periods;
6. international transfers and processor terms;
7. how visitors can withdraw consent or request deletion;
8. restrictions on entering personal or third-party confidential information.
