<?php
/**
 * Contextual retrieval helpers.
 *
 * Improves retrieval quality for conversational queries in two ways:
 *
 * 1. Contextual query expansion: follow-up questions like "Is there a cheaper
 *    plan?" lose their subject. This class deterministically extracts entity
 *    candidates (Latin phrases, quoted terms, katakana runs, long kanji
 *    compounds) from recent conversation history and appends the missing ones
 *    to the retrieval query. The original question is still used for the LLM
 *    prompt; only the retrieval query is expanded.
 *
 * 2. Per-post chunk cap: limits how many chunks from a single post may occupy
 *    the candidate set fed to the reranker / prompt, so one irrelevant post
 *    cannot dominate the context window.
 *
 * @package    fe-search-ai
 * @subpackage Core
 */

namespace FESearchAI\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contextual retrieval helpers.
 *
 * @package fe-search-ai
 * @since 1.5.0
 */
class FE_Search_AI_Contextual_Retrieval {

	/**
	 * Maximum number of entity terms appended to the retrieval query.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	const DEFAULT_MAX_ENTITIES = 3;

	/**
	 * Number of recent history messages scanned for entity candidates.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	const DEFAULT_HISTORY_MESSAGES = 6;

	/**
	 * Maximum chunks kept per post in the retrieved candidate set.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	const DEFAULT_MAX_CHUNKS_PER_POST = 2;

	/**
	 * Decision: run the normal retrieval pipeline.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	const DECISION_RETRIEVE = 'retrieve';

	/**
	 * Decision: skip retrieval and answer directly (small talk).
	 *
	 * @since 1.5.0
	 * @var string
	 */
	const DECISION_ANSWER = 'answer';

	/**
	 * Decision: skip retrieval and ask the visitor to clarify the topic.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	const DECISION_CLARIFY = 'clarify';

	/**
	 * Returns the small talk phrase patterns merged from all i18n files.
	 *
	 * Each `includes/i18n/{locale}.php` file may declare a `small_talk` list
	 * of regular-expression alternatives. Patterns from every language are
	 * merged so a visitor's greeting is detected regardless of the site
	 * locale — mirroring how `injection_phrases` are combined.
	 *
	 * @since 1.5.0
	 * @return string[] Regex alternatives for small talk detection.
	 */
	private static function get_small_talk_patterns() {
		$patterns = [];
		$i18n_dir = FE_SEARCH_AI_PLUGIN_DIR . 'includes/i18n/';
		$files    = glob( $i18n_dir . '*.php' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				$lang_data = include $file;
				if ( ! empty( $lang_data['small_talk'] ) && is_array( $lang_data['small_talk'] ) ) {
					$patterns = array_merge( $patterns, $lang_data['small_talk'] );
				}
			}
		}

