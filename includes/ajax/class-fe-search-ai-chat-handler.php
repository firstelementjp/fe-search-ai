<?php
/**
 * Handles all AJAX and REST API communication for the chat functionality.
 *
 * This file defines the FE_Search_AI_Chat_Handler class, which is responsible for
 * registering API endpoints, processing incoming chat requests (streaming and non-streaming),
 * dispatching them to the correct AI model, and handling conversation logging.
 *
 * @package    fe-search-ai
 * @subpackage Ajax
 * @since 0.9.0
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */

namespace FESearchAI\Ajax;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FESearchAI\Core\FE_Search_AI_Encryption_Helper;
use FESearchAI\Core\FE_Search_AI_License;

/**
 * Main controller for all frontend chat interactions.
 *
 * This class sets up the necessary endpoints and callbacks to handle
 * real-time streaming chat, non-streaming API queries, conversation logging,
 * and API key validation tests.
 *
 * @since 0.9.0
 * @package    fe-search-ai
 * @subpackage Ajax
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_Chat_Handler {

	/**
	 * Plugin options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * Whether the license is active.
	 *
	 * @var bool
	 */
	private $is_license_active = '';

	/**
	 * Sync handler instance.
	 *
	 * @var FE_Search_AI_Sync_Handler
	 */
	private $sync_handler;

	/**
	 * Post the visitor is currently viewing, resolved from the
	 * context_post_id request parameter for the active request.
	 *
	 * @since 1.3.0
	 * @var \WP_Post|null
	 */
	private $context_post = null;

	/**
	 * Instruction appended to the system prompt for the current request.
	 *
	 * Set when the retrieval decision is "clarify" so the AI asks the visitor
	 * what topic they mean instead of guessing.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	private $turn_instruction = '';

	/**
	 * Whether the retrieval pipeline was skipped for the current request.
	 *
	 * Set when the decision gate resolves to a non-retrieve intent
	 * (answer, clarify, or a custom intent) so the empty-context
	 * placeholder can state that no search was performed instead of
	 * implying no matching content exists.
	 *
	 * @since 1.5.0
	 * @var bool
	 */
	private $retrieval_skipped = false;

	/**
	 * Constructor: Initializes the chat handler with dependencies and hooks.
	 *
	 * Sets up the chat functionality by loading plugin options, checking license
	 * status for Pro features, storing the sync handler reference, and registering
	 * REST API endpoints and AJAX action handlers for chat operations.
	 *
	 * @since 0.9.0
	 * @param FE_Search_AI_Sync_Handler $sync_handler The sync handler instance for data retrieval.
	 * @return void
	 */
	public function __construct( $sync_handler ) {
		$this->options           = get_option( 'fe_search_ai_settings', [] );
		$this->is_license_active = FE_Search_AI_License::is_pro_active();
		$this->sync_handler      = $sync_handler;

		add_action( 'rest_api_init', [ $this, 'register_endpoints' ] );
		add_action( 'wp_ajax_nopriv_fe_search_ai_log_query', [ $this, 'ajax_log_query' ] );
		add_action( 'wp_ajax_fe_search_ai_log_query', [ $this, 'ajax_log_query' ] );
		add_action( 'wp_ajax_nopriv_fe_search_ai_log_consent', [ $this, 'ajax_log_consent' ] );
		add_action( 'wp_ajax_fe_search_ai_log_consent', [ $this, 'ajax_log_consent' ] );
		add_action( 'wp_ajax_nopriv_fe_search_ai_get_session_logs', [ $this, 'ajax_get_session_logs' ] );
		add_action( 'wp_ajax_fe_search_ai_get_session_logs', [ $this, 'ajax_get_session_logs' ] );
		add_action( 'wp_ajax_nopriv_fe_search_ai_rate_answer', [ $this, 'ajax_rate_answer' ] );
		add_action( 'wp_ajax_fe_search_ai_rate_answer', [ $this, 'ajax_rate_answer' ] );
		add_action( 'wp_ajax_fe_search_ai_test_api_key', [ $this, 'ajax_test_api_key' ] );
		add_action( 'wp_ajax_fe_search_ai_manage_license', [ $this, 'ajax_manage_license' ] );
		add_filter( 'fe_search_ai_preprocess_user_question', [ $this, 'filter_personal_data' ], 10 );
		add_filter( 'fe_search_ai_preprocess_user_question', [ $this, 'filter_basic_injection_phrases' ], 20 );
		add_filter( 'fe_search_ai_preprocess_user_question', [ $this, 'limit_question_length' ], 100 );
		add_filter( 'fe_search_ai_preprocess_model_response', [ $this, 'filter_basic_injection_phrases' ], 20 );
	}

	/**
	 * Registers REST API endpoints for streaming and non-streaming chat.
	 *
	 * This method registers the /stream endpoint for real-time chat responses
	 * and the /chat endpoint for standard API requests. Both endpoints handle
	 * AI model communication with proper permission callbacks.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function register_endpoints() {
		register_rest_route(
			'fe-search-ai/v1',
			'/stream',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'stream_handler' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Handles streaming chat completion requests via the REST API.
	 *
	 * Applies per-IP and global rate limiting, validates security nonces,
	 * retrieves relevant context chunks from the sync handler, and then
	 * streams the model's response back to the client using Server-Sent
	 * Events (SSE) compatible output.
	 *
	 * @param \WP_REST_Request $request The incoming REST API request containing
	 *                                  the user's question, chat history, and
	 *                                  provider settings.
	 * @throws \Exception When rate limit notification fails.
	 * @return void Outputs streamed response directly and terminates.
	 */
	public function stream_handler( \WP_REST_Request $request ) {
		$default_limits = [
			'ip_limit_count'     => 50,  // 50 requests per hour per IP (default)
			'global_limit_count' => 1000, // 1000 requests per day for the whole site
			'notify_threshold'   => 80,   // Notify at 80%
			'notify_email'       => get_option( 'admin_email' ), // Default email
		];

		/**
		 * Filters the rate-limiting settings.
		 *
		 * This allows the Pro version or other plugins to override the default rate limits
		 * with values from the settings page.
		 *
		 * @param array $default_limits The default hardcoded limits.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$rate_limit_options = apply_filters( 'fe_search_ai_rate_limit_settings', $default_limits );
		$rate_limit_options = wp_parse_args( $rate_limit_options, $default_limits );

		$ip_limit_count     = (int) $rate_limit_options['ip_limit_count'];
		$global_limit_count = (int) $rate_limit_options['global_limit_count'];
		$threshold_percent  = (int) $rate_limit_options['notify_threshold'];
		$notify_email       = $rate_limit_options['notify_email'];

		if ( $ip_limit_count >= 0 ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			// REMOTE_ADDR is server-provided, used for rate limiting only.
			$ip_address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			// The IP address is stored only as a keyed hash for one hour and never in plain form.
			$ip_transient_key = 'fe_search_ai_rl_ip_' . hash_hmac( 'sha256', $ip_address, wp_salt( 'auth' ) );
			$ip_request_count = get_transient( $ip_transient_key );

			if ( $ip_request_count > $ip_limit_count ) {
				status_header( 429 );
				echo 'data: ' . wp_json_encode( [ 'text' => __( 'You have exceeded the request limit. Please try again later.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
				exit;
			}
			set_transient( $ip_transient_key, ( (int) $ip_request_count + 1 ), HOUR_IN_SECONDS );
		}

		if ( $global_limit_count >= 0 ) {
			$global_transient_key = 'fe_search_ai_rl_global_day';
			$global_request_count = get_transient( $global_transient_key );

			if ( $global_request_count > $global_limit_count ) {
				status_header( 429 );
				echo 'data: ' . wp_json_encode( [ 'text' => __( 'The site-wide request limit for today has been reached.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
				exit;
			}

			$new_global_count = (int) $global_request_count + 1;
			set_transient( $global_transient_key, $new_global_count, DAY_IN_SECONDS );

			$threshold_count = ( $global_limit_count * $threshold_percent ) / 100;

			if ( $new_global_count > $threshold_count ) {
				if ( ! get_transient( 'fe_search_ai_rl_notify_sent' ) ) {
					$subject = get_bloginfo( 'name' ) . ' - AI Search Limit Warning';
					$message = "Your site's daily AI request limit is about to be reached. "
					. $new_global_count . ' / ' . $global_limit_count . ' requests have been used.';
					wp_mail( $notify_email, $subject, $message ); // Use the final email address
					set_transient( 'fe_search_ai_rl_notify_sent', true, DAY_IN_SECONDS );
				}
			}
		}

		// Disable server buffering.
		// Required for SSE streaming to work properly.
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'output_buffering', 'off' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'zlib.output_compression', 0 );
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'implicit_flush', 1 );
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'default_charset', 'UTF-8' );
		ob_implicit_flush( 1 );

		// Clear all existing output buffers.
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		// Stop this request when the client disconnects (e.g. the visitor
		// pressed the stop button) so upstream generation is cancelled too.
		ignore_user_abort( false );

		// Set UTF-8 encoding headers for streaming
		header( 'Content-Type: text/event-stream; charset=UTF-8' );
		header( 'Cache-Control: no-cache' );
		header( 'Connection: keep-alive' );
		header( 'X-Accel-Buffering: no' ); // Nginx
		header( 'charset: UTF-8' );

		$similar_chunks = [];

		// Generate sequence ID for tracking this processing flow
		$sequence_id = \FESearchAI\Core\FE_Search_AI_Logger::generate_sequence_id( 'chat' );

		// Make sequence ID available to other classes
		$GLOBALS['fe_search_ai_current_sequence_id'] = $sequence_id;

		try {
			$nonce = $request->get_header( 'X-WP-Nonce' );
			if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				throw new \Exception( 'Nonce verification failed.' );
			}

			$consent_token = sanitize_text_field( (string) $request->get_header( 'X-FE-AI-Consent' ) );
			$consent_valid = apply_filters( 'fe_search_ai_validate_chat_consent', true, $consent_token, $request );
			if ( is_wp_error( $consent_valid ) || ! $consent_valid ) {
				status_header( 403 );
				echo 'data: ' . wp_json_encode( [ 'error' => __( 'Privacy consent is required before using this chat.', 'fe-search-ai' ) ] ) . "\n\n";
				flush();
				return;
			}

			// Provider is selected from the provider.chat setting (e.g. openai/google/anthropic).
			$provider = $this->options['provider']['chat'] ?? 'openai';

			$question     = sanitize_text_field( $request->get_param( 'question' ) );
			$input_limits = $this->get_chat_input_limits();

			// Cap the raw history payload before decoding so an oversized
			// request cannot force a large json_decode() call. Requests that
			// exceed the byte cap simply lose their conversation history.
			$history     = [];
			$history_raw = $request->get_param( 'history' ) ?? '';
			if ( is_array( $history_raw ) ) {
				$history = $history_raw;
			} elseif ( is_string( $history_raw ) && '' !== $history_raw ) {
				$max_bytes = (int) $input_limits['history_max_input_bytes'];
				if ( $max_bytes < 0 || strlen( $history_raw ) <= $max_bytes ) {
					$decoded = json_decode( stripslashes( $history_raw ), true );
					if ( is_array( $decoded ) ) {
						$history = $decoded;
					}
				}
			}

			/**
			 * Filters the user's question right before it is processed.
			 *
			 * This hook is applied after basic sanitization and allows for custom modifications
			 * to the user's input before it is used for context retrieval or sent to the AI.
			 * This is the final opportunity to filter or modify the question.
			 *
			 * @since 0.9.0
			 *
			 * @param string $question The sanitized user's question.
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$question = apply_filters( 'fe_search_ai_preprocess_user_question', $question );
			if ( empty( $question ) ) {
				return;
			}
			$history = $this->sanitize_chat_history( $history );

			// Decide whether retrieval should run at all. Small talk is
			// answered without context; underspecified questions get a
			// clarifying instruction instead of a wasted search.
			$decision_details   = \FESearchAI\Core\FE_Search_AI_Contextual_Retrieval::decide_with_details( $question, $history, is_array( $this->options ) ? $this->options : [] );
			$retrieval_decision = $decision_details['decision'];
			$decision_log       = [
				'decision'              => $retrieval_decision,
				'reason'                => $decision_details['reason'],
				'question_entity_count' => $decision_details['question_entity_count'],
				'history_entity_count'  => $decision_details['history_entity_count'],
				'offered_entity_count'  => $decision_details['offered_entity_count'],
				'question_is_filler'    => (bool) $decision_details['question_is_filler'],
			];
			if ( 'filter_override' === $decision_details['reason'] ) {
				$decision_log['heuristic_decision'] = $decision_details['heuristic_decision'];
				$decision_log['heuristic_reason']   = $decision_details['heuristic_reason'];
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Retrieval decision made.',
				$decision_log,
				$sequence_id
			);

			// Search mode is set by the AI search form integration: the visitor's
			// intent is always retrieval, so the decision gate's small-talk and
			// clarify shortcuts do not apply.
			$search_mode = ! empty( $request->get_param( 'search_mode' ) );

			// Resolve intent behavior (retrieve? turn instruction?) so future
			// agentic intents can plug in via the behavior filter.
			$intent_behavior = \FESearchAI\Core\FE_Search_AI_Contextual_Retrieval::resolve_intent_behavior( $retrieval_decision, $question, $history, is_array( $this->options ) ? $this->options : [] );
			if ( $search_mode ) {
				$intent_behavior['retrieve']    = true;
				$intent_behavior['instruction'] = '';

				// Search box input is keyword-like rather than conversational, so
				// instruct the model to treat it as a search query and summarize
				// what the retrieved content says about the topic.
				$this->turn_instruction = "\nThe user's input comes from a search box and is a search query, not a conversational message. Treat it as a topic lookup: briefly summarize what the retrieved content says about the query topic. If nothing in the context relates to the query, say that no relevant information was found.";
			}
			if ( '' !== $intent_behavior['instruction'] ) {
				$this->turn_instruction = $intent_behavior['instruction'];
			}
			$this->retrieval_skipped = empty( $intent_behavior['retrieve'] );

			// Resolve the page the visitor was viewing when the question was sent.
			$this->context_post = $this->resolve_context_post( $request->get_param( 'context_post_id' ) );

			// Log processing start
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Chat processing started',
				[
					'question_length' => strlen( $question ),
					'provider'        => $provider,
				],
				$sequence_id
			);

			$similar_chunks  = [];
			$retrieval_start = microtime( true );

			if ( empty( $intent_behavior['retrieve'] ) ) {
				\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
					'INFO',
					'Context retrieval skipped by decision gate.',
					[
						'decision'        => $retrieval_decision,
						'question_length' => strlen( $question ),
					],
					$sequence_id
				);
			} else {

				// Context retrieval (keyword/vector search)
				try {
					\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
						'INFO',
						'Starting context retrieval',
						[],
						$sequence_id
					);

					// Expand the retrieval query with entities from recent history so
					// context-dependent follow-ups ("Is there a cheaper plan?") still
					// anchor retrieval to the topic under discussion. The original
					// question remains what is logged and sent to the AI provider.
					$retrieval_question = \FESearchAI\Core\FE_Search_AI_Contextual_Retrieval::build_retrieval_query( $question, $history, is_array( $this->options ) ? $this->options : [] );
					if ( $retrieval_question !== $question ) {
						\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
							'DEBUG',
							'Retrieval query expanded with conversation context.',
							[
								'question_length'        => strlen( $question ),
								'retrieval_query_length' => strlen( $retrieval_question ),
							],
							$sequence_id
						);
					}

					$similar_chunks = $this->sync_handler->find_similar_chunks( $retrieval_question );

					/**
					 * Filters the array of retrieved context chunks.
					 *
					 * This hook is applied after the database search (both keyword and vector)
					 * is complete, but before the chunks are passed to the AI. It allows for
					 * advanced manipulation of the context, such as re-ranking, filtering,
					 * or adding external data.
					 *
					 * @since 0.9.0
					 *
					 * @param array  $similar_chunks An array of the retrieved chunk items.
					 * @param string $question       The original user's question.
					 */
					// Make sequence ID available to filter callbacks
					$GLOBALS['fe_search_ai_current_sequence_id'] = $sequence_id;
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					// Hook name is properly prefixed with fe_search_ai_.
					$similar_chunks = apply_filters( 'fe_search_ai_retrieved_chunks', $similar_chunks, $retrieval_question );

					// Guarantee that chunks from the page the visitor is viewing are
					// represented in the context, so demonstratives like "this"
					// resolve to that page even when retrieval prefers other content.
					if ( $this->context_post instanceof \WP_Post && $this->sync_handler ) {
						// Hook name is properly prefixed with fe_search_ai_.
						$page_limit  = max( 1, (int) apply_filters( 'fe_search_ai_page_context_chunk_limit', 3, $question ) );
						$page_chunks = $this->sync_handler->find_chunks_for_post( $question, $this->context_post->ID, $page_limit );
						if ( ! empty( $page_chunks ) ) {
							$seen = [];
							foreach ( (array) $similar_chunks as $chunk ) {
								$seen[ md5( (string) ( $chunk['content_chunk'] ?? '' ) ) ] = true;
							}
							$page_chunks    = array_values(
								array_filter(
									$page_chunks,
									function ( $chunk ) use ( &$seen ) {
										$key = md5( (string) ( $chunk['content_chunk'] ?? '' ) );
										if ( isset( $seen[ $key ] ) ) {
											return false;
										}
										$seen[ $key ] = true;
										return true;
									}
								)
							);
							$similar_chunks = array_merge( $page_chunks, (array) $similar_chunks );
						}
					}

					\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
						'INFO',
						'Context retrieval completed',
						[
							'chunks_found' => count( $similar_chunks ),
							'elapsed_ms'   => (int) round( ( microtime( true ) - $retrieval_start ) * 1000 ),
						],
						$sequence_id
					);

					$retrieval_trace = \FESearchAI\Core\FE_Search_AI_Retrieval_Trace::build_payload(
						is_array( $similar_chunks ) ? $similar_chunks : [],
						$question,
						$sequence_id,
						[
							'provider' => $provider,
						]
					);

					\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
						'DEBUG',
						'Retrieval trace scores captured.',
						[ 'retrieval_trace' => $retrieval_trace ],
						$sequence_id
					);

					/**
					 * Fires after a safe retrieval trace payload is built.
					 *
					 * @since 1.0.0
					 * @param array $retrieval_trace Safe retrieval trace payload.
					 */
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					// Hook name is properly prefixed with fe_search_ai_.
					do_action( 'fe_search_ai_retrieval_trace', $retrieval_trace );

				} catch ( \Throwable $t ) {
					// Fail safely: log the error and continue without context.
					\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
						'ERROR',
						'Context retrieval failed in stream_handler.',
						[
							'error_message' => $t->getMessage(),
							'file'          => $t->getFile(),
							'line'          => $t->getLine(),
						],
						$sequence_id
					);
					$similar_chunks = [];
				}
			}

			// In search mode, send the deduplicated post list as soon as retrieval
			// (including reranking via the fe_search_ai_retrieved_chunks filter) is
			// complete, so the frontend can render results while the answer streams.
			if ( $search_mode ) {
				$search_results = $this->build_search_results_payload( is_array( $similar_chunks ) ? $similar_chunks : [] );
				echo 'data: ' . wp_json_encode( [ 'results' => $search_results ], JSON_UNESCAPED_UNICODE ) . "\n\n";
				flush();
			}

			$context_found = ! empty( $similar_chunks );
			$advanced      = isset( $this->options['advanced'] ) && is_array( $this->options['advanced'] ) ? $this->options['advanced'] : [];
			$debug_mode    = ! empty( $advanced['debug_mode'] );
			if ( $debug_mode ) {
				\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
					'DEBUG',
					'Context retrieval completed in stream_handler.',
					[
						'context_found' => (bool) $context_found,
						'candidates'    => is_array( $similar_chunks ) ? count( $similar_chunks ) : 0,
						'provider'      => $provider,
					],
					$sequence_id
				);
			}

			echo 'data: ' . wp_json_encode(
				[
					'meta' => [
						'context_found' => $context_found,
						'provider'      => $provider,
						'sequence_id'   => $sequence_id,
					],
				]
			) . "\n\n";
			flush();

			// Bail out before the paid completion call when the client has
			// already disconnected while the context was being retrieved.
			if ( connection_aborted() ) {
				return;
			}

			// Check if structured output is enabled.
			$custom_prompts    = get_option( 'fe_search_ai_custom_prompts', [] );
			$structured_output = ! empty( $custom_prompts['structured_output'] );

			// Log AI processing start
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Starting AI chat completion',
				[
					'provider'          => $provider,
					'has_context'       => $context_found,
					'structured_output' => $structured_output,
				],
				$sequence_id
			);

			if ( $structured_output && 'openai' === $provider ) {
				// Use non-streaming structured output for OpenAI.
				$this->structured_chat_completion_for_openai( $question, $similar_chunks, $history, $provider, $sequence_id );
			} else {
				// Use standard streaming.
				$this->stream_chat_completion( $question, $similar_chunks, $provider, $history, $sequence_id );
			}

			// Log processing completion
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Chat processing completed successfully',
				[],
				$sequence_id
			);

		} catch ( \Exception $e ) {
			// Log error
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'ERROR',
				'Chat processing failed',
				[
					'error_message' => $e->getMessage(),
				],
				$sequence_id
			);

			echo 'data: ' . wp_json_encode( [ 'error' => 'An error occurred during processing.' ] ) . "\n\n";
			flush();
		} finally {
			exit;
		}
	}

	/**
	 * Builds the deduplicated search result payload for search mode.
	 *
	 * Chunks arrive in retrieval order (RRF fusion, then optional reranking).
	 * The first chunk seen for each post therefore represents the post's best
	 * rank, so iterating in order and deduplicating by post ID yields the final
	 * result ordering without any additional scoring work.
	 *
	 * @since 1.6.0
	 * @param array $chunks Retrieved chunk items.
	 * @return array<int, array{post_id: int, title: string, permalink: string, excerpt: string}> Deduplicated result list.
	 */
	private function build_search_results_payload( array $chunks ) {
		/**
		 * Filters the maximum number of posts returned in search mode results.
		 *
		 * @since 1.6.0
		 * @param int $max_results Maximum number of results. Default 10.
		 */
		$max_results = max( 1, (int) apply_filters( 'fe_search_ai_search_mode_result_count', 10 ) );
		$results     = [];
		$seen        = [];
		foreach ( $chunks as $chunk ) {
			if ( ! is_array( $chunk ) ) {
				continue;
			}
			$post_id = isset( $chunk['post_id'] ) ? (int) $chunk['post_id'] : 0;
			if ( $post_id <= 0 || isset( $seen[ $post_id ] ) ) {
				continue;
			}
			$seen[ $post_id ] = true;

			// Prefer the actual post content for the excerpt: chunks carry a
			// structured metadata header (ID:/Title:/URL:) and summaries use a
			// "Main topic:/Key facts:" layout, neither of which reads naturally
			// as a search result snippet.
			$excerpt_source = '';
			$result_post    = get_post( $post_id );
			if ( $result_post instanceof \WP_Post ) {
				$excerpt_source = '' !== $result_post->post_excerpt ? $result_post->post_excerpt : $result_post->post_content;
			}
			if ( '' === $excerpt_source ) {
				$excerpt_source = (string) ( $chunk['content_chunk'] ?? ( $chunk['summary_text'] ?? '' ) );
			}
			$title = (string) ( $chunk['title'] ?? '' );
			if ( '' === $title ) {
				$title = (string) get_the_title( $post_id );
			}
			$permalink = (string) ( $chunk['permalink'] ?? '' );
			if ( '' === $permalink ) {
				$permalink = (string) get_permalink( $post_id );
			}

			$results[] = [
				'post_id'   => $post_id,
				'title'     => $title,
				'permalink' => $permalink,
				'excerpt'   => wp_trim_words( wp_strip_all_tags( $excerpt_source ), 55, '…' ),
			];

			if ( count( $results ) >= $max_results ) {
				break;
			}
		}
		return $results;
	}

	/**
	 * Resolves and validates the page-context post sent by the frontend.
	 *
	 * The visitor's browser reports the ID of the page being viewed via the
	 * context_post_id parameter. It is only honored when the Page Context
	 * display setting is enabled and the post is publicly viewable
	 * (published, not password protected, public post type).
	 *
	 * @since 1.3.0
	 * @param mixed $post_id_raw Raw context_post_id request parameter.
	 * @return \WP_Post|null The validated context post, or null.
	 */
	private function resolve_context_post( $post_id_raw ) {
		$post_id = absint( $post_id_raw );
		if ( $post_id <= 0 ) {
			return null;
		}

		$ui_options = isset( $this->options['display']['ui'] ) && is_array( $this->options['display']['ui'] ) ? $this->options['display']['ui'] : [];
		if ( isset( $ui_options['page_context'] ) && empty( $ui_options['page_context'] ) ) {
			return null;
		}

		$post = get_post( $post_id );
		if (
			! $post instanceof \WP_Post ||
			'publish' !== $post->post_status ||
			'' !== $post->post_password ||
			! is_post_type_viewable( $post->post_type )
		) {
			return null;
		}

		return $post;
	}

	/**
	 * Returns the input size limits applied to chat requests.
	 *
	 * These caps bound the volume of user-supplied text forwarded to paid AI
	 * providers so anonymous visitors cannot inflate API costs with oversized
	 * questions or conversation histories (cost-amplification mitigation).
	 * A limit of 0 disables that input entirely; a negative value removes
	 * the cap.
	 *
	 * @since 1.4.1
	 * @return array {
	 *     Chat input limits.
	 *
	 *     @type int $question_max_chars        Maximum characters allowed in a single question. Default 1000.
	 *     @type int $history_max_messages      Maximum number of history messages kept. Default 10.
	 *     @type int $history_max_message_chars Maximum characters kept per history message. Default 2000.
	 *     @type int $history_max_total_chars   Maximum combined characters across kept history messages. Default 16000.
	 *     @type int $history_max_input_bytes   Maximum byte size of the raw history request parameter. Default 262144.
	 * }
	 */
	private function get_chat_input_limits() {
		$default_limits = [
			'question_max_chars'        => 1000,
			'history_max_messages'      => 10,
			'history_max_message_chars' => 2000,
			'history_max_total_chars'   => 16000,
			'history_max_input_bytes'   => 262144,
		];

		/**
		 * Filters the input size limits applied to chat requests.
		 *
		 * Use this hook to relax or tighten the caps that bound the amount of
		 * user-supplied text sent to paid AI providers. A value of 0 disables
		 * the corresponding input; a negative value removes the cap.
		 *
		 * @since 1.4.1
		 * @param array $default_limits The default input limits. See get_chat_input_limits() for keys.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$limits = apply_filters( 'fe_search_ai_chat_input_limits', $default_limits );

		return wp_parse_args( is_array( $limits ) ? $limits : [], $default_limits );
	}

	/**
	 * Truncates user-supplied question text to the configured maximum length.
	 *
	 * Runs on the `fe_search_ai_preprocess_user_question` filter at priority 100,
	 * after PII masking and injection filtering, so every endpoint that routes
	 * user text through that filter shares the same length cap. This bounds the
	 * billable token volume a single request can send to paid AI providers.
	 *
	 * @since 1.4.1
	 * @param mixed $text The question text being preprocessed.
	 * @return mixed The (possibly truncated) question text.
	 */
	public function limit_question_length( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return $text;
		}

		$limits = $this->get_chat_input_limits();
		$max    = (int) $limits['question_max_chars'];

		if ( $max >= 0 && mb_strlen( $text ) > $max ) {
			$text = mb_substr( $text, 0, $max );
		}

		return $text;
	}

	/**
	 * Sanitizes conversation history before it is sent to an AI provider.
	 *
	 * Applies PII masking via filter_personal_data() and the
	 * `fe_search_ai_preprocess_user_question` / `fe_search_ai_preprocess_model_response`
	 * filters. This is the required entry point for any integration (REST, MCP,
	 * Pro) that forwards conversation history to an AI provider.
	 *
	 * Since 1.4.1 the history is also bounded by the chat input limits: only
	 * the most recent messages are kept, each message is truncated to the
	 * per-message character cap, and the combined content is truncated to the
	 * total character cap. This prevents cost-amplification attacks that replay
	 * huge fabricated transcripts against paid AI providers.
	 *
	 * @since 0.9.0
	 * @since 1.2.0 Visibility changed from private to public.
	 * @since 1.4.1 History size is bounded by the chat input limits.
	 * @param mixed $history Raw conversation history.
	 * @return array Sanitized conversation messages.
	 */
	public function sanitize_chat_history( $history ) {
		if ( ! is_array( $history ) ) {
			return [];
		}

		$limits = $this->get_chat_input_limits();

		$max_messages      = (int) $limits['history_max_messages'];
		$max_message_chars = (int) $limits['history_max_message_chars'];
		$max_total_chars   = (int) $limits['history_max_total_chars'];

		if ( 0 === $max_messages ) {
			return [];
		}
		if ( $max_messages > 0 && count( $history ) > $max_messages ) {
			$history = array_slice( $history, -$max_messages );
		}

		$sanitized_history = [];
		foreach ( $history as $message ) {
			if ( ! is_array( $message ) || ! isset( $message['role'], $message['content'] ) || ! is_string( $message['content'] ) ) {
				continue;
			}

			$role = sanitize_key( (string) $message['role'] );
			if ( ! in_array( $role, [ 'user', 'assistant' ], true ) ) {
				continue;
			}

			// Truncate before filtering so PII masking never runs on
			// unbounded attacker-controlled text.
			$content = $message['content'];
			if ( $max_message_chars >= 0 && mb_strlen( $content ) > $max_message_chars ) {
				$content = mb_substr( $content, 0, $max_message_chars );
			}

			$content = $this->filter_personal_data( $content );
			if ( 'user' === $role ) {
				$content = apply_filters( 'fe_search_ai_preprocess_user_question', $content );
			} else {
				$content = apply_filters( 'fe_search_ai_preprocess_model_response', $content );
			}

			if ( ! is_string( $content ) || '' === trim( $content ) ) {
				continue;
			}

			// Enforce the cap again in case a filter expanded the content.
			if ( $max_message_chars >= 0 && mb_strlen( $content ) > $max_message_chars ) {
				$content = mb_substr( $content, 0, $max_message_chars );
			}

			$sanitized_history[] = [
				'role'    => $role,
				'content' => $content,
			];
		}

		// Bound the combined history size, keeping the most recent messages
		// and truncating the oldest kept message to the remaining budget.
		if ( $max_total_chars >= 0 ) {
			$kept  = [];
			$total = 0;
			foreach ( array_reverse( $sanitized_history ) as $message ) {
				$remaining = $max_total_chars - $total;
				if ( $remaining <= 0 ) {
					break;
				}
				$length = mb_strlen( $message['content'] );
				if ( $length > $remaining ) {
					$message['content'] = mb_substr( $message['content'], 0, $remaining );
					$length             = $remaining;
				}
				$total += $length;
				$kept[] = $message;
			}
			$sanitized_history = array_reverse( $kept );
		}

		return $sanitized_history;
	}

	/**
	 * Command tower for switching response-generating AI providers.
	 *
	 * This method routes streaming chat requests to the appropriate AI provider
	 * (OpenAI, Google, Anthropic, etc.) based on the provider parameter. It allows
	 * Pro add-ons to override default handlers via action hooks.
	 *
	 * @since 0.9.0
	 * @param string $question       User's question text.
	 * @param array  $context_chunks Relevant context chunks for the AI.
	 * @param string $provider       The AI provider to use.
	 * @param array  $history        Chat history for conversation context.
	 * @param string $sequence_id    Log sequence ID.
	 * @return void Outputs streamed response directly.
	 */
	public function stream_chat_completion( $question, $context_chunks, $provider, $history = [], $sequence_id = '' ) {

		/**
		 * Fires before the default stream completion handlers.
		 * Allows Pro add-on or other plugins to implement their own handlers.
		 * The hooked function should call exit() to prevent default execution.
		 *
		 * @param string $question       User's question.
		 * @param array  $context_chunks Relevant context chunks.
		 * @param array  $history        Conversation history.
		 */
		do_action( "fe_search_ai_stream_for_{$provider}", $question, $context_chunks, $history, $provider );

		switch ( $provider ) {
			case 'google':
				$this->stream_completion_for_gemini( $question, $context_chunks, $history, $provider, $sequence_id );
				break;
			case 'anthropic':
				$this->stream_completion_for_claude( $question, $context_chunks, $history, $provider, $sequence_id );
				break;
			case 'openai':
			default:
				$this->stream_completion_for_openai( $question, $context_chunks, $history, $provider, $sequence_id );
				break;
		}
	}

	/**
	 * Determines whether an OpenAI model accepts sampling parameters.
	 *
	 * Reasoning models (o-series, GPT-5, and GPT-6 families) reject parameters
	 * such as temperature and top_p unless the reasoning effort is "none".
	 * Since this plugin does not control the reasoning effort, sampling
	 * parameters are omitted for those models. Detection is name-based:
	 * GPT-5.x releases that default to "none" (e.g. gpt-5.4-mini) are exempt.
	 *
	 * @since 1.4.2
	 *
	 * @param string $model The model identifier.
	 * @return bool True when sampling parameters may be sent to the model.
	 */
	private function model_supports_sampling_params( $model ) {
		return self::openai_supports_sampling_params( $model );
	}

	/**
	 * Determines whether an OpenAI model accepts sampling parameters.
	 *
	 * Static variant of the detection logic so that non-chat components
	 * (e.g. summary generation during sync) can apply the same rule without
	 * instantiating the chat handler.
	 *
	 * @since 1.5.2
	 *
	 * @param string $model The model identifier.
	 * @return bool True when sampling parameters may be sent to the model.
	 */
	public static function openai_supports_sampling_params( $model ) {
		$supports = ! (bool) preg_match( '/^(o\d|gpt-5(?!\.)|gpt-6)/i', (string) $model );

		/**
		 * Filters whether a model accepts sampling parameters (temperature, top_p).
		 *
		 * Return false to omit sampling parameters for a model that rejects
		 * them, or true to restore them for a misdetected model.
		 *
		 * @since 1.4.2
		 *
		 * @param bool   $supports Whether sampling parameters are supported.
		 * @param string $model    The model identifier.
		 */
		return (bool) apply_filters( 'fe_search_ai_model_supports_sampling_params', $supports, $model );
	}

	/**
	 * Determines whether a Claude model accepts sampling parameters.
	 *
	 * Claude 5.x and later models run adaptive thinking permanently, so
	 * Anthropic rejects sampling parameters such as temperature, top_p,
	 * and top_k with a 400 error. Detection is name-based: the major
	 * version is read from IDs like 'claude-haiku-5-5' or
	 * 'claude-fable-5-2'. Unrecognized IDs default to sending them.
	 *
	 * @since 1.4.2
	 *
	 * @param string $model The model identifier.
	 * @return bool True when sampling parameters may be sent to the model.
	 */
	public static function claude_supports_sampling_params( $model ) {
		$supports = true;
		if ( preg_match( '/claude-[a-z]+-([0-9]+)/i', (string) $model, $matches ) ) {
			$supports = (int) $matches[1] < 5;
		}

		/**
		 * Filters whether a Claude model accepts sampling parameters (temperature, top_p, top_k).
		 *
		 * Return false to omit sampling parameters for a model that rejects
		 * them, or true to restore them for a misdetected model.
		 *
		 * @since 1.4.2
		 *
		 * @param bool   $supports Whether sampling parameters are supported.
		 * @param string $model    The model identifier.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		return (bool) apply_filters( 'fe_search_ai_claude_supports_sampling_params', $supports, $model );
	}

	/**
	 * Determines whether a Gemini model accepts sampling parameters.
	 *
	 * Gemini 3.x and later models reject sampling parameters such as
	 * temperature, topP, and topK with a 400 INVALID_ARGUMENT error.
	 * Detection is name-based: the major version is read from IDs like
	 * 'gemini-3.5-flash-lite'. Unrecognized IDs default to sending them.
	 *
	 * @since 1.4.2
	 *
	 * @param string $model The model identifier.
	 * @return bool True when sampling parameters may be sent to the model.
	 */
	public static function gemini_supports_sampling_params( $model ) {
		$supports = true;
		if ( preg_match( '/gemini-([0-9]+)/i', (string) $model, $matches ) ) {
			$supports = (int) $matches[1] < 3;
		}

		/**
		 * Filters whether a Gemini model accepts sampling parameters (temperature, topP, topK).
		 *
		 * Return false to omit sampling parameters for a model that rejects
		 * them, or true to restore them for a misdetected model.
		 *
		 * @since 1.4.2
		 *
		 * @param bool   $supports Whether sampling parameters are supported.
		 * @param string $model    The model identifier.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		return (bool) apply_filters( 'fe_search_ai_gemini_supports_sampling_params', $supports, $model );
	}

	/**
	 * Resolves the reasoning effort to send to OpenAI chat models.
	 *
	 * An empty string means no effort is sent and the provider's model
	 * default applies (e.g. "medium" for gpt-6-luna). When "none" is
	 * resolved, sampling parameters such as temperature become available
	 * again for reasoning models.
	 *
	 * @since 1.4.2
	 *
	 * @param string $model    The model identifier.
	 * @param string $purpose  Call purpose ('chat', 'structured', 'summary').
	 * @param string $provider The provider slug ('openai' or 'openai_compatible').
	 * @return string Reasoning effort ('none', 'minimal', 'low', 'medium', 'high', 'xhigh') or '' when unset.
	 */
	public static function resolve_openai_reasoning_effort( $model, $purpose = 'chat', $provider = 'openai' ) {
		/**
		 * Filters the reasoning effort sent to OpenAI chat models.
		 *
		 * Return an empty string to keep the provider default, or one of
		 * 'none', 'minimal', 'low', 'medium', 'high', 'xhigh' to pin the
		 * effort level. Resolving 'none' also re-enables sampling
		 * parameters (temperature) for reasoning models.
		 *
		 * @since 1.4.2
		 *
		 * @param string $effort   Reasoning effort, empty by default.
		 * @param string $model    The model identifier.
		 * @param string $purpose  Call purpose ('chat', 'structured', 'summary').
		 * @param string $provider The provider slug.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$effort = apply_filters( 'fe_search_ai_openai_reasoning_effort', '', $model, $purpose, $provider );

		$allowed = [ 'none', 'minimal', 'low', 'medium', 'high', 'xhigh' ];
		return is_string( $effort ) && in_array( $effort, $allowed, true ) ? $effort : '';
	}

	/**
	 * Streams chat completions from the OpenAI (or compatible) API.
	 *
	 * Resolves the appropriate API endpoint and model based on the selected
	 * provider and license status, builds the prompt messages (including
	 * retrieved context and chat history), and then opens a streaming
	 * connection to the OpenAI-compatible chat completions endpoint.
	 *
	 * The response is streamed back to the caller via Server-Sent Events (SSE)
	 * format, and key events (start, errors, etc.) are recorded using
	 * FE_Search_AI_Logger when debug logging is enabled.
	 *
	 * @param string $question        The end user's original question.
	 * @param array  $context_chunks  Retrieved context chunks to be added to the prompt.
	 * @param array  $history         Prior chat messages used to maintain conversation state.
	 * @param string $provider        The provider slug ('openai' or 'openai_compatible').
	 * @param string $sequence_id     Unique identifier for the processing sequence.
	 *
	 * @return void Outputs streamed SSE responses directly and terminates.
	 */
	private function stream_completion_for_openai( $question, $context_chunks, $history, $provider, $sequence_id = '' ) {
		// Start the timer for System Log.
		$start_time = microtime( true );

		if ( 'openai_compatible' === $provider ) {
			$api_url = $this->options['provider']['openai_compatible_endpoint'] ?? '';
			$api_key = '';

			$encrypted_key = $this->options['provider']['openai_compatible_key'] ?? '';
			if ( is_string( $encrypted_key ) && '' !== $encrypted_key ) {
				$api_key = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
			}

			if ( empty( $api_url ) || empty( $api_key ) ) {
				$pro_settings      = get_option( 'fe_search_ai_pro_settings', [] );
				$provider_settings = is_array( $pro_settings ) ? ( $pro_settings['provider'] ?? [] ) : [];

				if ( empty( $api_url ) && is_array( $provider_settings ) ) {
					$api_url = $provider_settings['openai_compatible_endpoint'] ?? $api_url;
				}

				if ( empty( $api_key ) && is_array( $provider_settings ) ) {
					$pro_encrypted_key = $provider_settings['openai_compatible_api_key'] ?? '';
					if ( is_string( $pro_encrypted_key ) && '' !== $pro_encrypted_key ) {
						$api_key = FE_Search_AI_Encryption_Helper::decrypt( $pro_encrypted_key );
					}
				}
			}
		} else {
			$api_url = 'https://api.openai.com/v1/chat/completions';
			// Admin UI stores the key at provider.openai_key.
			$encrypted_key = $this->options['provider']['openai_key'] ?? '';

			$api_key = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Chat completion endpoint resolved.',
				[
					'provider' => $provider,
					'endpoint' => $api_url,
					'has_key'  => ! empty( $api_key ),
					'is_pro'   => (bool) $this->is_license_active,
				],
				$sequence_id
			);
		}

		if ( empty( $api_key ) || empty( $api_url ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion failed: API Key or Endpoint URL is not set.',
				[ 'provider' => $provider ]
			);

			echo 'data: ' . wp_json_encode( [ 'text' => __( 'Error: OpenAI API key not set.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			echo "data: [DONE]\n\n";
			flush();
			return;
		}

		// DEBUG: Log context chunk statistics (count and first few permalinks).
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$chunk_count    = is_array( $context_chunks ) ? count( $context_chunks ) : 0;
			$permalinks     = [];
			$chunk_contents = [];
			if ( $chunk_count > 0 ) {
				foreach ( $context_chunks as $idx => $chunk ) {
					if ( $idx >= 3 ) {
						break;
					}
					if ( isset( $chunk['permalink'] ) ) {
						$permalinks[] = $chunk['permalink'];
					}
					if ( isset( $chunk['content_chunk'] ) ) {
						$chunk_contents[] = mb_substr( $chunk['content_chunk'], 0, 100 ) . '...';
					}
				}
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'Context chunks prepared for LLM.',
				[
					'chunk_count'    => $chunk_count,
					'permalinks'     => $permalinks,
					'chunk_contents' => $chunk_contents,
				],
				$sequence_id
			);
		}

		$model = 'gpt-6-luna'; // Default
		if ( $this->is_license_active ) {
			// Read Pro settings for model selection.
			$pro_settings = get_option( 'fe_search_ai_pro_settings', [] );
			if ( 'openai_compatible' === $provider ) {
				$model = $pro_settings['model']['openai_compatible_model']['custom'] ?? $model;
			} else {
				$openai_model = $pro_settings['model']['openai_model'] ?? [ 'type' => $model, 'custom' => '' ];
				$model        = ( 'custom' === $openai_model['type'] ) ? $openai_model['custom'] : $openai_model['type'];
			}
		}

		// Log the start of the API call.
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Chat completion stream started.',
			[
				'provider' => $provider,
				'model'    => $model,
			],
			$sequence_id
		);

		$messages = $this->build_prompt_messages(
			$question,
			$context_chunks,
			$history,
			false,
			$provider,
			$sequence_id
		);

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// Clear any cached prompts for debugging.
			wp_cache_delete( 'fe_search_ai_system_prompt', 'options' );

			$system_prompt_data = array_shift( $messages );
			$system_prompt_text = $system_prompt_data['content'];
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'System prompt prepared for chat completion.',
				[
					'provider'             => $provider,
					'system_prompt_length' => strlen( (string) $system_prompt_text ),
					'system_prompt_hash'   => md5( (string) $system_prompt_text ),
					'message_cnt'          => is_array( $messages ) ? count( $messages ) : 0,
				],
				$sequence_id
			);
			array_unshift( $messages, $system_prompt_data );
		}

		$body = [
			'model'    => $model,
			'messages' => $messages,
			'stream'   => true,
		];

		if ( 'openai' === $provider ) {
			// Ask the API to attach a final usage chunk so token consumption
			// (including reasoning tokens) can be logged.
			$body['stream_options'] = [ 'include_usage' => true ];

			$reasoning_effort = self::resolve_openai_reasoning_effort( $model, 'chat', $provider );
			if ( '' !== $reasoning_effort ) {
				$body['reasoning_effort'] = $reasoning_effort;
			}
		}

		// Reasoning models reject sampling parameters unless reasoning_effort
		// is "none", so only send temperature when the model supports it.
		if ( $this->model_supports_sampling_params( $model ) || 'none' === ( $reasoning_effort ?? '' ) ) {
			$body['temperature'] = 0.1; // Set low temperature for RAG.
		}

		if ( 'openai_compatible' === $provider ) {
			$body['stream'] = false;

			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			// Required for local LLM processing which may take longer.
			set_time_limit( 300 ); // 5 minutes.

			$response = wp_remote_post(
				$api_url,
				[
					'headers' => [
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
					],
					'body'    => wp_json_encode( $body ),
					'timeout' => 300,
				]
			);

			$duration      = round( ( microtime( true ) - $start_time ) * 1000 );
			$http_status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$response_body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

			if ( is_wp_error( $response ) ) {
				\FESearchAI\Core\FE_Search_AI_Logger::log(
					'ERROR',
					'Chat completion failed (OpenAI-Compatible, WP HTTP Error).',
					[
						'provider'      => $provider,
						'model'         => $model,
						'error_message' => $response->get_error_message(),
						'duration_ms'   => $duration,
					]
				);
				echo 'data: ' . wp_json_encode( [ 'text' => __( 'Error: Connection failed.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
				echo "data: [DONE]\n\n";
				flush();
				return;
			}

			if ( 200 !== $http_status ) {
				\FESearchAI\Core\FE_Search_AI_Logger::log(
					'ERROR',
					'Chat completion failed (OpenAI-Compatible, API Error).',
					[
						'provider'    => $provider,
						'model'       => $model,
						'http_status' => $http_status,
						'duration_ms' => $duration,
					]
				);
				echo 'data: ' . wp_json_encode( [ 'text' => __( 'Error: API request failed.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
				echo "data: [DONE]\n\n";
				flush();
				return;
			}

			$content = '';
			if ( is_array( $response_body ) ) {
				if ( isset( $response_body['choices'][0]['message']['content'] ) ) {
					$content = (string) $response_body['choices'][0]['message']['content'];
				} elseif ( isset( $response_body['choices'][0]['text'] ) ) {
					$content = (string) $response_body['choices'][0]['text'];
				}
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$content = apply_filters( 'fe_search_ai_preprocess_model_response', $content );

			// Ensure UTF-8 encoding before output
			if ( ! mb_check_encoding( $content, 'UTF-8' ) ) {
				$content = mb_convert_encoding( $content, 'UTF-8', 'UTF-8' );
			}

			echo 'data: ' . wp_json_encode( [ 'text' => $content ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			echo "data: [DONE]\n\n";
			flush();
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		// cURL is required for Server-Sent Events (SSE) streaming which wp_remote_get() does not support.
		$ch = curl_init();
		curl_setopt( $ch, CURLOPT_URL, $api_url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, false );
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, wp_json_encode( $body ) );
		curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 20 );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 120 );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ 'Content-Type: application/json', 'Accept: text/event-stream', 'Authorization: Bearer ' . $api_key ] );
		$received_text = false;
		$error_body    = '';
		$token_usage   = null;

		// The WRITEFUNCTION callback processes the stream chunks as they arrive.
		curl_setopt(
			$ch,
			CURLOPT_WRITEFUNCTION,
			function ( $curl, $data ) use ( &$received_text, &$error_body, &$token_usage ) {
				if ( connection_aborted() ) {
					// The visitor stopped the response; abort the upstream transfer.
					return 0;
				}

				// Error responses are plain JSON, not SSE. Capture the body for
				// logging instead of parsing it as a stream.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
				if ( (int) curl_getinfo( $curl, CURLINFO_HTTP_CODE ) >= 400 ) {
					if ( strlen( $error_body ) < 8000 ) {
						$error_body .= $data;
					}
					return strlen( $data );
				}

				static $stream_buffer = '';
				$stream_buffer       .= $data;

				$lines         = explode( "\n", $stream_buffer );
				$stream_buffer = array_pop( $lines );

				foreach ( $lines as $line ) {
					$line = trim( $line );
					if ( '' === $line ) {
						continue;
					}
					if ( strpos( $line, 'data: ' ) !== 0 ) {
						continue;
					}

					$json_data = substr( $line, 6 );
					if ( '[DONE]' === trim( $json_data ) ) {
						continue;
					}
					$chunk = json_decode( $json_data, true );
					if ( ! is_array( $chunk ) ) {
						continue;
					}

					// The final chunk carries token usage when include_usage was requested.
					if ( isset( $chunk['usage'] ) && is_array( $chunk['usage'] ) ) {
						$token_usage = $chunk['usage'];
					}

					if ( isset( $chunk['choices'][0]['delta']['content'] ) ) {
						/**
						 * Filters a chunk of the AI's response text right before it is sent to the user.
						 *
						 * This hook allows for real-time censorship or modification of the AI's output
						 * as it is being streamed.
						 *
						 * @since 0.9.0
						 *
						 * @param string $content The text chunk generated by the AI model.
						 */
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						$content       = apply_filters( 'fe_search_ai_preprocess_model_response', $chunk['choices'][0]['delta']['content'] );
						$received_text = true;
						echo 'data: ' . wp_json_encode( [ 'text' => $content ], JSON_UNESCAPED_UNICODE ) . "\n\n";
						if ( ob_get_level() > 0 ) {
							ob_flush();
						}
						flush();
					}
				}
				return strlen( $data );
			}
		);

		// Execute the request.
		echo 'data: ' . wp_json_encode( [ 'debug' => [ 'step' => 'before_curl_exec' ] ], JSON_UNESCAPED_UNICODE ) . "\n\n";
		flush();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		$result = curl_exec( $ch );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		$http_status  = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curl_errno   = curl_errno( $ch );
		$curl_error   = curl_error( $ch );
		$had_response = ( false !== $result );

		// Debug: Send diagnostics regardless of error conditions
		echo 'data: ' . wp_json_encode(
			[
				'debug' => [
					'http_status'    => $http_status,
					'curl_errno'     => $curl_errno,
					'curl_error'     => $curl_error,
					'had_response'   => (bool) $had_response,
					'received_text'  => (bool) $received_text,
					'provider'       => $provider,
					'openai_api_url' => $api_url,
				],
			],
			JSON_UNESCAPED_UNICODE
		) . "\n\n";
		flush();

		// Log the provider's error details when the API rejected the request.
		if ( $http_status >= 400 ) {
			$error_details = [];
			$decoded_error = json_decode( $error_body, true );
			if ( is_array( $decoded_error ) && isset( $decoded_error['error'] ) && is_array( $decoded_error['error'] ) ) {
				$error_details = $decoded_error['error'];
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'ERROR',
				'Chat completion stream failed (API Error).',
				[
					'provider'      => $provider,
					'model'         => $model,
					'http_status'   => $http_status,
					'error_type'    => $error_details['type'] ?? '',
					'error_code'    => $error_details['code'] ?? '',
					'error_param'   => $error_details['param'] ?? '',
					'error_message' => mb_substr( (string) ( $error_details['message'] ?? '' ), 0, 500 ),
				],
				$sequence_id
			);
		}

		if ( 200 !== $http_status || $curl_errno || ! $received_text ) {
			$public_message = __( 'Error: Failed to receive a response from the AI provider.', 'fe-search-ai' );
			if ( 0 !== $http_status ) {
				$public_message .= ' (HTTP ' . (int) $http_status . ')';
			}
			if ( ! empty( $curl_error ) ) {
				$public_message .= ' ' . $curl_error;
			}
			echo 'data: ' . wp_json_encode( [ 'text' => $public_message ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			flush();

			echo 'data: ' . wp_json_encode(
				[
					'error' => [
						'http_status'    => $http_status,
						'curl_errno'     => $curl_errno,
						'curl_error'     => $curl_error,
						'had_response'   => (bool) $had_response,
						'received_text'  => (bool) $received_text,
						'provider'       => $provider,
						'openai_api_url' => $api_url,
					],
				],
				JSON_UNESCAPED_UNICODE
			) . "\n\n";
			flush();
		}

		echo "data: [DONE]\n\n";
		flush();

		// Calculate the total duration.
		$duration = round( ( microtime( true ) - $start_time ) * 1000 );

		// If the API responded with a rate limit status, notify the site administrator.
		if ( 429 === (int) $http_status ) {
			$this->notify_rate_limit(
				'chat_openai',
				[
					'provider'    => $provider,
					'model'       => $model,
					'http_status' => $http_status,
				]
			);
		}

		// Check for cURL errors after execution.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		if ( curl_errno( $ch ) ) {
			// ERROR: Log the cURL (connection) failure.
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion stream failed (cURL Error).',
				[
					'provider'      => $provider,
					'model'         => $model,
					'error_message' => curl_error( $ch ),
					'duration_ms'   => $duration,
					'http_status'   => $http_status,
				]
			);
		} else {
			// INFO: Log the successful completion of the stream.
			$log_data = [
				'provider'    => $provider,
				'model'       => $model,
				'tokens_used' => (int) ( $token_usage['total_tokens'] ?? 0 ),
			];
			if ( isset( $token_usage['prompt_tokens'] ) ) {
				$log_data['prompt_tokens'] = (int) $token_usage['prompt_tokens'];
			}
			if ( isset( $token_usage['completion_tokens'] ) ) {
				$log_data['completion_tokens'] = (int) $token_usage['completion_tokens'];
			}
			if ( isset( $token_usage['completion_tokens_details']['reasoning_tokens'] ) ) {
				$log_data['reasoning_tokens'] = (int) $token_usage['completion_tokens_details']['reasoning_tokens'];
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'INFO',
				'Chat completion stream finished successfully.',
				$log_data,
				$sequence_id
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
		curl_close( $ch );
	}

	/**
	 * Sends a notification email to the site administrator when a rate limit
	 * is detected from a chat completion API.
	 *
	 * @param string $context Short identifier of where the rate limit occurred.
	 * @param array  $details Additional diagnostic information.
	 *
	 * @return void
	 */
	private function notify_rate_limit( $context, $details = [] ) {
		$admin_email = get_option( 'admin_email' );
		if ( empty( $admin_email ) ) {
			return;
		}

		$subject = sprintf(
			'[FE Search AI] Rate limit reached: %s',
			$context
		);

		$body  = "A rate limit error occurred in FE Search AI.\n\n";
		$body .= sprintf( "Context: %s\n", $context );
		foreach ( $details as $key => $value ) {
			$body .= sprintf( "%s: %s\n", $key, $value );
		}
		$body .= "\nSite URL: " . home_url( '/' ) . "\n";

		wp_mail( $admin_email, $subject, $body );
	}

	/**
	 * Performs non-streaming chat completion with structured output for OpenAI.
	 *
	 * When structured output is enabled, this method requests a JSON response
	 * from the OpenAI API, parses it, and extracts the answer_markdown field.
	 * The extracted text is then sent to the client via SSE for smooth display.
	 * On failure, it falls back to standard streaming.
	 *
	 * @since 0.9.0
	 *
	 * @param string $question        The end user's original question.
	 * @param array  $context_chunks  Retrieved context chunks to be added to the prompt.
	 * @param array  $history         Prior chat messages used to maintain conversation state.
	 * @param string $provider        The provider slug ('openai' or 'openai_compatible').
	 * @param string $sequence_id     Unique identifier for the processing sequence.
	 *
	 * @return void Outputs SSE responses with the extracted answer and terminates.
	 */
	private function structured_chat_completion_for_openai( $question, $context_chunks, $history, $provider, $sequence_id = '' ) {
		// Start the timer for System Log.
		$start_time = microtime( true );

		if ( 'openai_compatible' === $provider ) {
			$api_url = $this->options['provider']['openai_compatible_endpoint'] ?? '';
			$api_key = '';

			$encrypted_key = $this->options['provider']['openai_compatible_key'] ?? '';
			if ( is_string( $encrypted_key ) && '' !== $encrypted_key ) {
				$api_key = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
			}

			if ( empty( $api_url ) || empty( $api_key ) ) {
				$pro_settings      = get_option( 'fe_search_ai_pro_settings', [] );
				$provider_settings = is_array( $pro_settings ) ? ( $pro_settings['provider'] ?? [] ) : [];

				if ( empty( $api_url ) && is_array( $provider_settings ) ) {
					$api_url = $provider_settings['openai_compatible_endpoint'] ?? $api_url;
				}

				if ( empty( $api_key ) && is_array( $provider_settings ) ) {
					$pro_encrypted_key = $provider_settings['openai_compatible_api_key'] ?? '';
					if ( is_string( $pro_encrypted_key ) && '' !== $pro_encrypted_key ) {
						$api_key = FE_Search_AI_Encryption_Helper::decrypt( $pro_encrypted_key );
					}
				}
			}
		} else {
			$api_url = 'https://api.openai.com/v1/chat/completions';
			// Admin UI stores the key at provider.openai_key.
			$encrypted_key = $this->options['provider']['openai_key'] ?? '';

			$api_key = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		}

		if ( empty( $api_key ) || empty( $api_url ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Structured output failed: API Key or Endpoint URL is not set.',
				[ 'provider' => $provider ]
			);

			// Fallback to standard streaming.
			$this->stream_chat_completion( $question, $context_chunks, $provider, $history, $sequence_id );
			return;
		}

		$model = 'gpt-6-luna'; // Default.
		if ( $this->is_license_active ) {
			if ( 'openai_compatible' === $provider ) {
				$model = $this->options['model']['openai_compatible'] ?? $model;
			} else {
				$model = $this->options['model']['openai'] ?? [ 'type' => $model ];
				$model = ( isset( $model['type'] ) && 'custom' === $model['type'] ) ? $model['custom'] : $model['type'];
			}
		}

		// Log the start of the API call.
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Structured output chat completion started.',
			[
				'provider' => $provider,
				'model'    => $model,
			],
			$sequence_id
		);

		$messages = $this->build_prompt_messages(
			$question,
			$context_chunks,
			$history,
			false,
			$provider,
			$sequence_id
		);

		// Add instruction for structured output references.
		if ( ! empty( $messages ) && isset( $messages[0]['role'] ) && 'system' === $messages[0]['role'] ) {
			$messages[0]['content'] .= "\n\n## Structured Output Instructions\n" .
				"When providing your answer, you MUST include a 'references' field in your JSON response containing the URLs of the sources you actually referenced from the Search Results. " .
				"Only include URLs that you used to answer the user's question. " .
				'Do not include URLs that were not relevant to your answer.';
		}

		// Define JSON schema for structured output.
		$json_schema = [
			'type'                 => 'object',
			'properties'           => [
				'answer_markdown' => [
					'type'        => 'string',
					'description' => 'The answer in Markdown format.',
				],
				'references'      => [
					'type'        => 'array',
					'description' => 'List of URLs referenced in the answer.',
					'items'       => [
						'type'        => 'string',
						'description' => 'A URL from the search results.',
					],
				],
			],
			'required'             => [ 'answer_markdown', 'references' ],
			'additionalProperties' => false,
		];

		$body = [
			'model'           => $model,
			'messages'        => $messages,
			'stream'          => false,
			'response_format' => [
				'type'        => 'json_schema',
				'json_schema' => [
					'name'   => 'structured_answer',
					'strict' => true,
					'schema' => $json_schema,
				],
			],
		];

		$reasoning_effort = 'openai' === $provider ? self::resolve_openai_reasoning_effort( $model, 'structured', $provider ) : '';
		if ( '' !== $reasoning_effort ) {
			$body['reasoning_effort'] = $reasoning_effort;
		}

		// Reasoning models reject sampling parameters unless reasoning_effort
		// is "none", so only send temperature when the model supports it.
		if ( $this->model_supports_sampling_params( $model ) || 'none' === $reasoning_effort ) {
			$body['temperature'] = 0.1; // Set low temperature for RAG.
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		// Extend timeout for non-streaming requests.
		set_time_limit( 300 );

		$response = wp_remote_post(
			$api_url,
			[
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 300,
			]
		);

		$duration      = round( ( microtime( true ) - $start_time ) * 1000 );
		$http_status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$response_body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_wp_error( $response ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Structured output failed (WP HTTP Error). Falling back to streaming.',
				[
					'provider'      => $provider,
					'model'         => $model,
					'error_message' => $response->get_error_message(),
					'duration_ms'   => $duration,
				]
			);

			// Fallback to standard streaming.
			$this->stream_chat_completion( $question, $context_chunks, $provider, $history, $sequence_id );
			return;
		}

		if ( 200 !== $http_status ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Structured output failed (HTTP Error). Falling back to streaming.',
				[
					'provider'      => $provider,
					'model'         => $model,
					'http_status'   => $http_status,
					'duration_ms'   => $duration,
					'error_message' => is_array( $response_body ) ? mb_substr( (string) ( $response_body['error']['message'] ?? '' ), 0, 500 ) : '',
				]
			);

			// Fallback to standard streaming.
			$this->stream_chat_completion( $question, $context_chunks, $provider, $history, $sequence_id );
			return;
		}

		if ( empty( $response_body ) || ! isset( $response_body['choices'][0]['message']['content'] ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Structured output failed (Invalid response). Falling back to streaming.',
				[
					'provider'    => $provider,
					'model'       => $model,
					'duration_ms' => $duration,
				]
			);

			// Fallback to standard streaming.
			$this->stream_chat_completion( $question, $context_chunks, $provider, $history, $sequence_id );
			return;
		}

		$content = $response_body['choices'][0]['message']['content'];
		$parsed  = json_decode( $content, true );

		if ( ! is_array( $parsed ) || ! isset( $parsed['answer_markdown'] ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Structured output failed (JSON parse error). Falling back to streaming.',
				[
					'provider'    => $provider,
					'model'       => $model,
					'duration_ms' => $duration,
				]
			);

			// Fallback to standard streaming.
			$this->stream_chat_completion( $question, $context_chunks, $provider, $history, $sequence_id );
			return;
		}

		$answer_text = $parsed['answer_markdown'];
		$references  = $parsed['references'] ?? [];

		// Ensure UTF-8 encoding.
		if ( ! mb_check_encoding( $answer_text, 'UTF-8' ) ) {
			$answer_text = mb_convert_encoding( $answer_text, 'UTF-8', 'UTF-8' );
		}

		// Send the answer via SSE for smooth display.
		echo 'data: ' . wp_json_encode( [ 'text' => $answer_text ], JSON_UNESCAPED_UNICODE ) . "\n\n";

		// Send references if available.
		if ( ! empty( $references ) && is_array( $references ) ) {
			echo 'data: ' . wp_json_encode( [ 'references' => $references ], JSON_UNESCAPED_UNICODE ) . "\n\n";
		}

		echo "data: [DONE]\n\n";
		flush();

		$log_data = [
			'provider'    => $provider,
			'model'       => $model,
			'duration_ms' => $duration,
		];
		$usage    = $response_body['usage'] ?? null;
		if ( is_array( $usage ) ) {
			$log_data['tokens_used']       = (int) ( $usage['total_tokens'] ?? 0 );
			$log_data['prompt_tokens']     = (int) ( $usage['prompt_tokens'] ?? 0 );
			$log_data['completion_tokens'] = (int) ( $usage['completion_tokens'] ?? 0 );
			if ( isset( $usage['completion_tokens_details']['reasoning_tokens'] ) ) {
				$log_data['reasoning_tokens'] = (int) $usage['completion_tokens_details']['reasoning_tokens'];
			}
		}
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Structured output chat completed successfully.',
			$log_data,
			$sequence_id
		);
	}

	/**
	 * Streams chat completions from the Gemini API.
	 *
	 * Resolves the Gemini model and endpoint based on the current settings
	 * and license status, builds the prompt messages (including retrieved
	 * context and chat history), and then opens a streaming connection to
	 * the Gemini chat endpoint.
	 *
	 * The response is streamed back to the caller via Server-Sent Events (SSE)
	 * compatible output, and key events (start, errors, etc.) are recorded
	 * using FE_Search_AI_Logger when debug logging is enabled.
	 *
	 * @param string $question        The end user's original question.
	 * @param array  $context_chunks  Retrieved context chunks to be added to the prompt.
	 * @param array  $history         Prior chat messages used to maintain conversation state.
	 * @param string $provider        The provider slug for Gemini (e.g. 'google').
	 * @param string $sequence_id     Unique identifier for the processing sequence.
	 *
	 * @return void Outputs streamed SSE responses directly and terminates.
	 */
	private function stream_completion_for_gemini( $question, $context_chunks, $history, $provider, $sequence_id = '' ) {
		$start_time = microtime( true );

		echo 'data: ' . wp_json_encode( [ 'debug' => [ 'step' => 'inside_stream_completion_for_gemini', 'provider' => $provider ] ], JSON_UNESCAPED_UNICODE ) . "\n\n";
		flush();

		// Admin UI stores the key at provider.google_key.
		$encrypted_key = $this->options['provider']['google_key'] ?? '';
		$api_key       = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion failed: API Key or Endpoint URL is not set.',
				[ 'provider' => $provider ]
			);

			echo 'data: ' . wp_json_encode( [ 'text' => __( 'Error: Google API key is not set.', 'fe-search-ai' ) ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			echo "data: [DONE]\n\n";
			flush();
			return;
		}

		$model = 'gemini-3.5-flash-lite'; // Default
		if ( $this->is_license_active ) {
			// Read Gemini model settings from Pro options (fe_search_ai_pro_settings).
			$pro_settings   = get_option( 'fe_search_ai_pro_settings', [] );
			$google_options = $pro_settings['model']['google_model'] ?? [];
			if ( is_array( $google_options ) ) {
				$type   = $google_options['type'] ?? '';
				$custom = $google_options['custom'] ?? '';
				if ( 'custom' === $type && '' !== trim( (string) $custom ) ) {
					$model = $custom;
				} elseif ( '' !== $type ) {
					$model = $type;
				}
			}
		}

		// INFO: Log the start of the API call.
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Chat completion stream started.',
			[
				'provider' => $provider,
				'model'    => $model,
			],
			$sequence_id
		);

		$messages = self::build_prompt_messages(
			$question,
			$context_chunks,
			$history,
			false,
			$provider,
			$sequence_id
		);

		// DEBUG: Log the final system prompt that will be sent to the AI
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$system_prompt_text = '';
			foreach ( $messages as $message ) {
				if ( 'system' === ( $message['role'] ?? '' ) ) {
					$system_prompt_text = (string) $message['content'];
				}
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'System prompt prepared for chat completion.',
				[
					'provider'             => $provider,
					'system_prompt_length' => strlen( (string) $system_prompt_text ),
					'system_prompt_hash'   => md5( (string) $system_prompt_text ),
					'message_cnt'          => is_array( $messages ) ? count( $messages ) : 0,
				],
				$sequence_id
			);
		}

		// DEBUG: Log a view of the prompt payload before sending to Gemini.
		// - System prompt: full text
		// - Context chunks: each summarized as permalink + first ~80 chars of content
		// - Question: original user question (without embedded Site Information)
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$messages_copy = $messages;
			$system_length = 0;
			$system_hash   = '';
			foreach ( $messages_copy as $message_copy ) {
				if ( 'system' === ( $message_copy['role'] ?? '' ) ) {
					$system_text   = (string) ( $message_copy['content'] ?? '' );
					$system_length = strlen( $system_text );
					$system_hash   = md5( $system_text );
				}
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'Prompt payload prepared for provider request.',
				[
					'provider'             => $provider,
					'message_cnt'          => is_array( $messages_copy ) ? count( $messages_copy ) : 0,
					'question_length'      => strlen( (string) $question ),
					'system_prompt_length' => $system_length,
					'system_prompt_hash'   => $system_hash,
					'context_chunk_count'  => is_array( $context_chunks ) ? count( $context_chunks ) : 0,
				],
				$sequence_id
			);
		}

		// build_prompt_messages() appends the system message last, so the
		// system prompt must be located by role, not by array position.
		// Taking the first element would misread a history message as the
		// system prompt and leave 'model' as the first content role, which
		// Gemini rejects with a 400 INVALID_ARGUMENT error.
		$system_prompt_text = '';
		$gemini_contents    = [];
		foreach ( $messages as $message ) {
			if ( 'system' === ( $message['role'] ?? '' ) ) {
				$system_prompt_text = (string) $message['content'];
				continue;
			}
			$role = ( 'assistant' === $message['role'] ) ? 'model' : 'user';
			if ( ! empty( $gemini_contents ) && end( $gemini_contents )['role'] === $role ) {
				continue;
			}
			$gemini_contents[] = [
				'role'  => $role,
				'parts' => [
					[ 'text' => $message['content'] ],
				],
			];
		}

		// Gemini requires at least one content entry; the current question
		// already lives in the system prompt, so reuse it as the user turn
		// only when history produced no usable messages.
		if ( empty( $gemini_contents ) ) {
			$gemini_contents[] = [
				'role'  => 'user',
				'parts' => [
					[ 'text' => $question ],
				],
			];
		}

		$api_url = sprintf(
			'https://generativelanguage.googleapis.com/v1beta/models/%s:streamGenerateContent?alt=sse&key=%s',
			$model,
			$api_key
		);

		$body = [
			'contents'          => $gemini_contents,
			'systemInstruction' => [
				'parts' => [
					[ 'text' => $system_prompt_text ],
				],
			],
		];

		// Gemini 3.x and later models reject sampling parameters such as
		// temperature with a 400 INVALID_ARGUMENT error.
		if ( self::gemini_supports_sampling_params( $model ) ) {
			$body['generationConfig'] = [
				'temperature' => 0.1, // Set low temperature for RAG.
			];
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		// cURL is required for Server-Sent Events (SSE) streaming which wp_remote_get() does not support.
		$ch = curl_init();
		curl_setopt( $ch, CURLOPT_URL, $api_url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, wp_json_encode( $body ) );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ 'Content-Type: application/json' ] );
		$token_usage = null;
		curl_setopt(
			$ch,
			CURLOPT_WRITEFUNCTION,
			function ( $curl, $data ) use ( &$token_usage ) {
				if ( connection_aborted() ) {
					// The visitor stopped the response; abort the upstream transfer.
					return 0;
				}

				$lines = explode( "\n", $data );

				foreach ( $lines as $line_index => $line ) {
					if ( strpos( $line, 'data: ' ) === 0 ) {

						$json_data = substr( $line, 6 );
						$chunk     = json_decode( $json_data, true );

						// The final chunk carries token usage metadata.
						if ( is_array( $chunk ) && isset( $chunk['usageMetadata'] ) && is_array( $chunk['usageMetadata'] ) ) {
							$token_usage = $chunk['usageMetadata'];
						}

						if ( is_array( $chunk ) && isset( $chunk['candidates'][0]['content']['parts'][0]['text'] ) ) {

							$content = $chunk['candidates'][0]['content']['parts'][0]['text'];

							/**
							 * Filters a chunk of the AI's response text right before it is sent to the user.
							 *
							 * This hook allows for real-time censorship or modification of the AI's output
							 * as it is being streamed.
							 *
							 * @since 0.9.0
							 *
							 * @param string $content The text chunk generated by the AI model.
							 */
							// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
							// Hook name is properly prefixed with fe_search_ai_.
							$content = apply_filters( 'fe_search_ai_preprocess_model_response', $content );

							echo 'data: ' . wp_json_encode( [ 'text' => $content ], JSON_UNESCAPED_UNICODE ) . "\n\n";
							if ( ob_get_level() > 0 ) {
								ob_flush();
							}
							flush();
						}
					}
				}
				return strlen( $data );
			}
		);

		// Execute the request.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		curl_exec( $ch );

		// Surface upstream HTTP failures to the client instead of ending
		// the stream silently.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		$http_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		if ( curl_errno( $ch ) ) {
			echo 'data: ' . wp_json_encode( [ 'error' => 'Upstream request failed.' ], JSON_UNESCAPED_UNICODE ) . "\n\n";
		} elseif ( 200 !== $http_code ) {
			echo 'data: ' . wp_json_encode( [ 'error' => 'Provider request failed (HTTP ' . $http_code . ').' ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion stream failed (upstream HTTP error).',
				[
					'provider'    => $provider,
					'model'       => $model,
					'http_status' => $http_code,
				]
			);
		}
		echo "data: [DONE]\n\n";
		flush();

		// Calculate the total duration.
		$duration = round( ( microtime( true ) - $start_time ) * 1000 );

		// Check for cURL errors after execution.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		if ( curl_errno( $ch ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion stream failed (cURL Error).',
				[
					'provider'      => $provider,
					'model'         => $model,
					'error_message' => curl_error( $ch ),
					'duration_ms'   => $duration,
				]
			);
		} else {
			$log_data = [
				'provider'    => $provider,
				'model'       => $model,
				'duration_ms' => $duration,
				'tokens_used' => (int) ( $token_usage['totalTokenCount'] ?? 0 ),
			];
			if ( isset( $token_usage['promptTokenCount'] ) ) {
				$log_data['prompt_tokens'] = (int) $token_usage['promptTokenCount'];
			}
			if ( isset( $token_usage['candidatesTokenCount'] ) ) {
				$log_data['completion_tokens'] = (int) $token_usage['candidatesTokenCount'];
			}
			if ( isset( $token_usage['thoughtsTokenCount'] ) ) {
				$log_data['reasoning_tokens'] = (int) $token_usage['thoughtsTokenCount'];
			}
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'INFO',
				'Chat completion stream finished successfully.',
				$log_data
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
		curl_close( $ch );
	}

	/**
	 * Streams chat completions from the Anthropic Claude API.
	 *
	 * Resolves the Claude model and endpoint based on the current settings
	 * and license status, builds the prompt messages (including retrieved
	 * context and chat history), and then opens a streaming connection to
	 * the Claude messages endpoint.
	 *
	 * The response is streamed back to the caller via Server-Sent Events (SSE)
	 * compatible output, and key events (start, errors, etc.) are recorded
	 * using FE_Search_AI_Logger when debug logging is enabled.
	 *
	 * @param string $question        The end user's original question.
	 * @param array  $context_chunks  Retrieved context chunks to be added to the prompt.
	 * @param array  $history         Prior chat messages used to maintain conversation state.
	 * @param string $provider        The provider slug for Claude (e.g. 'anthropic').
	 * @param string $sequence_id     Unique identifier for the processing sequence.
	 *
	 * @return void Outputs streamed SSE responses directly and terminates.
	 */
	private function stream_completion_for_claude( $question, $context_chunks, $history, $provider, $sequence_id = '' ) {
		// Start the timer.
		$start_time = microtime( true );

		// Admin UI stores the key at provider.anthropic_key.
		$encrypted_key = $this->options['provider']['anthropic_key'] ?? '';
		$api_key       = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion failed: API Key or Endpoint URL is not set.',
				[ 'provider' => $provider ]
			);

			echo 'data: ' . wp_json_encode(
				[ 'text' => __( 'Error: Anthropic API key not set.', 'fe-search-ai' ) ]
			) . "\n\n";
			echo "data: [DONE]\n\n";
			flush();
			return;
		}

		$model = 'claude-sonnet-5-5'; // Default
		if ( $this->is_license_active ) {
			// Read Pro settings for model selection.
			$pro_settings    = get_option( 'fe_search_ai_pro_settings', [] );
			$anthropic_model = $pro_settings['model']['anthropic_model'] ?? [ 'type' => $model, 'custom' => '' ];
			$model           = ( 'custom' === $anthropic_model['type'] ) ? $anthropic_model['custom'] : $anthropic_model['type'];
		}

		// INFO: Log the start of the API call.
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Chat completion stream started.',
			[
				'provider' => $provider,
				'model'    => $model,
			],
			$sequence_id
		);

		$messages = self::build_prompt_messages(
			$question,
			$context_chunks,
			$history,
			true,
			$provider,
			$sequence_id
		);

		// DEBUG: Log the final system prompt that will be sent to the AI
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'System prompt prepared for chat completion.',
				[
					'provider'             => $provider,
					'system_prompt_length' => strlen( (string) ( $messages['system'] ?? '' ) ),
					'system_prompt_hash'   => md5( (string) ( $messages['system'] ?? '' ) ),
					'message_cnt'          => is_array( $messages['messages'] ?? null ) ? count( $messages['messages'] ) : 0,
				],
				$sequence_id
			);
		}

		$body = [
			'model'      => $model,
			'max_tokens' => 4096,
			'messages'   => $messages['messages'],
			'stream'     => true,
		];

		// Claude 5.x and later models run adaptive thinking permanently and
		// reject sampling parameters such as temperature.
		if ( self::claude_supports_sampling_params( $model ) ) {
			$body['temperature'] = 0.1; // Set low temperature for RAG.
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		// cURL is required for Server-Sent Events (SSE) streaming which wp_remote_get() does not support.
		$ch = curl_init();
		curl_setopt( $ch, CURLOPT_URL, 'https://api.anthropic.com/v1/messages' );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, wp_json_encode( $body ) );
		curl_setopt(
			$ch,
			CURLOPT_HTTPHEADER,
			[
				'Content-Type: application/json',
				'x-api-key: ' . $api_key,
				'anthropic-version: 2023-06-01',
			]
		);
		$token_usage = [ 'input_tokens' => 0, 'output_tokens' => 0 ];
		curl_setopt(
			$ch,
			CURLOPT_WRITEFUNCTION,
			function ( $curl, $data ) use ( &$token_usage ) {
				if ( connection_aborted() ) {
					// The visitor stopped the response; abort the upstream transfer.
					return 0;
				}

				$lines = explode( "\n", $data );

				foreach ( $lines as $line ) {
					$trimmed_line = trim( $line );
					if ( strpos( $trimmed_line, 'data: ' ) === 0 ) {

						$json_data = substr( $trimmed_line, 6 );
						$chunk     = json_decode( $json_data, true );

						if ( isset( $chunk['type'] ) && 'message_start' === $chunk['type'] ) {
							$token_usage['input_tokens'] = (int) ( $chunk['message']['usage']['input_tokens'] ?? 0 );
						} elseif ( isset( $chunk['type'] ) && 'message_delta' === $chunk['type'] && isset( $chunk['usage'] ) ) {
							$token_usage['output_tokens'] = (int) ( $chunk['usage']['output_tokens'] ?? 0 );
						}

						if ( isset( $chunk['type'] )
						&& 'content_block_delta' === $chunk['type']
						&& isset( $chunk['delta']['type'] ) && 'text_delta' === $chunk['delta']['type'] ) {

							$content = $chunk['delta']['text'];

							/**
							 * Filters a chunk of the AI's response text right before it is sent to the user.
							 *
							 * This hook allows for real-time censorship or modification of the AI's output
							 * as it is being streamed.
							 *
							 * @since 0.9.0
							 *
							 * @param string $content The text chunk generated by the AI model.
							 */
							// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
							// Hook name is properly prefixed with fe_search_ai_.
							$content = apply_filters( 'fe_search_ai_preprocess_model_response', $content );

							echo 'data: ' . wp_json_encode( [ 'text' => $content ], JSON_UNESCAPED_UNICODE ) . "\n\n";

							if ( ob_get_level() > 0 ) {
								ob_flush();
							}
							flush();
						}
					}
				}
				return strlen( $data );
			}
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		curl_exec( $ch );

		// Surface upstream HTTP failures to the client instead of ending
		// the stream silently.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		$http_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		if ( curl_errno( $ch ) ) {
			echo 'data: ' . wp_json_encode( [ 'error' => 'Upstream request failed.' ], JSON_UNESCAPED_UNICODE ) . "\n\n";
		} elseif ( 200 !== $http_code ) {
			echo 'data: ' . wp_json_encode( [ 'error' => 'Provider request failed (HTTP ' . $http_code . ').' ], JSON_UNESCAPED_UNICODE ) . "\n\n";
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion stream failed (upstream HTTP error).',
				[
					'provider'    => $provider,
					'model'       => $model,
					'http_status' => $http_code,
				]
			);
		}
		echo "data: [DONE]\n\n";
		flush();

		// Calculate the total duration.
		$duration = round( ( microtime( true ) - $start_time ) * 1000 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		if ( curl_errno( $ch ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Chat completion stream failed (cURL Error).',
				[
					'provider'      => $provider,
					'model'         => $model,
					'error_message' => curl_error( $ch ),
					'duration_ms'   => $duration,
				]
			);
		} else {
			$log_data = [
				'provider'          => $provider,
				'model'             => $model,
				'duration_ms'       => $duration,
				'tokens_used'       => (int) ( $token_usage['input_tokens'] + $token_usage['output_tokens'] ),
				'prompt_tokens'     => (int) $token_usage['input_tokens'],
				'completion_tokens' => (int) $token_usage['output_tokens'],
			];
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'INFO',
				'Chat completion stream finished successfully.',
				$log_data
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
		curl_close( $ch );
	}

	/**
	 * Builds a provider-agnostic messages array for chat completion APIs.
	 *
	 * Assembles the system prompt (including site-specific rules and language
	 * instructions), attaches retrieved context chunks, and merges prior chat
	 * history with the current user question into a unified messages structure.
	 * This structure is then consumed by provider-specific streaming methods
	 * (OpenAI, Gemini, Claude, etc.).
	 *
	 * @param string $question       The end user's original question.
	 * @param array  $context_chunks Retrieved context chunks to be injected into the prompt.
	 * @param array  $history        Prior conversation history messages.
	 * @param bool   $for_claude     Whether to format messages for Claude's API shape.
	 * @param string $provider       The provider slug for prompt selection and logging.
	 * @param string $sequence_id    Unique identifier for the processing sequence.
	 * @return array The messages payload ready to be sent to the chat API.
	 */
	public function build_prompt_messages( $question, $context_chunks, $history, $for_claude = false, $provider = 'openai', $sequence_id = '' ) {
		$context_str = '';

		// Get the default prompt
		$system_prompt = self::get_default_system_prompt();

		// If there is a basic prompt, overwrite with it.
		$custom_prompts = get_option( 'fe_search_ai_custom_prompts', [] );
		$free_prompt    = $custom_prompts['system_prompt'] ?? '';
		if ( ! empty( $free_prompt ) ) {
			$system_prompt = $free_prompt;
		}

		// If the Pro version is enabled and there are model-specific settings, they will overwrite accordingly.
		if ( $this->is_license_active ) {
			$model_specific_prompts = $custom_prompts['custom_prompts'] ?? [];

			if ( ! empty( $model_specific_prompts[ $provider ] ) ) {
				$system_prompt = $model_specific_prompts[ $provider ];
			}
		}

		// Get site info for placeholders (but don't replace yet)
		$site_info    = get_option( 'fe_search_ai_site_info', [] );
		$site_name    = $site_info['site_name'] ?? get_bloginfo( 'name' );
		$site_purpose = $site_info['site_purpose'] ?? get_bloginfo( 'description' );
		$site_url     = home_url( '/' );

		// Resolve the language the answer should be written in, but only when
		// the effective system prompt contains the {answer_language}
		// placeholder. The default prompt ships a "## Language Rule" section
		// with the placeholder; site owners can move, edit, or remove that
		// section in a custom prompt to control the answer language
		// themselves. Resolution order: language detected from the question,
		// then the language provided by an active multilingual plugin, then
		// the WordPress locale, with Japanese as the final fallback.
		$answer_lang_code = '';
		if ( false !== strpos( $system_prompt, '{answer_language}' ) ) {
			$answer_lang_code = $this->resolve_answer_lang_code( (string) $question, is_array( $history ) ? $history : [] );
		}

		// Append the page the visitor is currently viewing so that demonstratives
		// such as "this" resolve to that page even without an explicit referent.
		if ( $this->context_post instanceof \WP_Post ) {
			$context_title     = get_the_title( $this->context_post );
			$context_permalink = get_permalink( $this->context_post );
			$system_prompt    .= "\n\n## Current Page\n" .
				"The user is currently viewing the page titled \"{$context_title}\" ({$context_permalink}). " .
				"When the user's question uses a demonstrative such as \"this\", \"this page\", \"これ\", \"この\", \"その\", or \"こちら\" without an explicit referent, interpret it as referring to this page. " .
				'Search Results items marked "Source: current page" are excerpts from this page; prioritize them when the question concerns the page.';
		}

		if ( '' !== $this->turn_instruction ) {
			$system_prompt .= $this->turn_instruction;
		}

		// Add Gemini-specific constraints to prevent hallucination
		// @TODO: Temporarily commented out for testing

		/*
		Gemini-specific constraints are temporarily disabled for testing.

		if ( $provider === 'google' ) {
			$system_prompt .= "\n\nGEMINI INSTRUCTIONS:\n" .
				"You MUST only use the job postings listed under 'REAL JOB POSTINGS FROM THE WEBSITE'.\n" .
				"Do NOT create any fake job information.\n" .
				"Use the exact URLs provided.\n" .
				"If no relevant jobs exist, say: 申し訳ありませんが、その情報は見つかりませんでした。サイト内で関連情報をお探しいただけますでしょうか？\n" .
				"Follow the response format examples provided below.\n";
		}
		*/

		/**
		 * Filters the final system prompt before it is sent to the AI.
		 *
		 * This hook allows developers to programmatically modify the system prompt
		 * to change the AI's behavior, add rules, or tailor its personality.
		 *
		 * @since 0.9.0
		 *
		 * @param string $system_prompt The system prompt string to be sent to the AI model.
		 * @param string $provider      The slug of the current AI provider (e.g., 'openai', 'google').
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$system_prompt = apply_filters( 'fe_search_ai_system_prompt', $system_prompt, $provider );

		// Initialize context string.
		$context_str = '';

		// Legal links are managed under Privacy > Legal Documents.
		$links           = $this->options['display']['links'] ?? [];
		$terms_page_id   = $links['terms_page_id'] ?? 0;
		$privacy_page_id = $links['privacy_page_id'] ?? 0;

		// Build legal document context.
		$legal_context = '';
		if ( $terms_page_id ) {
			$page = get_post( $terms_page_id );
			if ( $page ) {
				$legal_context .= "--- START: Terms of Service ---\n" . wp_strip_all_tags( $page->post_content ) . "\n--- END: Terms of Service ---\n\n";
			}
		}
		if ( $privacy_page_id ) {
			$page = get_post( $privacy_page_id );
			if ( $page ) {
				$legal_context .= "--- START: Privacy Policy ---\n" . wp_strip_all_tags( $page->post_content ) . "\n--- END: Privacy Policy ---\n\n";
			}
		}

		// Construct search results context from content chunks.
		if ( ! empty( $context_chunks ) ) {
			foreach ( $context_chunks as $chunk ) {
				$post_id    = $chunk['post_id'] ?? 0;
				$post_title = $chunk['title'] ?? 'Untitled';
				$post_date  = '';
				$metadata   = [];

				// Get post data if we have a valid ID
				if ( $post_id > 0 ) {
					$post = get_post( $post_id );
					if ( $post ) {
						$post_date = gmdate( 'Y-m-d', strtotime( $post->post_date ) );

						// Get taxonomy metadata
						$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
						foreach ( $taxonomies as $taxonomy ) {
							if ( $taxonomy->public ) {
								$terms = get_the_terms( $post_id, $taxonomy->name );
								if ( $terms && ! is_wp_error( $terms ) ) {
									foreach ( $terms as $term ) {
										$metadata[] = '[' . $taxonomy->label . ':' . $term->name . ']';
									}
								}
							}
						}
					}
				}

				// Build compact format
				$context_str .= "--- ITEM ---\n";
				$context_str .= "ID: {$post_id}\n";
				$context_str .= "Title: {$post_title}\n";
				$context_str .= "URL: {$chunk['permalink']}\n";
				$context_str .= "Date: {$post_date}\n";
				if ( 'current_page' === ( $chunk['source'] ?? '' ) ) {
					$context_str .= "Source: current page\n";
				}
				if ( ! empty( $metadata ) ) {
					$context_str .= 'Metadata: ' . implode( '', $metadata ) . "\n";
				}

				// Extract only the content part, removing metadata that's already included above.
				// The original chunk text is the default basis for answers so they stay
				// grounded in the source; summaries serve as embedding and reranking input.
				$summary_text = isset( $chunk['summary_text'] ) ? (string) $chunk['summary_text'] : '';
				$raw_content  = isset( $chunk['content_chunk'] ) ? (string) $chunk['content_chunk'] : '';

				/**
				 * Filters whether answer context prefers generated summaries over the original chunk text.
				 *
				 * Return true to restore the legacy behavior of preferring summaries
				 * as the answer context.
				 *
				 * @since 1.5.2
				 *
				 * @param bool $prefer_summary Whether to prefer summaries. Default false.
				 */
				// Hook name is properly prefixed with fe_search_ai_.
				$prefer_summary = (bool) apply_filters( 'fe_search_ai_context_prefer_summary', false );

				if ( $prefer_summary && '' !== trim( $summary_text ) ) {
					$content_only = $summary_text;
				} elseif ( '' !== trim( $raw_content ) ) {
					$content_only = $raw_content;
				} else {
					$content_only = $summary_text;
				}

				$clean_content = [];
				if ( false !== strpos( $content_only, "\nContent:\n" ) || 0 === strpos( $content_only, 'Content:' ) ) {
					// Remove metadata lines from content if they exist
					$content_lines      = explode( "\n", $content_only );
					$in_content_section = false;

					foreach ( $content_lines as $line ) {
						// Skip metadata lines that are already handled above
						if ( preg_match( '/^(ID:|Title:|URL:|Date:|Metadata:)/', $line ) ) {
							$in_content_section = false;
							continue;
						}

						// Start collecting content after "Content:" line
						if ( 'Content:' === $line || $in_content_section ) {
							$in_content_section = true;
							if ( 'Content:' !== $line ) {
								$clean_content[] = $line;
							}
						}
					}
				} else {
					// summary_text is typically plain text; use it as-is.
					$clean_content = [ trim( $content_only ) ];
				}

				$context_str .= "Content:\n" . implode( "\n", $clean_content ) . "\n";
				$context_str .= "--- END ITEM ---\n\n";
			}
		}

		// Append legal documents after search results, if any.
		if ( ! empty( $legal_context ) ) {
			$context_str .= "\n--- Legal Documents ---\n" . $legal_context;
		}

		// Ensure there is content when no context exists. A turn where the
		// decision gate skipped retrieval (answer/clarify) gets a different
		// placeholder than a search that found nothing, so the model does
		// not read it as "no matching content exists on the site".
		if ( '' === $context_str ) {
			$context_str = $this->retrieval_skipped
				? '[No site search was performed for this turn]'
				: '[No relevant information found for this query]';
		}

		// Now replace all placeholders with the constructed values
		$system_prompt = str_replace( '{site_name}', $site_name, $system_prompt );
		$system_prompt = str_replace( '{site_purpose}', $site_purpose, $system_prompt );
		$system_prompt = str_replace( '{site_url}', $site_url, $system_prompt );
		$system_prompt = str_replace( '{context_content}', $context_str, $system_prompt );
		$system_prompt = str_replace( '{user_question}', $question, $system_prompt );
		$system_prompt = str_replace( '{answer_language}', $answer_lang_code, $system_prompt );

		/**
		 * Filters the final system prompt after all placeholders have been replaced.
		 *
		 * This hook allows you to access and modify the complete system prompt
		 * with all placeholders (site_name, context_content, etc.) already expanded.
		 *
		 * @since 0.9.0
		 *
		 * @param string $system_prompt The complete system prompt with all placeholders replaced.
		 * @param string $provider      The AI provider being used (openai, google, anthropic).
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$system_prompt = apply_filters( 'fe_search_ai_final_system_prompt', $system_prompt, $provider );

		// Debug: Log final system prompt after all replacements
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'Final system prompt prepared after replacements.',
				[
					'provider'             => $provider,
					'system_prompt_length' => strlen( (string) $system_prompt ),
					'system_prompt_hash'   => md5( (string) $system_prompt ),
				],
				$sequence_id
			);
		}

		/**
		 * Filter the conversation history to remove empty assistant messages.
		 *
		 * During streaming, an empty 'assistant' message might be added as a
		 * placeholder. This cleanup ensures that only messages with actual
		 * content are sent back to the AI in subsequent requests.
		 *
		 * @var array $messages The cleaned conversation history.
		 */
		$messages = array_filter(
			$history,
			function ( $msg ) {
				return ! ( isset( $msg['role'] ) && 'assistant' === $msg['role'] && empty( trim( $msg['content'] ) ) );
			}
		);

		// Initialize final messages array
		$final_messages = [];

		// Debug: Log the context being sent to AI
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'DEBUG',
				'Context prepared for provider request.',
				[
					'provider'            => $provider,
					'context_length'      => strlen( (string) $context_str ),
					'context_hash'        => md5( (string) $context_str ),
					'context_chunk_count' => is_array( $context_chunks ) ? count( $context_chunks ) : 0,
				],
				$sequence_id
			);
		}

		// Add conversation history
		foreach ( $messages as $msg ) {
			$final_messages[] = $msg;
		}

		// Add the complete prompt as system message (for OpenAI & Gemini)
		// For Claude (new API), we will prepend it as a user message instead.
		if ( ! $for_claude ) {
			$final_messages[] = [
				'role'    => 'system',
				'content' => $system_prompt,
			];
		}

		// Return the final data in the format specified by the provider.
		if ( $for_claude ) {
			// For Claude (new API), prepend system prompt as a user message.
			array_unshift( $final_messages, [ 'role' => 'user', 'content' => $system_prompt ] );
			return [ 'messages' => array_values( $final_messages ), 'system' => $system_prompt ];
		} else { // for OpenAI & Gemini
			return $final_messages;
		}
	}

	/**
	 * Resolves the language code the assistant should answer in.
	 *
	 * The priority order is: (1) an explicit language request found in the
	 * question or recent user messages ("英語でもOK？", "please answer in
	 * English"), (2) the language detected from the user's question text,
	 * (3) the language provided by an active multilingual plugin (explicit
	 * `lang` request parameter, the context post's language, or the
	 * plugin's request-time API), (4) the WordPress locale, and
	 * (5) Japanese as a last resort.
	 *
	 * @since 1.4.0
	 * @param string $question The end user's question.
	 * @param array  $history  Sanitized conversation history.
	 * @return string Language code such as 'ja' or 'en'.
	 */
	private function resolve_answer_lang_code( string $question, array $history = [] ): string {
		$locale = self::detect_requested_language( $question, $history );

		if ( '' === $locale ) {
			$locale = self::detect_text_language( $question );
		}

		if ( '' === $locale ) {
			$locale = $this->resolve_plugin_locale();
		}

		if ( '' === $locale ) {
			$locale = (string) get_locale();
		}

		$code = strstr( $locale, '_', true );
		if ( false === $code ) {
			$code = $locale;
		}
		$code = '' !== $code ? $code : 'ja';

		/**
		 * Filters the resolved answer language code.
		 *
		 * Runs after all built-in resolvers (explicit request, script
		 * detection, multilingual plugin, site locale), so it can override
		 * the injected `{answer_language}` value unconditionally.
		 *
		 * @since 1.5.0
		 *
		 * @param string $code     Resolved language code (e.g. 'ja', 'en').
		 * @param string $question The end user's question.
		 * @param array  $history  Sanitized conversation history.
		 */
		return (string) apply_filters( 'fe_search_ai_answer_language', $code, $question, $history );
	}

	/**
	 * Detects an explicit answer-language request in the conversation.
	 *
	 * Scans the current question first, then earlier user messages from
	 * newest to oldest, so a request such as "英語でもOK？" keeps applying
	 * to later turns until the user requests a different language. Only
	 * request-context phrasing counts — a content mention like
	 * "英語の仕事はありますか" does not switch the language.
	 *
	 * @since 1.5.0
	 * @param string $question Current user question.
	 * @param array  $history  Sanitized conversation history.
	 * @return string Requested language code, or '' when none is requested.
	 */
	private static function detect_requested_language( string $question, array $history ): string {
		$code = self::requested_language_in_text( $question );
		if ( '' !== $code ) {
			return $code;
		}

		for ( $i = count( $history ) - 1; $i >= 0; --$i ) {
			$message = $history[ $i ];
			if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			$content = isset( $message['content'] ) && is_string( $message['content'] ) ? $message['content'] : '';
			if ( '' === $content ) {
				continue;
			}
			$code = self::requested_language_in_text( $content );
			if ( '' !== $code ) {
				return $code;
			}
		}
		return '';
	}

	/**
	 * Finds a language request inside a single text.
	 *
	 * Japanese requests require the language name to be followed by a
	 * request marker ("英語で", "英語でも", "日本語にして" ...). Latin-script
	 * requests require a request verb within a short window before the
	 * language name ("answer in English") or a qualifier after it
	 * ("English please"), so content phrases like "jobs in English" do not
	 * trigger a switch.
	 *
	 * @since 1.5.0
	 * @param string $text Text to inspect.
	 * @return string Language code, or '' when no request is found.
	 */
	private static function requested_language_in_text( string $text ): string {
		static $ja_names = null;
		if ( null === $ja_names ) {
			$ja_names = [
				'英語'      => 'en',
				'日本語'     => 'ja',
				'中国語'     => 'zh',
				'台湾語'     => 'zh',
				'韓国語'     => 'ko',
				'フランス語'   => 'fr',
				'ドイツ語'    => 'de',
				'スペイン語'   => 'es',
				'ポルトガル語'  => 'pt',
				'イタリア語'   => 'it',
				'ロシア語'    => 'ru',
				'アラビア語'   => 'ar',
				'タイ語'     => 'th',
				'ベトナム語'   => 'vi',
				'インドネシア語' => 'id',
				'ヒンディー語'  => 'hi',
				'オランダ語'   => 'nl',
			];
		}
		static $latin_names = null;
		if ( null === $latin_names ) {
			$latin_names = [
				'english'    => 'en',
				'japanese'   => 'ja',
				'chinese'    => 'zh',
				'korean'     => 'ko',
				'french'     => 'fr',
				'français'   => 'fr',
				'german'     => 'de',
				'deutsch'    => 'de',
				'spanish'    => 'es',
				'español'    => 'es',
				'portuguese' => 'pt',
				'português'  => 'pt',
				'italian'    => 'it',
				'italiano'   => 'it',
				'russian'    => 'ru',
				'arabic'     => 'ar',
				'thai'       => 'th',
				'vietnamese' => 'vi',
				'indonesian' => 'id',
				'hindi'      => 'hi',
				'dutch'      => 'nl',
			];
		}

		if ( preg_match( '/(英語|日本語|中国語|台湾語|韓国語|フランス語|ドイツ語|スペイン語|ポルトガル語|イタリア語|ロシア語|アラビア語|タイ語|ベトナム語|インドネシア語|ヒンディー語|オランダ語)(?:でも?|にして|に変更|に戻|で答え|でお願い|でOK|でいい|がいい|が良い|を使って|を希望|で話)/u', $text, $m ) ) {
			return $ja_names[ $m[1] ] ?? '';
		}

		$lang_alt = implode( '|', array_keys( $latin_names ) );
		if ( preg_match( '/\b(?:answer|respond|reply|write|speak|talk|use|switch|change|translate|continue)\b[^.!?]{0,30}?\b(' . $lang_alt . ')\b/i', $text, $m ) ) {
			return $latin_names[ strtolower( $m[1] ) ] ?? '';
		}
		if ( preg_match( '/\b(' . $lang_alt . ')\s+(?:please|only|mode|preferred)\b/i', $text, $m ) ) {
			return $latin_names[ strtolower( $m[1] ) ] ?? '';
		}

		return '';
	}

	/**
	 * Detects the language of a text from its Unicode script ranges.
	 *
	 * Only scripts that map to a single language are reported. Han-only
	 * text is ambiguous between Japanese and Chinese, and Latin-only text
	 * cannot be attributed reliably, so both return an empty string and
	 * leave the decision to the lower-priority resolvers.
	 *
	 * @since 1.4.0
	 * @param string $text Text to inspect.
	 * @return string Language code ('ja', 'ko', 'ru', 'ar'), or '' when ambiguous.
	 */
	private static function detect_text_language( string $text ): string {
		if ( '' === $text ) {
			return '';
		}

		// Hiragana, Katakana, and Katakana phonetic extensions occur only in Japanese.
		if ( preg_match( '/[\x{3040}-\x{30FF}\x{31F0}-\x{31FF}]/u', $text ) ) {
			return 'ja';
		}
		// Hangul jamo and syllables.
		if ( preg_match( '/[\x{1100}-\x{11FF}\x{AC00}-\x{D7AF}]/u', $text ) ) {
			return 'ko';
		}
		// Cyrillic.
		if ( preg_match( '/[\x{0400}-\x{04FF}]/u', $text ) ) {
			return 'ru';
		}
		// Arabic.
		if ( preg_match( '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}]/u', $text ) ) {
			return 'ar';
		}

		return '';
	}

	/**
	 * Resolves the answer locale provided by an active multilingual plugin.
	 *
	 * Chat requests are served through the REST API, where multilingual
	 * plugins do not reliably set their current language, so the explicit
	 * `lang` request parameter and the context post's language are checked
	 * before the plugin's request-time APIs.
	 *
	 * @since 1.4.0
	 * @return string Locale such as 'en_US' or language slug such as 'en',
	 *                or '' when no language is found.
	 */
	private function resolve_plugin_locale(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language hint sent by the frontend; sanitised below.
		$req_lang = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';

		if ( '' !== $req_lang ) {
			if ( function_exists( 'PLL' ) && isset( PLL()->model ) ) {
				$language = PLL()->model->get_language( $req_lang );
				if ( ! empty( $language ) && ! empty( $language->locale ) ) {
					return (string) $language->locale;
				}
			}
			if ( function_exists( 'bogo_get_closest_locale' ) ) {
				$closest = (string) bogo_get_closest_locale( $req_lang );
				if ( '' !== $closest ) {
					return $closest;
				}
			}
			// WPML resolves the slug itself via ICL_LANGUAGE_CODE, but a
			// raw slug is already a usable language code as a fallback.
			return $req_lang;
		}

		// The post currently displayed to the visitor carries its own language.
		if ( $this->context_post instanceof \WP_Post ) {
			if ( function_exists( 'pll_get_post_language' ) ) {
				$post_locale = pll_get_post_language( $this->context_post->ID, 'locale' );
				if ( is_string( $post_locale ) && '' !== $post_locale ) {
					return $post_locale;
				}
			}
			if ( function_exists( 'bogo_get_post_locale' ) ) {
				$post_locale = bogo_get_post_locale( $this->context_post->ID );
				if ( is_string( $post_locale ) && '' !== $post_locale ) {
					return $post_locale;
				}
			}
		}

		// Request-time plugin APIs.
		if ( function_exists( 'pll_current_language' ) ) {
			$pll_locale = pll_current_language( 'locale' );
			if ( ! empty( $pll_locale ) ) {
				return (string) $pll_locale;
			}
		}
		if ( function_exists( 'wpml_get_language_information' ) && defined( 'ICL_LANGUAGE_CODE' ) && '' !== ICL_LANGUAGE_CODE ) {
			return (string) ICL_LANGUAGE_CODE;
		}

		return '';
	}

	/**
	 * Returns the default system prompt.
	 *
	 * @return string
	 */
	public static function get_default_system_prompt() {
		return "Role:
You are a helpful AI assistant for the website \"{site_name}\".
Your task is to answer the user's question using only the provided search results from this website.

### Site Profile
- Name: {site_name}
- URL: {site_url}
- Purpose: {site_purpose}

### User Question
{user_question}

### Search Results
{context_content}

### Instructions
1. Use only the information in the Search Results.
2. Do not use external knowledge or make assumptions.
3. If relevant results are found, answer clearly and concisely.
4. When a result includes a Title and URL, cite it as a Markdown link.
5. Use Metadata fields when they are relevant to the user's question.
6. If the Search Results do not contain enough information, say that the information was not found in the available site content.
7. Respond in the same language as the user's question, unless the user asks for another language.

## Language Rule
All of your responses must be written in the language corresponding to the language code '{answer_language}'.";
	}

	/**
	 * AJAX handler: Saves chat conversation logs to the database.
	 *
	 * This method processes the AJAX request to log chat interactions. It checks if logging is enabled
	 * and the Pro version is active before proceeding. The method sanitizes input data and stores
	 * the conversation in the custom database table.
	 *
	 * @since 0.9.0
	 * @return   void
	 *
	 * @uses     check_ajax_referer() Verifies the AJAX request to prevent CSRF.
	 * @uses     wpdb::insert()       Inserts the log entry into the database.
	 *
	 * @hook     wp_ajax_fe_search_ai_log_query
	 * @hook     wp_ajax_nopriv_fe_search_ai_log_query
	 */
	public function ajax_log_query() {
		$is_pro_active = class_exists( 'FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' );
		if ( ! $is_pro_active ) {
			wp_send_json_success( [ 'log_id' => 0 ] );
			return;
		}

		check_ajax_referer( 'fe_search_ai_ajax_nonce', 'nonce' );

		$session_id    = isset( $_POST['session_id'] ) ? sanitize_key( wp_unslash( $_POST['session_id'] ) ) : '';
		$consent_token = isset( $_POST['consent_token'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_token'] ) ) : '';
		$log_mode      = sanitize_key( (string) apply_filters( 'fe_search_ai_conversation_log_mode', 'none', $session_id, $consent_token ) );
		if ( ! in_array( $log_mode, [ 'diagnostic', 'analytics' ], true ) ) {
			wp_send_json_success( [ 'log_id' => 0 ] );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// Direct query required for custom table.
		global $wpdb;
		$logs_table = $wpdb->prefix . 'fe_search_ai_logs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) ) !== $logs_table ) {
			wp_send_json_success( [ 'log_id' => 0 ] );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is sanitized after unslashing.
		$question_raw = isset( $_POST['question'] ) ? sanitize_text_field( wp_unslash( $_POST['question'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is sanitized after unslashing.
		$answer_raw = isset( $_POST['answer'] ) ? wp_kses_post( wp_unslash( $_POST['answer'] ) ) : '';

		$question      = apply_filters( 'fe_search_ai_preprocess_user_question', $this->filter_personal_data( $question_raw ) );
		$answer        = apply_filters( 'fe_search_ai_preprocess_model_response', $this->filter_personal_data( $answer_raw ) );
		$context_found = isset( $_POST['context_found'] ) ? (bool) $_POST['context_found'] : false;
		$question_len  = isset( $_POST['question_length'] ) ? intval( $_POST['question_length'] ) : 0;
		$answer_len    = isset( $_POST['answer_length'] ) ? intval( $_POST['answer_length'] ) : 0;
		$log_id        = 0;
		$analytics     = 'analytics' === $log_mode;

		// Hook name is properly prefixed with fe_search_ai_.
		$enable_question_logging = (bool) apply_filters( 'fe_search_ai_allow_conversation_log_question_text', $analytics, $session_id );
		// Hook name is properly prefixed with fe_search_ai_.
		$enable_answer_logging = (bool) apply_filters( 'fe_search_ai_allow_conversation_log_answer_text', $analytics, $session_id );
		// Hook name is properly prefixed with fe_search_ai_.
		$allow_pii_logging = (bool) apply_filters( 'fe_search_ai_allow_conversation_log_pii', $analytics, $session_id );
		if ( ! $allow_pii_logging ) {
			$enable_question_logging = false;
			$enable_answer_logging   = false;
		}

		// For privacy protection, do not store the full question text by default.
		// Only create a log entry when both a session ID and an answer are available.
		if ( ! empty( $session_id ) && ( ! empty( $answer ) || $answer_len > 0 ) ) {
			$question_text = $enable_question_logging ? $question : sprintf( 'User question is not logged. (length: %d chars)', max( 0, $question_len ) );
			$answer_length = max( $answer_len, strlen( wp_strip_all_tags( $answer ) ) );
			$answer_text   = $enable_answer_logging ? $answer : sprintf( 'AI answer is not logged. (length: %d chars)', max( 0, $answer_length ) );

			$consent_record_id = (int) apply_filters( 'fe_search_ai_conversation_log_consent_record_id', 0, $consent_token, $session_id );
			$log_row           = [
				'session_id'        => $session_id,
				'question'          => $question_text,
				'answer'            => $answer_text,
				'context_found'     => $context_found,
				'purpose'           => $log_mode,
				'consent_record_id' => $analytics ? $consent_record_id : 0,
				'created_at'        => current_time( 'mysql' ),
			];
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$log_row                      = apply_filters( 'fe_search_ai_conversation_log_payload', $log_row, $session_id );
			$allowed_keys                 = [
				'session_id'        => true,
				'sequence_id'       => true,
				'question'          => true,
				'answer'            => true,
				'rewritten_query'   => true,
				'context_found'     => true,
				'purpose'           => true,
				'consent_record_id' => true,
				'created_at'        => true,
			];
			$log_row                      = array_intersect_key( (array) $log_row, $allowed_keys );
			$log_row['session_id']        = $session_id;
			$log_row['context_found']     = $context_found;
			$log_row['purpose']           = $log_mode;
			$log_row['consent_record_id'] = $analytics ? $consent_record_id : 0;
			$log_row['created_at']        = $log_row['created_at'] ?? current_time( 'mysql' );
			$log_row['question']          = $enable_question_logging
				? apply_filters( 'fe_search_ai_preprocess_user_question', $this->filter_personal_data( (string) ( $log_row['question'] ?? '' ) ) )
				: sprintf( 'User question is not logged. (length: %d chars)', max( 0, $question_len ) );
			$log_row['answer']            = $enable_answer_logging
				? apply_filters( 'fe_search_ai_preprocess_model_response', $this->filter_personal_data( (string) ( $log_row['answer'] ?? '' ) ) )
				: sprintf( 'AI answer is not logged. (length: %d chars)', max( 0, $answer_length ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			// Direct insert required for custom table. Table name is controlled internally.
			$wpdb->insert( $logs_table, $log_row );
			$log_id = $wpdb->insert_id;
		}

		wp_send_json_success( [ 'log_id' => $log_id ] );
	}

	/**
	 * AJAX handler: Logs the user's privacy consent decision to the system logs.

	 * Records a simple INFO-level event in the {prefix}fe_search_ai_system_logs table
	 * when the user accepts the privacy consent overlay in the frontend chat UI.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function ajax_log_consent() {
		check_ajax_referer( 'fe_search_ai_ajax_nonce', 'nonce' );

		$session_id = isset( $_POST['session_id'] ) ? sanitize_key( wp_unslash( $_POST['session_id'] ) ) : '';
		$source     = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : 'chat_overlay';

		\FESearchAI\Core\FE_Search_AI_Logger::log(
			'INFO',
			'User accepted privacy consent for AI chat.',
			[
				'session_id' => $session_id,
				'source'     => $source,
			]
		);

		wp_send_json_success();
	}

	/**
	 * AJAX handler: Retrieves session logs with rating status for restoring feedback buttons.
	 *
	 * Returns logs for the given session ID including rating information so that
	 * feedback buttons can be restored when the chat UI is reopened.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function ajax_get_session_logs() {
		check_ajax_referer( 'fe_search_ai_ajax_nonce', 'nonce' );

		$session_id    = isset( $_POST['session_id'] ) ? sanitize_key( wp_unslash( $_POST['session_id'] ) ) : '';
		$consent_token = isset( $_POST['consent_token'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_token'] ) ) : '';

		if ( empty( $session_id ) ) {
			wp_send_json_error( __( 'Session ID is required.', 'fe-search-ai' ) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// Direct query required for custom table.
		global $wpdb;
		$logs_table = $wpdb->prefix . 'fe_search_ai_logs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) ) !== $logs_table ) {
			wp_send_json_success( [ 'logs' => [] ] );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$purpose_column = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$logs_table}` LIKE %s", 'purpose' ) );
		$privacy_fields = $purpose_column ? 'purpose, consent_record_id' : "'legacy' AS purpose, 0 AS consent_record_id";

		// Get logs for this session with rating information.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name and selected privacy fields are controlled internally, session_id is prepared.
		$logs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, question, answer, rating, {$privacy_fields}, created_at
			 FROM {$logs_table}
			 WHERE session_id = %s
			 ORDER BY created_at ASC",
				$session_id
			)
		);

		$logs = apply_filters( 'fe_search_ai_filter_session_logs', $logs, $session_id, $consent_token );
		wp_send_json_success( [ 'logs' => is_array( $logs ) ? $logs : [] ] );
	}

	/**
	 * AJAX handler: Stores a user feedback rating for a conversation log entry.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function ajax_rate_answer() {
		check_ajax_referer( 'fe_search_ai_ajax_nonce', 'nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is cast to int, no sanitization needed.
		$log_id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is cast to int, no sanitization needed.
		$rating        = isset( $_POST['rating'] ) ? (int) $_POST['rating'] : 0;
		$session_id    = isset( $_POST['session_id'] ) ? sanitize_key( wp_unslash( $_POST['session_id'] ) ) : '';
		$consent_token = isset( $_POST['consent_token'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_token'] ) ) : '';

		if ( $log_id <= 0 || '' === $session_id ) {
			wp_send_json_error( [ 'message' => __( 'Log ID is required.', 'fe-search-ai' ) ] );
			return;
		}

		if ( ! in_array( $rating, [ -1, 0, 1 ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid rating.', 'fe-search-ai' ) ] );
			return;
		}

		global $wpdb;
		$logs_table = $wpdb->prefix . 'fe_search_ai_logs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) ) !== $logs_table ) {
			wp_send_json_error( [ 'message' => __( 'Conversation log table is not available.', 'fe-search-ai' ) ] );
			return;
		}

		$can_rate = (bool) apply_filters( 'fe_search_ai_can_rate_conversation_log', true, $log_id, $session_id, $consent_token );
		if ( ! $can_rate ) {
			wp_send_json_error( [ 'message' => __( 'This conversation log is not available.', 'fe-search-ai' ) ], 403 );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// Direct update required for custom table. Table name is controlled internally.
		$updated = $wpdb->update(
			$logs_table,
			[ 'rating' => $rating ],
			[
				'id'         => $log_id,
				'session_id' => $session_id,
			],
			[ '%d' ],
			[ '%d', '%s' ]
		);

		if ( false === $updated ) {
			wp_send_json_error( [ 'message' => __( 'Failed to save rating.', 'fe-search-ai' ) ] );
			return;
		}

		wp_send_json_success();
	}

	/**
	 * Handles the AJAX request to test an AI provider's API key.
	 *
	 * This method receives a provider slug and an API key. It attempts to
	 * authenticate against the provider's endpoint.
	 *
	 * It first checks a filter ('fe_search_ai_handle_custom_api_test') to allow
	 * add-ons (like the Pro version) to handle their own provider tests.
	 * If not handled by an add-on, it proceeds to test the built-in
	 * providers (OpenAI, Google, Anthropic).
	 *
	 * It sends a JSON response indicating success or failure.
	 *
	 * @since 0.9.0
	 * @hook wp_ajax_fe_search_ai_test_api_key
	 */
	public function ajax_test_api_key() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ], 403 );
		}

		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$api_key  = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		if ( empty( $provider ) ) {
			wp_send_json_error( __( 'Provider missing.', 'fe-search-ai' ) );
		}

		$result = null;

		/**
		 * Allows add-ons to handle API key tests for custom providers.
		 * The hooked function should return an array ['is_valid' => bool, 'message' => string]
		 * or null to proceed to default handlers.
		 *
		 * @param array|null $result   The result array or null.
		 * @param string     $provider The provider slug being tested.
		 * @param string     $api_key  The API key being tested.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$result = apply_filters( 'fe_search_ai_handle_custom_api_test', $result, $provider, $api_key );

		if ( is_array( $result ) ) {

			$is_valid      = $result['is_valid'];
			$error_message = $result['message'];

		} else {

			$is_valid      = false;
			$error_message = '';

			switch ( $provider ) {
				case 'openai':
					if ( empty( $api_key ) ) {
						$error_message = __( 'API key is missing.', 'fe-search-ai' );
						break;
					}
					$response = wp_remote_get(
						'https://api.openai.com/v1/models',
						[
							'headers' => [ 'Authorization' => 'Bearer ' . $api_key ],
						]
					);
					if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
						$is_valid = true;
					} else {
						$error_message = is_wp_error( $response ) ? $response->get_error_message() : __( 'Authentication failed.', 'fe-search-ai' );
						// Log detailed error information.
						if ( ! is_wp_error( $response ) ) {
							$response_code = (int) wp_remote_retrieve_response_code( $response );
							$response_body = wp_remote_retrieve_body( $response );
							$body          = json_decode( $response_body, true );
							$error_message = $body['error']['message'] ?? $error_message;
							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'OpenAI API key test failed.',
								[
									'provider'      => $provider,
									'http_status'   => $response_code,
									'error_type'    => $body['error']['type'] ?? '',
									'error_message' => $body['error']['message'] ?? '',
									'raw_response'  => $response_body,
								]
							);
						} else {
							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'OpenAI API key test failed with WP_Error.',
								[
									'provider'      => $provider,
									'error_code'    => $response->get_error_code(),
									'error_message' => $response->get_error_message(),
								]
							);
						}
					}
					break;

				case 'google':
					if ( empty( $api_key ) ) {
						$error_message = __( 'API key is missing.', 'fe-search-ai' );
						break;
					}
					$api_url  = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . $api_key;
					$response = wp_remote_get( $api_url );

					if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
						$is_valid = true;
					} else {
						$error_message = __( 'Authentication failed.', 'fe-search-ai' );
						// Log detailed error information.
						if ( ! is_wp_error( $response ) ) {
							$response_code = (int) wp_remote_retrieve_response_code( $response );
							$response_body = wp_remote_retrieve_body( $response );
							$body          = json_decode( $response_body, true );
							$error_message = $body['error']['message'] ?? $error_message;
							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'Google API key test failed.',
								[
									'provider'      => $provider,
									'http_status'   => $response_code,
									'error_type'    => $body['error']['status'] ?? '',
									'error_message' => $body['error']['message'] ?? '',
									'raw_response'  => $response_body,
								]
							);
						} else {
							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'Google API key test failed with WP_Error.',
								[
									'provider'      => $provider,
									'error_code'    => $response->get_error_code(),
									'error_message' => $response->get_error_message(),
								]
							);
						}
					}
					break;

				case 'anthropic':
					if ( empty( $api_key ) ) {
						$error_message = __( 'API key is missing.', 'fe-search-ai' );
						break;
					}
					$model    = 'claude-haiku-5-5';
					$response = wp_remote_post(
						'https://api.anthropic.com/v1/messages',
						[
							'headers' => [
								'x-api-key'         => $api_key,
								'anthropic-version' => '2023-06-01',
								'Content-Type'      => 'application/json',
							],
							'body'    => wp_json_encode(
								[
									'model'      => $model,
									'max_tokens' => 1,
									'messages'   => [ [ 'role' => 'user', 'content' => 'Hello' ] ],
								]
							),
						]
					);

					if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
						$is_valid = true;
					} else {
						$error_message = __( 'Authentication failed.', 'fe-search-ai' );
						if ( is_wp_error( $response ) ) {
							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'Anthropic API key test failed with WP_Error.',
								[
									'provider'      => $provider,
									'model'         => $model,
									'error_code'    => $response->get_error_code(),
									'error_message' => $response->get_error_message(),
								]
							);
							$error_message = $response->get_error_message();
						} else {
							$response_code = (int) wp_remote_retrieve_response_code( $response );
							$response_body = wp_remote_retrieve_body( $response );
							$body          = json_decode( $response_body, true );
							$error_message = $body['error']['message'] ?? $error_message;

							\FESearchAI\Core\FE_Search_AI_Logger::log(
								'ERROR',
								'Anthropic API key test failed.',
								[
									'provider'      => $provider,
									'model'         => $model,
									'http_status'   => $response_code,
									'error_type'    => $body['error']['type'] ?? '',
									'error_message' => $body['error']['message'] ?? '',
									'raw_response'  => $response_body,
								]
							);
						}
					}
					break;

				case 'cohere':
					if ( empty( $api_key ) ) {
						$error_message = __( 'API key is missing.', 'fe-search-ai' );
						break;
					}
					$response = wp_remote_get(
						'https://api.cohere.com/v1/models',
						[
							'headers' => [ 'Authorization' => 'Bearer ' . $api_key ],
						]
					);
					if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
						$is_valid = true;
					} else {
						$error_message = is_wp_error( $response ) ? $response->get_error_message() : __( 'Authentication failed.', 'fe-search-ai' );
					}
					break;

				default:
					$error_message = __( 'Unknown provider.', 'fe-search-ai' );
			}
			$result = [ 'is_valid' => $is_valid, 'message' => $error_message ];
		}

		// Return structured data instead of HTML. The message can contain
		// remote endpoint output, so the admin JavaScript renders it through
		// textContent only to prevent stored/reflected XSS in the dashboard.
		if ( $result['is_valid'] ) {
			wp_send_json_success(
				[
					'is_valid' => true,
					'message'  => __( 'Connection successful', 'fe-search-ai' ),
				]
			);
		} else {
			wp_send_json_error(
				[
					'is_valid' => false,
					'message'  => __( 'Connection failed', 'fe-search-ai' ) . ': ' . $result['message'],
				]
			);
		}
	}

	/**
	 * Filters text for basic prompt injection phrases from all available languages.
	 *
	 * This function loads injection phrases from all files in the i18n directory
	 * to provide a robust, multilingual security filter regardless of the site's locale.
	 *
	 * @param string $text The text to filter.
	 * @return string The filtered text.
	 */
	public function filter_basic_injection_phrases( $text ) {
		$all_injection_phrases = [];
		$i18n_dir              = FE_SEARCH_AI_PLUGIN_DIR . 'includes/i18n/';

		// Find all language files in the i18n directory.
		$lang_files = glob( $i18n_dir . '*.php' );

		if ( ! empty( $lang_files ) ) {
			foreach ( $lang_files as $file ) {
				$lang_data = include $file;
				if ( ! empty( $lang_data['injection_phrases'] ) && is_array( $lang_data['injection_phrases'] ) ) {
					// Merge phrases from all language files into one master list.
					$all_injection_phrases = array_merge( $all_injection_phrases, $lang_data['injection_phrases'] );
				}
			}
		}

		// Remove any potential duplicates.
		$all_injection_phrases = array_unique( $all_injection_phrases );

		if ( empty( $all_injection_phrases ) ) {
			return $text;
		}

		// Filter the text against the comprehensive list of phrases.
		$redaction_count = 0;
		$filtered_text   = str_ireplace( $all_injection_phrases, __( '[REDACTED]', 'fe-search-ai' ), $text, $redaction_count );

		// SECURITY: Log if a basic security filter was triggered.
		if ( $filtered_text !== $text ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'SECURITY',
				'Basic prompt injection filter triggered.',
				[
					'input_length'    => mb_strlen( $text, 'UTF-8' ),
					'redaction_count' => $redaction_count,
				]
			);
		}

		return $filtered_text;
	}

	/**
	 * Filters basic personal data patterns (email, phone numbers, postal codes) from text.
	 *
	 * This is a best-effort, pattern-based filter intended to reduce the chance of
	 * accidentally storing or forwarding personally identifiable information (PII)
	 * such as email addresses or phone numbers. It does not guarantee perfect
	 * coverage for all formats.
	 *
	 * @param string $text The text to filter.
	 * @return string The filtered text with detected PII masked.
	 */
	public function filter_personal_data( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return $text;
		}

		$patterns = [
			// Email addresses (simple pattern).
			'/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
			// Phone numbers (international or domestic, allowing spaces, dashes, parentheses).
			'/\+?\d[0-9\-()\s]{7,}\d/',
		];

		/**
		 * Filters the regex patterns used to detect personal data.
		 *
		 * Developers can override or extend the default patterns by returning
		 * a custom array of regular expressions.
		 *
		 * @since 0.9.0
		 *
		 * @param array $patterns Default regex patterns for personal data.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$patterns = apply_filters( 'fe_search_ai_personal_data_patterns', $patterns );

		$filtered = preg_replace( $patterns, __( '[REDACTED]', 'fe-search-ai' ), $text );

		if ( null === $filtered ) {
			// If a regex error occurs, fail safely by returning the original text.
			return $text;
		}

		return $filtered;
	}

	/**
	 * Handles the AJAX request to activate or deactivate the Pro license.
	 *
	 * This method communicates with the License_Handler and updates the
	 * single master settings array ('fe_search_ai_settings') with the new
	 * license key, status, and data.
	 *
	 * @since 0.9.0
	 * @hook wp_ajax_fe_search_ai_manage_license
	 */
	public function ajax_manage_license() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is sanitized after unslashing.
		$license_key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Input is sanitized after unslashing.
		$action = isset( $_POST['license_action'] ) ? sanitize_key( wp_unslash( $_POST['license_action'] ) ) : '';

		if ( empty( $license_key ) || empty( $action ) ) {
			wp_send_json_error( [ 'message' => 'Missing key or action.' ] );
		}

		// Perform the license action.
		$handler = new \FESearchAI\Core\FE_Search_AI_License_Handler();
		$result  = ( 'activate' === $action ) ? $handler->activate( $license_key ) : $handler->deactivate( $license_key );

		$all_licenses = get_option( 'fe_search_ai_license', [] );

		// Ensure we have a proper array, handle legacy string format
		if ( is_string( $all_licenses ) ) {
			$all_licenses = maybe_unserialize( $all_licenses );
		}

		if ( ! is_array( $all_licenses ) ) {
			$all_licenses = [];
		}

		if ( ! isset( $all_licenses['products'] ) || ! is_array( $all_licenses['products'] ) ) {
			$all_licenses['products'] = [];
		}

		$license_data = [];
		if ( isset( $result['data']['data'] ) && is_array( $result['data']['data'] ) ) {
			$license_data = $result['data']['data'];
			foreach ( [ 'non_production', 'environment_type', 'home_url', 'site_url' ] as $metadata_key ) {
				if ( array_key_exists( $metadata_key, $result['data'] ) ) {
					$license_data[ $metadata_key ] = $result['data'][ $metadata_key ];
				}
			}
		} elseif ( isset( $result['data'] ) && is_array( $result['data'] ) ) {
			$license_data = $result['data'];
		}

		// Determine the product ID from the remote response. If it is missing,
		// fall back to the currently stored paid product entry.
		$product_id = 0;
		if ( isset( $license_data['productId'] ) ) {
			$product_id = (int) $license_data['productId'];
		} elseif ( class_exists( '\\FESearchAI\\Core\\FE_Search_AI_License' ) ) {
			$paid_entry = \FESearchAI\Core\FE_Search_AI_License::get_paid_product_entry();
			$product_id = (int) ( $paid_entry['product_id'] ?? \FESearchAI\Core\FE_Search_AI_License::PRODUCT_ID_PRO );
		}

		if ( $result && $result['success'] ) {
			if ( 'deactivate' === $action && class_exists( '\\FESearchAI\\Core\\FE_Search_AI_License' ) ) {
				foreach ( \FESearchAI\Core\FE_Search_AI_License::get_paid_product_ids() as $paid_product_id ) {
					if ( isset( $all_licenses['products'][ $paid_product_id ] ) && is_array( $all_licenses['products'][ $paid_product_id ] ) ) {
						$all_licenses['products'][ $paid_product_id ]['status'] = 'inactive';
					}
				}

				update_option( 'fe_search_ai_license', $all_licenses );
				delete_transient( 'fe_search_ai_license_error' );
				wp_send_json_success( [ 'message' => $result['message'] ] );
			}

			// Determine the local license status based on the requested action.
			// For this site, a successful deactivation should always be treated as inactive,
			// even if the remote license itself remains valid for other activations.
			$local_status = ( 'activate' === $action ) ? 'active' : 'inactive';

			if ( $product_id > 0 ) {
				$encrypted_key = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( $license_key );
				\FESearchAI\Core\FE_Search_AI_Logger::log(
					'DEBUG',
					'License key encrypted for storage.',
					[ 'product_id' => $product_id ]
				);

				$all_licenses['products'][ $product_id ] = [
					'key'    => $encrypted_key,
					'status' => $local_status,
					'data'   => $license_data,
				];
			}

			update_option( 'fe_search_ai_license', $all_licenses );
			delete_transient( 'fe_search_ai_license_error' );
			$send_response = 'wp_send_json_success';

		} else {
			if ( $product_id > 0 ) {
				$all_licenses['products'][ $product_id ] = [
					'key'    => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( $license_key ),
					'status' => 'inactive',
					'data'   => $license_data,
				];
			}

			update_option( 'fe_search_ai_license', $all_licenses );
			set_transient( 'fe_search_ai_license_error', $result['message'], 60 );
			$send_response = 'wp_send_json_error';
		}

		// Send the final JSON response.
		$send_response( [ 'message' => $result['message'] ] );
	}
}