		return array_values( array_unique( array_map( 'strval', $patterns ) ) );
	}

	/**
	 * Default maximum document-frequency ratio for entity candidates.
	 *
	 * A candidate whose rarest lookup token appears in more than this
	 * fraction of indexed chunks is treated as ubiquitous site vocabulary
	 * rather than a topic anchor.
	 *
	 * @since 1.5.0
	 * @var float
	 */
	const DEFAULT_ENTITY_MAX_DOC_RATIO = 0.5;

	/**
	 * Returns the entity stop terms merged from all i18n files.
	 *
	 * Each `includes/i18n/{locale}.php` file may declare an
	 * `entity_stop_terms` list of generic terms that carry little entity
	 * value on their own ("plan", "service", "plugin" ...). Lists from every
	 * language are merged so visitor text is filtered regardless of the site
	 * locale, mirroring `small_talk` / `injection_phrases`.
	 *
	 * @since 1.5.0
	 * @return string[] Generic terms excluded from entity candidates.
	 */
	private static function get_entity_stop_terms() {
		$terms    = [];
		$i18n_dir = FE_SEARCH_AI_PLUGIN_DIR . 'includes/i18n/';
		$files    = glob( $i18n_dir . '*.php' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				$lang_data = include $file;
				if ( ! empty( $lang_data['entity_stop_terms'] ) && is_array( $lang_data['entity_stop_terms'] ) ) {
					$terms = array_merge( $terms, $lang_data['entity_stop_terms'] );
				}
			}
		}

		return array_values( array_unique( array_map( 'strval', $terms ) ) );
	}

	/**
	 * Register filter hooks.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function register() {
		add_filter( 'fe_search_ai_retrieved_chunks', [ __CLASS__, 'limit_chunks_per_post' ], 10, 2 );
	}

	/**
	 * Whether contextual query expansion is enabled.
	 *
	 * Defaults to enabled; the `advanced.contextual_query` setting can disable
	 * it, and the `fe_search_ai_contextual_query_enabled` filter overrides both.
	 *
	 * @since 1.5.0
	 * @param array $settings Plugin settings array (fe_search_ai_settings).
	 * @return bool
	 */
	public static function is_contextual_query_enabled( array $settings ) {
		$advanced      = isset( $settings['advanced'] ) && is_array( $settings['advanced'] ) ? $settings['advanced'] : [];
		$default_value = ! isset( $advanced['contextual_query'] ) || ! empty( $advanced['contextual_query'] );

		/**
		 * Filters whether contextual query expansion is enabled.
		 *
		 * @since 1.5.0
		 *
		 * @param bool  $default_value Effective value after the setting is read.
		 * @param array $settings      Plugin settings array.
		 */
		return (bool) apply_filters( 'fe_search_ai_contextual_query_enabled', $default_value, $settings );
	}

	/**
	 * Builds the retrieval query for a conversational question.
	 *
	 * Extracts entity candidates from recent history and appends those missing
	 * from the question so context-dependent follow-ups still anchor retrieval
	 * to the topic under discussion. Returns the original question unchanged
	 * when disabled, when history is empty, or when no new entities are found.
	 *
	 * @since 1.5.0
	 * @param string $question Sanitized user question.
	 * @param array  $history  Sanitized conversation history (role/content pairs).
	 * @param array  $settings Plugin settings array.
	 * @return string The query to use for context retrieval.
	 */
	public static function build_retrieval_query( $question, array $history, array $settings ) {
		$question  = (string) $question;
		$entities  = [];
		$retrieval = $question;

		if ( '' !== $question && ! empty( $history ) && self::is_contextual_query_enabled( $settings ) ) {

			// The frontend echoes the current question inside the history
			// payload; strip it so "previous turn" helpers see only real
			// prior context. The original $history is still passed to the
			// retrieval-query filter unchanged.
			$prior_history = self::history_without_current( $history, $question );

			/**
			 * Filters how many recent history messages are scanned for entities.
			 *
			 * @since 1.5.0
			 *
			 * @param int    $messages Default message count (6).
			 * @param string $question User question.
			 */
			$message_limit = (int) apply_filters( 'fe_search_ai_contextual_query_history_messages', self::DEFAULT_HISTORY_MESSAGES, $question );
			if ( $message_limit <= 0 ) {
				$message_limit = self::DEFAULT_HISTORY_MESSAGES;
			}

			$question_has_entities = ! empty( self::extract_entities( $question ) );
			$entity_pool           = self::collect_history_entities( array_slice( $prior_history, -$message_limit ) );
			$scored                = [];
			foreach ( $entity_pool as $key => $entry ) {
				// Entities that only appear in assistant questions are "offered"
				// topics (clarify suggestions). They anchor the query only when
				// the user's question brings no entity of its own — a vague
				// reply like "教えて" means accepting the offer, while a
				// question carrying its own entity is a new direction the
				// suggestions must not contaminate.
				$offered_only = 0 === $entry['user'] && 0 === $entry['assistant'] && $entry['offered'] > 0;
				if ( $question_has_entities && $offered_only ) {
					continue;
				}
				$scored[ $key ] = [
					'term'   => $entry['term'],
					'score'  => ( 2 * $entry['user'] ) + $entry['assistant'] + $entry['offered'],
					'length' => $entry['length'],
				];
			}

			// An entity-free question ("教えて", "もっと安いのは？") carries
			// little retrieval signal on its own, so the most recent substantive
			// user message is appended as the query base. Pure filler replies
			// ("特に希望なし") are dropped entirely: their tokens ("特に",
			// "希望", "なし") index-match generic content and would pull the
			// expanded query away from the topic under discussion.
			$base = $question;
			if ( ! $question_has_entities ) {
				$last_user = self::last_user_message_text( array_slice( $prior_history, -$message_limit ) );
				if ( '' !== $last_user ) {
					$base = self::question_is_filler( $question )
						? $last_user
						: trim( $question . ' ' . $last_user );
				}
			}

			// Drop entities already present in the question.
			foreach ( array_keys( $scored ) as $key ) {
				if ( false !== mb_stripos( $question, $scored[ $key ]['term'] ) ) {
					unset( $scored[ $key ] );
				}
			}

			if ( ! empty( $scored ) ) {
				usort(
					$scored,
					function ( $a, $b ) {
						if ( $a['score'] !== $b['score'] ) {
							return $b['score'] - $a['score'];
						}
						return $b['length'] - $a['length'];
					}
				);

				/**
				 * Filters the maximum number of entity terms appended to the query.
				 *
				 * @since 1.5.0
				 *
				 * @param int    $max_entities Default maximum (3).
				 * @param string $question     User question.
				 */
				$max_entities = (int) apply_filters( 'fe_search_ai_contextual_query_max_entities', self::DEFAULT_MAX_ENTITIES, $question );
				if ( $max_entities < 0 ) {
					$max_entities = self::DEFAULT_MAX_ENTITIES;
				}

				if ( $max_entities > 0 ) {
					$entities  = array_map(
						function ( $item ) {
							return $item['term'];
						},
						array_slice( $scored, 0, $max_entities )
					);
					$retrieval = trim( $base . ' ' . implode( ' ', $entities ) );
				} else {
					$retrieval = $base;
				}
			} else {
				$retrieval = $base;
			}
		}

		/**
		 * Filters the expanded retrieval query before it is used for search.
		 *
		 * Fires on every retrieve decision — including when no entities were
		 * appended or contextual expansion is disabled — so model-based
		 * rewriters (e.g. the Pro LLM query expansion) can replace the
		 * deterministic result unconditionally.
		 *
		 * @since 1.5.0
		 *
		 * @param string   $retrieval Expanded query (or the original question).
		 * @param string   $question  Original user question.
		 * @param string[] $entities  Entity terms that were appended.
		 * @param array    $history   Sanitized conversation history.
		 */
		return (string) apply_filters( 'fe_search_ai_contextual_retrieval_query', $retrieval, $question, $entities, $history );
	}

	/**
	 * Decides how a question should be handled before retrieval runs.
	 *
	 * The gate is intentionally coarse: skipping retrieval is destructive,
	 * so it only fires on high-precision signals. Heuristic order:
	 * 1. Small talk (greetings, thanks, acknowledgements) -> answer directly.
	 * 2. Pure-filler questions ("教えて", "特に希望なし") -> ask the visitor
	 *    to clarify, unless the previous assistant turn was already a
	 *    clarifying question or an earlier user message carries a topic
	 *    contextual expansion can anchor retrieval to.
	 * 3. Everything else -> run retrieval.
	 *
	 * Finer-grained judgment (vague but non-filler questions) is delegated
	 * to external decision models via the `fe_search_ai_retrieval_decision`
	 * filter, e.g. TypeSafe's Jev.
	 *
	 * @since 1.5.0
	 * @param string $question Sanitized user question.
	 * @param array  $history  Sanitized conversation history.
	 * @param array  $settings Plugin settings array.
	 * @return string One of the DECISION_* constants, or a custom intent
	 *                slug supplied by the decision filter.
	 */
	public static function decide( $question, array $history, array $settings ) {
		$details = self::decide_with_details( $question, $history, $settings );
		return $details['decision'];
	}

	/**
	 * Decides how a question should be handled, with diagnostic details.
	 *
	 * Same decision logic as decide() but also returns the signals used,
	 * so callers can log safe metadata explaining why a turn retrieved,
	 * answered, or asked for clarification. Entity counts are still
	 * computed for diagnostics and for external decision models reading
	 * $details, but the verdict itself only depends on whether the
	 * question carries any retrievable (non-filler) content.
	 *
	 * @since 1.5.0
	 * @param string $question Sanitized user question.
	 * @param array  $history  Sanitized conversation history.
	 * @param array  $settings Plugin settings array.
	 * @return array {
	 *     decision, reason (small_talk|content|prior_context|clarify_guard|
	 *     filler_question|empty_question|filter_override), heuristic_decision,
	 *     heuristic_reason, question_entity_count, history_entity_count,
	 *     offered_entity_count, question_is_filler
	 * }.
	 */
	public static function decide_with_details( $question, array $history, array $settings ) {
		$question          = (string) $question;
		$decision          = self::DECISION_RETRIEVE;
		$reason            = 'empty_question';
		$question_entities = [];
		$history_entities  = [];
		$offered_count     = 0;
		$is_filler         = false;

		if ( '' !== $question ) {
			if ( self::is_small_talk( $question ) ) {
				$decision = self::DECISION_ANSWER;
				$reason   = 'small_talk';
			} else {
				// Strip the echoed current question the frontend appends
				// to the history payload so prior-context signals only
				// reflect real earlier turns.
				$prior_history     = self::history_without_current( $history, $question );
				$question_entities = self::extract_entities( $question );
				$entity_pool       = self::collect_history_entities( array_slice( $prior_history, -self::DEFAULT_HISTORY_MESSAGES ) );
				$history_entities  = array_values(
					array_map(
						function ( $entry ) {
							return $entry['term'];
						},
						$entity_pool
					)
				);
				$offered_count     = count(
					array_filter(
						$entity_pool,
						function ( $entry ) {
							return 0 === $entry['user'] && 0 === $entry['assistant'] && $entry['offered'] > 0;
						}
					)
				);
				$is_filler         = self::question_is_filler( $question );
				if ( ! $is_filler ) {
					// Any non-filler content is a retrieval signal; finer
					// "is this specific enough" judgment is left to
					// external decision models.
					$reason = 'content';
				} elseif ( self::last_assistant_was_clarifying( $prior_history ) ) {
					// A filler reply to an assistant question is treated as
					// an answer to that question, not a new vague topic.
					$reason = 'clarify_guard';
				} elseif ( self::has_substantive_user_message( $prior_history ) ) {
					// A vague follow-up after a substantive user message is
					// anchored by contextual query expansion, so retrieval
					// still runs.
					$reason = 'prior_context';
				} else {
					$decision = self::DECISION_CLARIFY;
					$reason   = 'filler_question';
				}
			}
		}

		/**
		 * Filters the retrieval decision for the current question.
		 *
		 * External decision models (e.g. TypeSafe Jev) can hook here to replace
		 * the heuristic result.
		 *
		 * @since 1.5.0
		 *
		 * @param string $decision One of the DECISION_* constants, or a custom
		 *                         intent slug (e.g. `stats`) when a behavior
		 *                         provider is registered via
		 *                         `fe_search_ai_retrieval_intent_behavior`.
		 * @param string $question Sanitized user question.
		 * @param array  $history  Sanitized conversation history.
		 * @param array  $settings Plugin settings array.
		 * @param array  $details  Heuristic details (reason, entity counts)
		 *                         a decision model can use as input features.
		 */
		$heuristic      = $decision;
		$heuristic_name = $reason;
		$details        = [
			'reason'                => $reason,
			'question_entity_count' => count( $question_entities ),
			'history_entity_count'  => count( $history_entities ),
			'offered_entity_count'  => $offered_count,
			'question_is_filler'    => $is_filler,
		];

		$decision = (string) apply_filters( 'fe_search_ai_retrieval_decision', $decision, $question, $history, $settings, $details );

		// Custom intent slugs pass through so future agentic routes (stats,
		// site_info, ...) can be handled by external behavior providers;
		// anything unparseable still falls back to retrieval.
		if ( ! in_array( $decision, [ self::DECISION_RETRIEVE, self::DECISION_ANSWER, self::DECISION_CLARIFY ], true ) ) {
			$decision = preg_match( '/^[a-z][a-z0-9_]*$/', $decision ) ? $decision : self::DECISION_RETRIEVE;
		}

		if ( $decision !== $heuristic ) {
			$reason = 'filter_override';
		}

		return [
			'decision'              => $decision,
			'reason'                => $reason,
			'heuristic_decision'    => $heuristic,
			'heuristic_reason'      => $heuristic_name,
			'question_entity_count' => count( $question_entities ),
			'history_entity_count'  => count( $history_entities ),
			'offered_entity_count'  => $offered_count,
			'question_is_filler'    => $is_filler,
		];
	}

	/**
	 * Resolves what a decision intent should do in the chat pipeline.
	 *
	 * Built-in intents map to retrieve / answer / clarify behavior. Future
	 * agentic intents (e.g. a `stats` intent returning aggregate counts, or
	 * `site_info` answering from site profile data) can register their own
	 * behavior without touching core code.
	 *
	 * @since 1.5.0
	 * @param string $decision Decision intent slug.
	 * @param string $question Sanitized user question.
	 * @param array  $history  Sanitized conversation history.
	 * @param array  $settings Plugin settings array.
	 * @return array { retrieve: bool, instruction: string }.
	 */
	public static function resolve_intent_behavior( $decision, $question, array $history, array $settings ) {
		// Unknown/custom intents default to retrieval so an unhandled slug
		// degrades to the pre-gating behavior rather than a silent no-context
		// answer.
		$behavior = [
			'retrieve'    => ! in_array( $decision, [ self::DECISION_ANSWER, self::DECISION_CLARIFY ], true ),
			'instruction' => self::DECISION_CLARIFY === $decision ? self::get_clarify_instruction() : '',
		];

		/**
		 * Filters the pipeline behavior for a retrieval decision intent.
		 *
		 * Custom intents returned via `fe_search_ai_retrieval_decision`
		 * (e.g. from an external decision model) can define their behavior
		 * here: whether the retrieval pipeline runs and which per-turn
		 * instruction is appended to the system prompt.
		 *
		 * @since 1.5.0
		 *
		 * @param array  $behavior { retrieve: bool, instruction: string }.
		 * @param string $decision Decision intent slug.
		 * @param string $question Sanitized user question.
		 * @param array  $history  Sanitized conversation history.
		 * @param array  $settings Plugin settings array.
		 */
		$behavior = (array) apply_filters( 'fe_search_ai_retrieval_intent_behavior', $behavior, $decision, $question, $history, $settings );

		return [
			'retrieve'    => ! empty( $behavior['retrieve'] ),
			'instruction' => isset( $behavior['instruction'] ) ? (string) $behavior['instruction'] : '',
		];
	}

	/**
	 * Whether the question is small talk that needs no retrieval context.
	 *
	 * Matches the normalized question (lowercased, punctuation trimmed)
	 * against a list of greeting/thanks/acknowledgement patterns.
	 *
	 * @since 1.5.0
	 * @param string $question Sanitized user question.
	 * @return bool
	 */
	public static function is_small_talk( $question ) {
		$normalized = mb_strtolower( trim( (string) $question ) );
		// Strip trailing punctuation and emoji-ish marks so "こんにちは！" matches.
		$normalized = preg_replace( '/[\s!！?？.。．〜～…、,]+$/u', '', $normalized );
		if ( '' === $normalized ) {
			return false;
		}

		/**
		 * Filters the small talk phrase patterns.
		 *
		 * Each entry is used as a regular-expression alternative and must
		 * match the whole normalized question.
		 *
		 * @since 1.5.0
		 *
		 * @param string[] $patterns Default patterns.
		 * @param string   $question Normalized question text.
		 */
		$patterns = (array) apply_filters( 'fe_search_ai_small_talk_patterns', self::get_small_talk_patterns(), $normalized );
		if ( empty( $patterns ) ) {
			return false;
		}

		return (bool) preg_match( '/^(?:' . implode( '|', $patterns ) . ')$/u', $normalized );
	}

	/**
	 * Returns the instruction appended to the system prompt in clarify mode.
	 *
	 * Explains that retrieval was intentionally skipped so the model does not
	 * follow the generic "say the information was not found" rule against an
	 * empty Search Results section.
	 *
	 * @since 1.5.0
	 * @return string
	 */
	public static function get_clarify_instruction() {
		$instruction = "\n\n## Current Turn Instruction\n" .
			'The user\'s question does not specify what product, page, or topic it refers to, so no site search was performed for this turn. ' .
			'Do NOT attempt to answer it yet, and do NOT say the information was not found or is unavailable — ' .
			'the Search Results section is empty only because retrieval was intentionally skipped, not because the answer is missing. ' .
			'Reply with a short question asking what they would like to know about, and suggest one or two likely topics if helpful.';

		/**
		 * Filters the instruction injected into the system prompt when the
		 * retrieval decision is `clarify`.
		 *
		 * @since 1.5.0
		 *
		 * @param string $instruction Default instruction text.
		 */
		return (string) apply_filters( 'fe_search_ai_clarify_instruction', $instruction );
	}

	/**
	 * Collects history entities with per-source occurrence counts.
	 *
	 * Each entity records how often it appeared in user turns, in
	 * declarative assistant turns, and in question-form assistant turns
	 * ("offered" topics such as clarify suggestions). The distinction lets
	 * callers keep offered entities as anchors for vague replies while
	 * dropping them when the user steers to a new direction.
	 *
	 * @since 1.5.0
	 * @param array $messages History messages to scan (already sliced).
	 * @return array Map of lowercase term => { term, user, assistant, offered, length }.
	 */
	private static function collect_history_entities( array $messages ) {
		$entities = [];
		$contents = [];
		$metas    = [];
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) || empty( $message['content'] ) || ! is_string( $message['content'] ) ) {
				continue;
			}
			$role       = isset( $message['role'] ) ? (string) $message['role'] : '';
			$contents[] = $message['content'];
			$metas[]    = [
				'from_user'  => 'user' === $role,
				'from_offer' => 'assistant' === $role && self::text_is_question( $message['content'] ),
			];
		}

		// Entities are extracted in one batched call so Japanese texts share
		// a single tokenizer request.
		$extracted = self::extract_entities_many( $contents );
		foreach ( $extracted as $i => $terms ) {
			$from_user  = $metas[ $i ]['from_user'];
			$from_offer = $metas[ $i ]['from_offer'];
			foreach ( $terms as $entity ) {
				$key = mb_strtolower( $entity );
				if ( ! isset( $entities[ $key ] ) ) {
					$entities[ $key ] = [
						'term'      => $entity,
						'user'      => 0,
						'assistant' => 0,
						'offered'   => 0,
						'length'    => mb_strlen( $entity ),
					];
				}
				if ( $from_user ) {
					++$entities[ $key ]['user'];
				} elseif ( $from_offer ) {
					++$entities[ $key ]['offered'];
				} else {
					++$entities[ $key ]['assistant'];
				}
			}
		}
		return $entities;
	}

	/**
	 * Whether a text reads as a question.
	 *
	 * Matches interrogative markers anywhere in the message, not only at
	 * the end, so mixed statements like "知りたいですか？たとえば…" still
	 * count as questions.
	 *
	 * @since 1.5.0
	 * @param string $content Message text.
	 * @return bool
	 */
	private static function text_is_question( $content ) {
		return (bool) preg_match( '/[?？]|ですか|ますか|でしょうか|お聞かせ|教えて(?:ください)?/u', (string) $content );
	}

	/**
	 * Whether a question consists only of filler/vague terms.
	 *
	 * Used to drop pure-filler replies ("特に希望なし", "教えて", "うん")
	 * from the expanded retrieval query so their tokens do not pollute
	 * keyword and vector search. A question that retains any content
	 * after filler removal ("もっと安いのは？") keeps contributing to the
	 * query base.
	 *
	 * @since 1.5.0
	 * @param string $question Sanitized user question.
	 * @return bool
	 */
	private static function question_is_filler( $question ) {
		$rest = (string) $question;
		$rest = preg_replace( '/[\s　、。,.!！?？〜~…・「」『』\'"]/u', '', $rest );
		if ( '' === $rest ) {
			return true;
		}

		/**
		 * Filters the filler terms stripped when detecting vague replies.
		 *
		 * @since 1.5.0
		 *
		 * @param string[] $terms    Filler terms.
		 * @param string   $question Original user question.
		 */
		$terms = (array) apply_filters( 'fe_search_ai_contextual_query_weak_reply_terms', self::get_weak_reply_terms(), $question );
		usort(
			$terms,
			function ( $a, $b ) {
				return mb_strlen( (string) $b ) - mb_strlen( (string) $a );
			}
		);
		foreach ( $terms as $term ) {
			$term = (string) $term;
			if ( '' !== $term ) {
				$rest = str_replace( $term, '', $rest );
			}
		}

		// Single leftover characters cannot anchor a search meaningfully.
		return mb_strlen( $rest ) < 2;
	}

	/**
	 * Returns the filler terms merged from all i18n files.
	 *
	 * Each `includes/i18n/{locale}.php` file may declare a `weak_reply_terms`
	 * list of filler/vague terms that carry no search intent ("教えて",
	 * "特に希望なし", ...). Lists from every language are merged so visitor
	 * text is filtered regardless of the site locale, mirroring
	 * `small_talk` / `entity_stop_terms`.
	 *
	 * @since 1.5.0
	 * @return string[] Filler terms stripped when detecting vague replies.
	 */
	private static function get_weak_reply_terms() {
		$terms    = [];
		$i18n_dir = FE_SEARCH_AI_PLUGIN_DIR . 'includes/i18n/';
		$files    = glob( $i18n_dir . '*.php' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				$lang_data = include $file;
				if ( ! empty( $lang_data['weak_reply_terms'] ) && is_array( $lang_data['weak_reply_terms'] ) ) {
					$terms = array_merge( $terms, $lang_data['weak_reply_terms'] );
				}
			}
		}

		return array_values( array_unique( array_map( 'strval', $terms ) ) );
	}

	/**
	 * Drops the trailing history entry when it echoes the current question.
	 *
	 * The frontend pushes the question into session history before sending
	 * the request, so the payload's last user message is always the current
	 * question itself. Helpers scanning for "previous" turns must not treat
	 * it as prior context, otherwise a vague question would anchor the
	 * query to its own filler text instead of the last substantive user
	 * message.
	 *
	 * @since 1.5.0
	 * @param array  $history  Sanitized conversation history.
	 * @param string $question Current user question.
	 * @return array History with an echoed current question removed.
	 */
	private static function history_without_current( array $history, $question ) {
		$last = end( $history );
		if ( is_array( $last )
			&& 'user' === ( $last['role'] ?? '' )
			&& isset( $last['content'] )
			&& is_string( $last['content'] )
			&& trim( $last['content'] ) === trim( (string) $question )
		) {
			array_pop( $history );
		}
		return $history;
	}

	/**
	 * Returns the most recent user message content for query-base expansion.
	 *
	 * @since 1.5.0
	 * @param array $history Sanitized conversation history.
	 * @return string Last user message text (max 200 chars), or ''.
	 */
	private static function last_user_message_text( array $history ) {
		for ( $i = count( $history ) - 1; $i >= 0; --$i ) {
			$message = $history[ $i ];
			if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? '' ) || empty( $message['content'] ) || ! is_string( $message['content'] ) ) {
				continue;
			}
			return mb_substr( trim( $message['content'] ), 0, 200 );
		}
		return '';
	}

	/**
	 * Whether the history contains at least one substantive user message.
	 *
	 * A message counts as substantive when it carries retrievable content:
	 * not empty, not small talk, and not pure filler. Used by the decision
	 * gate so a vague follow-up ("教えて", "特に希望なし") still retrieves
	 * when an earlier user turn established the topic.
	 *
	 * @since 1.5.0
	 * @param array $history Sanitized conversation history.
	 * @return bool
	 */
	private static function has_substantive_user_message( array $history ) {
		foreach ( $history as $message ) {
			if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			$content = isset( $message['content'] ) && is_string( $message['content'] ) ? trim( $message['content'] ) : '';
			if ( '' === $content ) {
				continue;
			}
			if ( ! self::is_small_talk( $content ) && ! self::question_is_filler( $content ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the last assistant message looks like a clarifying question.
	 *
	 * Used to avoid asking for clarification twice in a row when the visitor
	 * answers with entity-free text such as "うん".
	 *
	 * @since 1.5.0
	 * @param array $history Sanitized conversation history.
	 * @return bool
	 */
	private static function last_assistant_was_clarifying( array $history ) {
		for ( $i = count( $history ) - 1; $i >= 0; --$i ) {
			$message = $history[ $i ];
			if ( ! is_array( $message ) || 'assistant' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			$content = isset( $message['content'] ) && is_string( $message['content'] ) ? trim( $message['content'] ) : '';
			if ( '' === $content ) {
				return false;
			}
			// Any interrogative marker in the latest assistant turn counts as
			// a clarifying question, including "question + suggestion" shapes
			// that end with a statement.
			return self::text_is_question( $content );
		}
		return false;
	}

	/**
	 * Extracts entity candidates from free text deterministically.
	 *
	 * Candidates come from quoted spans, Latin phrases that contain an
	 * uppercase letter or digit, and — for Japanese text — morphemes
	 * produced by the configured tokenizer (TinySegmenter or the Yahoo MA
	 * API, following the same setting as the keyword index). Stop words
	 * from the shared i18n lists and the entity-specific stop terms are
	 * removed. When no Japanese tokenizer is available, katakana runs and
	 * kanji compounds of two or more characters serve as the fallback.
	 *
	 * @since 1.5.0
	 * @param string $text Source text.
	 * @return string[] Unique candidate terms in order of appearance.
	 */
	public static function extract_entities( $text ) {
		$result = self::extract_entities_many( [ $text ] );
		return $result[0] ?? [];
	}

	/**
	 * Extracts entity candidates from multiple texts in one batch.
	 *
	 * Japanese texts are tokenized in a single batched call so the Yahoo MA
	 * path costs only one API request per batch regardless of message
	 * count, honoring the API's rate limit.
	 *
	 * @since 1.5.0
	 * @param string[] $texts Source texts.
	 * @return array Token lists aligned with the input order.
	 */
	public static function extract_entities_many( array $texts ) {
		$texts = array_map( 'strval', $texts );

		/**
		 * Filters the generic stop terms removed from entity candidates.
		 *
		 * The default list merges the entity-specific stop terms with the
		 * shared `stop_words` dictionaries from every i18n file, so the
		 * `fe_search_ai_stop_words` filter (e.g. Pro custom stop words)
		 * applies here as well.
		 *
		 * @since 1.5.0
		 *
		 * @param string[] $stop_terms Default stop terms.
		 * @param string   $text       Source text ('' for batched calls).
		 */
		$stop_terms = (array) apply_filters(
			'fe_search_ai_contextual_query_stop_terms',
			array_merge( self::get_entity_stop_terms(), self::get_weak_reply_terms(), FE_Search_AI_Tokenizer::stop_terms_all_locales() ),
			''
		);
		$stop_map   = [];
		foreach ( $stop_terms as $term ) {
			$stop_map[ mb_strtolower( (string) $term ) ] = true;
		}

		// Collect Japanese texts for one batched tokenizer call.
		$ja_indexes = [];
		foreach ( $texts as $i => $text ) {
			if ( '' !== $text && preg_match( '/[\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}]/u', $text ) ) {
				$ja_indexes[] = $i;
			}
		}
		$ja_tokens      = [];
		$tokenizer_live = FE_Search_AI_Tokenizer::ja_tokenizer_available();
		if ( $tokenizer_live && ! empty( $ja_indexes ) ) {
			$ja_tokens = FE_Search_AI_Tokenizer::tokenize_ja_many(
				array_map(
					function ( $i ) use ( $texts ) {
						return $texts[ $i ];
					},
					$ja_indexes
				)
			);
		}

		$per_text = [];
		foreach ( $texts as $i => $text ) {
			$candidates = [];
			if ( '' !== $text ) {
				// Quoted spans: 「...」, 『...』, “...”, "...".
				if ( preg_match_all( '/[「『“"]([^」』”"]{2,40})[」』”"]/u', $text, $matches ) ) {
					foreach ( $matches[1] as $quoted ) {
						$quoted = trim( $quoted );
						if ( '' !== $quoted ) {
							$candidates[] = $quoted;
						}
					}
				}

				// Latin phrases: keep runs containing an uppercase letter or
				// digit so brand names like "FE Search AI Pro" survive while
				// plain English sentence text is dropped.
				if ( preg_match_all( '/[A-Za-z0-9][A-Za-z0-9+&._-]*(?:\s+[A-Za-z0-9+&._-]+)*/u', $text, $matches ) ) {
					foreach ( $matches[0] as $phrase ) {
						$phrase = self::trim_latin_phrase( $phrase );
						if ( '' !== $phrase && mb_strlen( $phrase ) >= 3 && preg_match( '/[A-Z0-9]/', $phrase ) ) {
							$candidates[] = $phrase;
						}
					}
				}

				$ja_pos = array_search( $i, $ja_indexes, true );
				if ( false !== $ja_pos ) {
					$tokens = $ja_tokens[ $ja_pos ] ?? [];
					if ( ! empty( $tokens ) ) {
						foreach ( $tokens as $token ) {
							if ( mb_strlen( $token ) <= 1 ) {
								continue;
							}
							// Tokens ending in hiragana are verb/adjective
							// stems or pure-hiragana words ("教え", "知り",
							// "安い", "もっと"); they carry no topical
							// entity value for search anchoring.
							if ( preg_match( '/[ぁ-ゖ]$/u', $token ) ) {
								continue;
							}
							$candidates[] = $token;
						}
					} else {
						// Tokenizer unavailable or returned nothing: fall
						// back to katakana runs and kanji compounds.
						if ( preg_match_all( '/[ァ-ヶー]{3,}/u', $text, $matches ) ) {
							foreach ( $matches[0] as $katakana ) {
								$candidates[] = $katakana;
							}
						}
						if ( preg_match_all( '/[一-龯々]{2,}/u', $text, $matches ) ) {
							foreach ( $matches[0] as $kanji ) {
								$candidates[] = $kanji;
							}
						}
					}
				}
			}

			$unique = [];
			foreach ( $candidates as $candidate ) {
				$key = mb_strtolower( $candidate );
				if ( isset( $stop_map[ $key ] ) || isset( $unique[ $key ] ) ) {
					continue;
				}
				// A candidate contained inside a longer stop term (e.g.
				// "採用" inside the custom stop word "中途採用") is dropped
				// so compound stop terms still apply after the tokenizer
				// splits them into morphemes.
				$contained = false;
				foreach ( $stop_terms as $stop_term ) {
					$stop_key = mb_strtolower( (string) $stop_term );
					if ( mb_strlen( $stop_key ) > mb_strlen( $key ) && false !== mb_strpos( $stop_key, $key ) ) {
						$contained = true;
						break;
					}
				}
				if ( $contained ) {
					continue;
				}
				$unique[ $key ] = $candidate;
			}
			$per_text[ $i ] = array_values( $unique );
		}

		// Run the document-frequency check once over the union of all
		// candidates instead of once per text.
		$union = [];
		foreach ( $per_text as $list ) {
			foreach ( $list as $candidate ) {
				$union[ mb_strtolower( $candidate ) ] = $candidate;
			}
		}
		$kept = array_fill_keys( array_map( 'mb_strtolower', self::filter_common_terms( array_values( $union ) ) ), true );

		foreach ( $per_text as $i => $list ) {
			$per_text[ $i ] = array_values(
				array_filter(
					$list,
					function ( $candidate ) use ( $kept ) {
						return isset( $kept[ mb_strtolower( $candidate ) ] );
					}
				)
			);
		}

		return array_values( $per_text );
	}

	/**
	 * Drops candidates that are ubiquitous across the indexed content.
	 *
	 * A static stop list cannot know which words are generic on a given site
	 * ("job" on a job board, "recipe" on a cooking site). This filter
	 * measures each candidate against the BM25 keyword index instead: the
	 * candidate is dropped when even its rarest lookup token appears in more
	 * than `fe_search_ai_entity_max_doc_ratio` of indexed chunks. Terms the
	 * index does not know are kept, so a missing or empty index disables the
	 * check entirely.
	 *
	 * @since 1.5.0
	 * @param string[] $candidates Entity candidates after stop-term removal.
	 * @return string[] Candidates that are discriminating enough to keep.
	 */
	private static function filter_common_terms( array $candidates ) {
		if ( empty( $candidates ) ) {
			return $candidates;
		}

		/**
		 * Filters the maximum document-frequency ratio for entity candidates.
		 *
		 * A candidate is dropped when its rarest lookup token appears in more
		 * than this fraction of indexed chunks. Values outside (0, 1] disable
		 * the check.
		 *
		 * @since 1.5.0
		 *
		 * @param float $ratio Default maximum ratio (0.5).
		 */
		$ratio = (float) apply_filters( 'fe_search_ai_entity_max_doc_ratio', self::DEFAULT_ENTITY_MAX_DOC_RATIO );
		if ( $ratio <= 0 || $ratio > 1 ) {
			return $candidates;
		}

		$lookup_terms = [];
		foreach ( $candidates as $candidate ) {
			foreach ( self::entity_lookup_tokens( $candidate ) as $token ) {
				$lookup_terms[ $token ] = true;
			}
		}
		$lookup_terms = array_keys( $lookup_terms );

		$stats = [
			'total_chunks' => self::get_indexed_chunk_count(),
			'frequencies'  => self::get_term_document_frequencies( $lookup_terms ),
		];

		/**
		 * Filters the document-frequency statistics used to detect ubiquitous
		 * entity candidates.
		 *
		 * Mainly intended for tests and for hosts that maintain the keyword
		 * index outside the default table.
		 *
		 * @since 1.5.0
		 *
		 * @param array    $stats        Array with `total_chunks` (int) and
		 *                               `frequencies` (token => document count).
		 * @param string[] $lookup_terms Normalized tokens being looked up.
		 */
		$stats = (array) apply_filters( 'fe_search_ai_entity_document_stats', $stats, $lookup_terms );

		$total       = isset( $stats['total_chunks'] ) ? (int) $stats['total_chunks'] : 0;
		$frequencies = isset( $stats['frequencies'] ) && is_array( $stats['frequencies'] ) ? $stats['frequencies'] : [];
		if ( $total <= 0 || empty( $frequencies ) ) {
			return $candidates;
		}

		$kept = [];
		foreach ( $candidates as $candidate ) {
			$min_df = null;
			foreach ( self::entity_lookup_tokens( $candidate ) as $token ) {
				if ( isset( $frequencies[ $token ] ) ) {
					$min_df = null === $min_df ? (int) $frequencies[ $token ] : min( $min_df, (int) $frequencies[ $token ] );
				}
			}
			// Candidates unknown to the index are rare by definition; a known
			// but ubiquitous rarest token marks the whole candidate as noise.
			if ( null !== $min_df && ( $min_df / $total ) > $ratio ) {
				continue;
			}
			$kept[] = $candidate;
		}

		return $kept;
	}

	/**
	 * Returns normalized lookup tokens for a document-frequency check.
	 *
	 * Applies the same normalization as the keyword index (lowercase, kana
	 * width folding, non-alphanumeric stripping) and splits on whitespace so
	 * a Latin phrase like "FE Search AI Pro" resolves to its rarest word.
	 *
	 * @since 1.5.0
	 * @param string $candidate Entity candidate text.
	 * @return string[] Normalized tokens (all longer than one character).
	 */
	private static function entity_lookup_tokens( $candidate ) {
		$normalized = mb_strtolower( mb_convert_kana( (string) $candidate, 'as', 'UTF-8' ), 'UTF-8' );
		$normalized = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $normalized );
		$tokens     = preg_split( '/\s+/', trim( (string) $normalized ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $tokens ) ) {
			return [];
		}
		return array_values(
			array_filter(
				$tokens,
				function ( $token ) {
					return mb_strlen( $token ) > 1;
				}
			)
		);
	}

	/**
	 * Returns the number of indexed chunks (rows in the vectors table).
	 *
	 * Cached per request; entity filtering runs at most once per turn.
	 *
	 * @since 1.5.0
	 * @return int Indexed chunk count, 0 when the table is missing/empty.
	 */
	private static function get_indexed_chunk_count() {
		static $count = null;
		if ( null !== $count ) {
			return $count;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'fe_search_ai_vectors';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

		return $count;
	}

	/**
	 * Returns document frequencies for the given index keywords.
	 *
	 * Each keyword_index row pairs a keyword with one chunk, so COUNT(*) per
	 * keyword is the number of chunks containing it. Results are cached per
	 * request so repeated entity extractions cost one query.
	 *
	 * @since 1.5.0
	 * @param string[] $terms Normalized index keywords.
	 * @return array Map of keyword => containing-chunk count.
	 */
	private static function get_term_document_frequencies( array $terms ) {
		static $cache = [];
		$missing      = array_values( array_diff( $terms, array_keys( $cache ) ) );
		if ( ! empty( $missing ) ) {
			global $wpdb;
			$table        = $wpdb->prefix . 'fe_search_ai_keyword_index';
			$placeholders = implode( ',', array_fill( 0, count( $missing ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT `keyword`, COUNT(*) AS `df` FROM `{$table}` WHERE `keyword` IN ({$placeholders}) GROUP BY `keyword`", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$missing
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$cache[ $row['keyword'] ] = (int) $row['df'];
			}
			foreach ( $missing as $term ) {
				if ( ! isset( $cache[ $term ] ) ) {
					$cache[ $term ] = 0;
				}
			}
		}

		$frequencies = [];
		foreach ( $terms as $term ) {
			if ( isset( $cache[ $term ] ) ) {
				$frequencies[ $term ] = $cache[ $term ];
			}
		}
		return $frequencies;
	}

	/**
	 * Limits how many chunks from one post may occupy the candidate set.
	 *
	 * Runs before the reranker on `fe_search_ai_retrieved_chunks` so a single
	 * post cannot dominate the final context. The `fe_search_ai_max_chunks_per_post`
	 * filter adjusts the cap (default 2; 0 or negative disables the cap).
	 *
	 * @since 1.5.0
	 * @param array  $chunks   Retrieved chunk items (each may carry post_id).
	 * @param string $question Retrieval query (unused, kept for filter parity).
	 * @return array Filtered chunk list preserving original order.
	 */
	public static function limit_chunks_per_post( $chunks, $question ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_array( $chunks ) || empty( $chunks ) ) {
			return $chunks;
		}

		/**
		 * Filters the maximum number of chunks kept per post.
		 *
		 * @since 1.5.0
		 *
		 * @param int    $max      Default maximum (2). 0 or negative disables.
		 * @param string $question Retrieval query.
		 */
		$max = (int) apply_filters( 'fe_search_ai_max_chunks_per_post', self::DEFAULT_MAX_CHUNKS_PER_POST, $question );
		if ( $max <= 0 ) {
			return $chunks;
		}

		$counts  = [];
		$limited = [];
		foreach ( $chunks as $chunk ) {
			$post_id = is_array( $chunk ) && isset( $chunk['post_id'] ) ? (int) $chunk['post_id'] : 0;
			if ( $post_id > 0 ) {
				$counts[ $post_id ] = ( $counts[ $post_id ] ?? 0 ) + 1;
				if ( $counts[ $post_id ] > $max ) {
					continue;
				}
			}
			$limited[] = $chunk;
		}

		return $limited;
	}

	/**
	 * Trims leading/trailing lowercase-only words from a Latin phrase.
	 *
	 * "the FE Search AI Pro is" becomes "FE Search AI Pro" so English
	 * sentence fragments do not become bogus entity terms.
	 *
	 * @since 1.5.0
	 * @param string $phrase Raw matched phrase.
	 * @return string Trimmed phrase.
	 */
	private static function trim_latin_phrase( $phrase ) {
		$words = preg_split( '/\s+/', trim( $phrase ) );
		if ( ! is_array( $words ) ) {
			return '';
		}
		while ( ! empty( $words ) && ! preg_match( '/[A-Z0-9]/', $words[0] ) ) {
			array_shift( $words );
		}
		while ( ! empty( $words ) && ! preg_match( '/[A-Z0-9]/', end( $words ) ) ) {
			array_pop( $words );
		}
		return implode( ' ', $words );
	}
}
