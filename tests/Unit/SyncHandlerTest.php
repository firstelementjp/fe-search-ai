<?php
/**
 * Unit tests for FE Search AI Sync Handler
 *
 * @package FE_Search_AI\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

/**
 * Sync Handler functionality tests
 *
 * @since 1.0.0
 */
class SyncHandlerTest extends TestCase {

	/**
	 * Test that sync handler class exists
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sync_handler_class_exists() {
		$this->assertTrue( class_exists( 'FESearchAI\Ajax\FE_Search_AI_Sync_Handler' ), 'Sync Handler class should exist' );
	}

	/**
	 * Test that key methods exist
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_key_methods_exist() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();

		$this->assertTrue( method_exists( $handler, 'ajax_start_sync' ), 'ajax_start_sync method should exist' );
		$this->assertTrue( method_exists( $handler, 'ajax_process_batch' ), 'ajax_process_batch method should exist' );
		$this->assertTrue( method_exists( $handler, 'find_similar_chunks' ), 'find_similar_chunks method should exist' );
		$this->assertTrue( method_exists( $handler, 'create_chunks_from_post' ), 'create_chunks_from_post method should exist' );
		$this->assertTrue( method_exists( $handler, 'tokenize_text' ), 'tokenize_text method should exist' );
		$this->assertTrue( method_exists( $handler, 'build_keyword_index_data' ), 'build_keyword_index_data method should exist' );
		$this->assertTrue( method_exists( $handler, 'insert_keyword_index_terms' ), 'insert_keyword_index_terms method should exist' );
	}

	/**
	 * Test tokenize_text with empty string
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_tokenize_text_empty_string() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$result  = $handler->tokenize_text( '' );

		$this->assertIsArray( $result, 'Tokenize should return array' );
		$this->assertEmpty( $result, 'Empty string should produce empty array' );
	}

	/**
	 * Test tokenize_text with simple English text
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_tokenize_text_english() {
		// Set locale to English for this test
		add_filter( 'locale', function() {
			return 'en_US';
		} );

		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$result  = $handler->tokenize_text( 'Hello world test' );

		$this->assertIsArray( $result, 'Tokenize should return array' );
		$this->assertNotEmpty( $result, 'Text should produce tokens' );

		remove_all_filters( 'locale' );
	}

	/**
	 * Test tokenize_text removes symbols
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_tokenize_text_removes_symbols() {
		add_filter( 'locale', function() {
			return 'en_US';
		} );

		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$result  = $handler->tokenize_text( 'Hello, world! Test @#$%' );

		$this->assertIsArray( $result, 'Tokenize should return array' );
		// Symbols should be removed
		foreach ( $result as $token ) {
			$this->assertDoesNotMatchRegularExpression( '/[^\p{L}\p{N}]/u', $token, 'Token should not contain symbols' );
		}

		remove_all_filters( 'locale' );
	}

	/**
	 * Test tokenize_text normalizes text
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_tokenize_text_normalizes_case() {
		add_filter( 'locale', function() {
			return 'en_US';
		} );

		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$result  = $handler->tokenize_text( 'HELLO WORLD' );

		$this->assertIsArray( $result, 'Tokenize should return array' );
		// All tokens should be lowercase
		foreach ( $result as $token ) {
			$this->assertEquals( mb_strtolower( $token ), $token, 'Token should be lowercase' );
		}

		remove_all_filters( 'locale' );
	}

	/**
	 * Test Yahoo tokenization logs contain metadata only.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_yahoo_tokenization_does_not_log_token_text() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		$locale_filter    = function() {
			return 'ja_JP';
		};
		$http_filter      = function ( $preempt, $args, $url ) {
			if ( 'https://jlp.yahooapis.jp/MAService/V2/parse' !== $url ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'result' => [
							'tokens' => [
								[ '秘密', 'ヒミツ', '秘密' ],
								[ '相談', 'ソウダン', '相談' ],
							],
						],
					]
				),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		update_option(
			'fe_search_ai_settings',
			[
				'advanced' => [ 'debug_mode' => true ],
				'tokenizer' => [
					'ja' => [
						'engine'   => 'yahoo_ma',
						'yahoo_id' => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'test-yahoo-id' ),
					],
				],
			]
		);
		add_filter( 'locale', $locale_filter );
		add_filter( 'pre_http_request', $http_filter, 10, 3 );
		\FESearchAI\Core\FE_Search_AI_Logger::clear_logs();

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$result  = $handler->tokenize_text( '秘密の相談' );

			$this->assertContains( '秘密', $result, 'Yahoo tokenization result should remain available' );
			$this->assertContains( '相談', $result, 'Yahoo tokenization result should remain available' );

			global $wpdb;
			$table_name = $wpdb->prefix . 'fe_search_ai_system_logs';
			$logs       = $wpdb->get_results( "SELECT message, extra_data FROM {$table_name} ORDER BY id ASC" );
			$serialized = wp_json_encode( $logs, JSON_UNESCAPED_UNICODE );

			$this->assertStringNotContainsString( 'Yahoo MA API tokens sample.', $serialized, 'Token sample event should not be logged' );
			$this->assertStringNotContainsString( '秘密', $serialized, 'Token surface text should not be logged' );
			$this->assertStringNotContainsString( '相談', $serialized, 'Token baseform text should not be logged' );
			$this->assertStringNotContainsString( 'words_sample', $serialized, 'Word samples should not be logged' );
			$this->assertStringContainsString( 'token_count', $serialized, 'Token count metadata should be logged' );
		} finally {
			remove_filter( 'locale', $locale_filter );
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
			\FESearchAI\Core\FE_Search_AI_Logger::clear_logs();
		}
	}

	/**
	 * Test BM25 keyword index data keeps duplicate token frequencies.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_build_keyword_index_data_counts_term_frequencies() {
		add_filter(
			'locale',
			function() {
				return 'en_US';
			}
		);

		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$result  = $handler->build_keyword_index_data( 'Apple apple banana the' );

		$this->assertIsArray( $result, 'Keyword index data should be an array' );
		$this->assertArrayHasKey( 'token_count', $result, 'Keyword index data should include token_count' );
		$this->assertArrayHasKey( 'term_frequencies', $result, 'Keyword index data should include term_frequencies' );
		$this->assertEquals( 3, $result['token_count'], 'Stop words should be removed before counting tokens' );
		$this->assertEquals( 2, $result['term_frequencies']['apple'], 'Duplicate terms should be counted' );
		$this->assertEquals( 1, $result['term_frequencies']['banana'], 'Single terms should be counted' );
		$this->assertArrayNotHasKey( 'the', $result['term_frequencies'], 'Stop words should not be indexed' );

		remove_all_filters( 'locale' );
	}

	/**
	 * Test hybrid candidate limit setting is resolved.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_get_hybrid_candidate_limit_uses_setting() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$method  = new ReflectionMethod( $handler, 'get_hybrid_candidate_limit' );
		$method->setAccessible( true );

		$result = $method->invoke(
			$handler,
			[
				'rerank' => [
					'hybrid_candidate_limit' => 75,
				],
			],
			'test question'
		);

		$this->assertSame( 75, $result, 'Hybrid candidate limit should come from settings' );
	}

	/**
	 * Test hybrid candidate limit falls back to default.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_get_hybrid_candidate_limit_defaults_to_50() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$method  = new ReflectionMethod( $handler, 'get_hybrid_candidate_limit' );
		$method->setAccessible( true );

		$result = $method->invoke( $handler, [ 'rerank' => [] ], 'test question' );

		$this->assertSame( 50, $result, 'Hybrid candidate limit should default to 50' );
	}

	/**
	 * Test prepare_embedding_texts_from_chunks method exists
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_prepare_embedding_texts_method_exists() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$this->assertTrue( method_exists( $handler, 'prepare_embedding_texts_from_chunks' ), 'prepare_embedding_texts_from_chunks method should exist' );
	}

	/**
	 * Test get_embeddings_via_selected_provider method exists
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_get_embeddings_method_exists() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
		$this->assertTrue( method_exists( $handler, 'get_embeddings_via_selected_provider' ), 'get_embeddings_via_selected_provider method should exist' );
	}

	/**
	 * Test filter_chunks_by_post_visibility drops non-public posts.
	 *
	 * Chunks referencing password-protected, unpublished, or deleted posts
	 * must be removed before they reach the LLM prompt.
	 *
	 * @since 1.4.1
	 * @return void
	 */
	public function test_filter_chunks_by_post_visibility_drops_non_public_posts() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();

		$public_id    = wp_insert_post(
			[
				'post_title'   => 'test_visibility_public',
				'post_content' => 'Public content',
				'post_status'  => 'publish',
			]
		);
		$protected_id = wp_insert_post(
			[
				'post_title'    => 'test_visibility_protected',
				'post_content'  => 'Secret content',
				'post_status'   => 'publish',
				'post_password' => 'secret-pass',
			]
		);
		$draft_id     = wp_insert_post(
			[
				'post_title'   => 'test_visibility_draft',
				'post_content' => 'Draft content',
				'post_status'  => 'draft',
			]
		);

		$chunks = [
			[ 'post_id' => $public_id, 'content_chunk' => 'public chunk' ],
			[ 'post_id' => $protected_id, 'content_chunk' => 'protected chunk' ],
			[ 'post_id' => $draft_id, 'content_chunk' => 'draft chunk' ],
			[ 'post_id' => 999999999, 'content_chunk' => 'missing post chunk' ],
			[ 'post_id' => 0, 'content_chunk' => 'unresolvable chunk' ],
		];

		$filtered = $handler->filter_chunks_by_post_visibility( $chunks );
		$ids      = array_map(
			function ( $chunk ) {
				return (int) $chunk['post_id'];
			},
			$filtered
		);

		$this->assertSame( [ $public_id ], array_values( $ids ), 'Only publicly viewable post chunks should remain' );

		wp_delete_post( $public_id, true );
		wp_delete_post( $protected_id, true );
		wp_delete_post( $draft_id, true );
	}

	/**
	 * Test filter_chunks_by_post_visibility handles empty input.
	 *
	 * @since 1.4.1
	 * @return void
	 */
	public function test_filter_chunks_by_post_visibility_empty_input() {
		$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();

		$this->assertSame( [], $handler->filter_chunks_by_post_visibility( [] ), 'Empty array should return empty array' );
		$this->assertSame( [], $handler->filter_chunks_by_post_visibility( null ), 'Non-array input should return empty array' );
	}

	/**
	 * Test delete_vectors_from_qdrant sends a filtered points/delete request.
	 *
	 * @since 1.4.1
	 * @return void
	 */
	public function test_delete_vectors_from_qdrant_sends_delete_request() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'vector' => [
					'store'  => 'qdrant',
					'qdrant' => [
						'endpoint'   => 'https://qdrant.example.test',
						'collection' => 'feai_test',
						'api_key'    => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'test-qdrant-key' ),
					],
				],
			]
		);

		$captured    = null;
		$http_filter = function ( $preempt, $args, $url ) use ( &$captured ) {
			$captured = [
				'args' => $args,
				'url'  => $url,
			];
			return [
				'headers'  => [],
				'body'     => '{"result":true}',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$handler->delete_vectors_from_qdrant( 42 );

			$this->assertNotNull( $captured, 'A delete request should be sent to Qdrant' );
			$this->assertSame(
				'https://qdrant.example.test/collections/feai_test/points/delete',
				$captured['url'],
				'Request should target the points/delete endpoint'
			);

			$body = json_decode( $captured['args']['body'], true );
			$must = $body['filter']['must'] ?? [];
			$this->assertContains(
				[ 'key' => 'post_id', 'match' => [ 'value' => 42 ] ],
				$must,
				'Filter should match the post_id payload field'
			);
			$this->assertContains(
				[ 'key' => 'site_id', 'match' => [ 'value' => get_current_blog_id() ] ],
				$must,
				'Filter should be scoped to the current site'
			);
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
		}
	}

	/**
	 * Test delete_vectors_from_qdrant creates missing payload indexes and retries.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_delete_vectors_from_qdrant_creates_index_and_retries() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'vector' => [
					'store'  => 'qdrant',
					'qdrant' => [
						'endpoint'   => 'https://qdrant.example.test',
						'collection' => 'feai_test',
						'api_key'    => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'test-qdrant-key' ),
					],
				],
			]
		);

		$requests     = [];
		$delete_calls = 0;
		$http_filter  = function ( $preempt, $args, $url ) use ( &$requests, &$delete_calls ) {
			$requests[] = [
				'args' => $args,
				'url'  => $url,
			];

			if ( false !== strpos( $url, '/points/delete' ) ) {
				++$delete_calls;
				if ( 1 === $delete_calls ) {
					return [
						'headers'  => [],
						'body'     => '{"status":{"error":"Bad request: Index required but not found for \\"post_id\\" of one of the following types: [integer]."}}',
						'response' => [
							'code'    => 400,
							'message' => 'Bad Request',
						],
						'cookies'  => [],
						'filename' => null,
					];
				}
			}

			return [
				'headers'  => [],
				'body'     => '{"result":true}',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$handler->delete_vectors_from_qdrant( 42 );

			$this->assertSame( 2, $delete_calls, 'Delete should be retried once after indexes are created' );

			$index_requests = array_values(
				array_filter(
					$requests,
					function ( $request ) {
						return false !== strpos( $request['url'], '/index' );
					}
				)
			);
			$this->assertCount( 2, $index_requests, 'An index request should be sent for each filter key' );
			$this->assertSame( 'PUT', $index_requests[0]['args']['method'] );

			$indexed_fields = array_map(
				function ( $request ) {
					$body = json_decode( $request['args']['body'], true );
					return $body['field_name'] ?? null;
				},
				$index_requests
			);
			sort( $indexed_fields );
			$this->assertSame( [ 'post_id', 'site_id' ], $indexed_fields, 'Indexes should cover the filter payload keys' );
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
		}
	}

	/**
	 * Test delete_vectors_from_qdrant is a no-op when Qdrant is disabled.
	 *
	 * @since 1.4.1
	 * @return void
	 */
	public function test_delete_vectors_from_qdrant_noop_when_disabled() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'vector' => [ 'store' => 'mariadb' ],
			]
		);

		$requested   = false;
		$http_filter = function ( $preempt ) use ( &$requested ) {
			$requested = true;
			return $preempt;
		};
		add_filter( 'pre_http_request', $http_filter, 10, 1 );

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$handler->delete_vectors_from_qdrant( 42 );

			$this->assertFalse( $requested, 'No HTTP request should be made when Qdrant is disabled' );
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
		}
	}
	/**
	 * Test that summary requests omit temperature for reasoning models.
	 *
	 * Reasoning models such as gpt-6-luna reject non-default temperature
	 * values with a 400 error, which previously caused every OpenAI summary
	 * generation to fail silently.
	 *
	 * @since 1.5.2
	 * @return void
	 */
	public function test_summary_request_omits_temperature_for_reasoning_model() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'provider' => [
					'chat'       => 'openai',
					'openai_key' => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'sk-test-key' ),
				],
			]
		);

		$captured_body = null;
		$http_filter   = function ( $preempt, $args, $url ) use ( &$captured_body ) {
			if ( false !== strpos( (string) $url, 'api.openai.com/v1/chat/completions' ) ) {
				$captured_body = json_decode( (string) $args['body'], true );
				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => 'Summary: test' ] ] ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$method  = new \ReflectionMethod( $handler, 'request_summary_via_openai' );
			$method->setAccessible( true );
			$result = $method->invoke( $handler, 'test prompt' );

			$this->assertSame( 'Summary: test', $result );
			$this->assertIsArray( $captured_body, 'The OpenAI request should have been captured' );
			$this->assertArrayNotHasKey( 'temperature', $captured_body, 'Reasoning models must not receive a temperature parameter' );
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
		}
	}

	/**
	 * Test that upstream API error details are attached to summary WP_Errors.
	 *
	 * @since 1.5.2
	 * @return void
	 */
	public function test_summary_request_surfaces_upstream_error_details() {
		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'provider' => [
					'chat'       => 'openai',
					'openai_key' => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'sk-test-key' ),
				],
			]
		);

		$http_filter = function ( $preempt, $args, $url ) {
			if ( false !== strpos( (string) $url, 'api.openai.com/v1/chat/completions' ) ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'error' => [ 'message' => 'Unsupported value: temperature', 'type' => 'invalid_request_error' ] ] ),
					'response' => [ 'code' => 400, 'message' => 'Bad Request' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$method  = new \ReflectionMethod( $handler, 'request_summary_via_openai' );
			$method->setAccessible( true );
			$result = $method->invoke( $handler, 'test prompt' );

			$this->assertInstanceOf( 'WP_Error', $result );
			$error_data = $result->get_error_data();
			$this->assertIsArray( $error_data );
			$this->assertSame( 400, $error_data['http_status'] );
			$this->assertStringContainsString( 'Unsupported value', (string) $error_data['upstream_message'] );
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
		}
	}

	/**
	 * Test that generated summaries are cached and reused across calls.
	 *
	 * Rebuilds truncate the vectors table, so summaries are cached in a
	 * dedicated table keyed by content hash; unchanged chunks must not
	 * trigger another summary API call on the next indexing run.
	 *
	 * @since 1.5.2
	 * @return void
	 */
	public function test_summary_cache_reuses_summaries_across_calls() {
		global $wpdb;
		\FESearchAI\Core\FE_Search_AI_Activator::create_tables();

		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'provider' => [
					'chat'       => 'openai',
					'openai_key' => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'sk-test-key' ),
				],
				'sync'     => [
					'use_summary_for_embedding' => true,
				],
			]
		);

		$api_calls   = 0;
		$http_filter = function ( $preempt, $args, $url ) use ( &$api_calls ) {
			if ( false !== strpos( (string) $url, 'api.openai.com/v1/chat/completions' ) ) {
				++$api_calls;
				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => 'Summary: cached' ] ] ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );

		$post_id = wp_insert_post(
			[
				'post_title'   => 'Cache test post',
				'post_content' => 'content',
				'post_status'  => 'publish',
			]
		);

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$post    = get_post( $post_id );
			$chunks  = [
				[
					'content_chunk' => 'Title: Cache test post\nContent:\nunique chunk text for cache test',
					'post_id'       => $post_id,
					'title'         => 'Cache test post',
				],
			];

			$first = $handler->prepare_embedding_texts_from_chunks( $post, 'en', $chunks );
			$this->assertSame( 1, $api_calls, 'First call should hit the summary API once' );
			$this->assertSame( 'Summary: cached', $first['summaries'][0] ?? '' );

			$second = $handler->prepare_embedding_texts_from_chunks( $post, 'en', $chunks );
			$this->assertSame( 1, $api_calls, 'Second call must reuse the cached summary without another API call' );
			$this->assertSame( 'Summary: cached', $second['summaries'][0] ?? '' );

			$cache_table = $wpdb->prefix . 'fe_search_ai_summary_cache';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cached_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$cache_table}`" );
			$this->assertSame( 1, $cached_count, 'The summary cache table should hold exactly one row' );
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
			wp_delete_post( $post_id, true );
			$cache_table = $wpdb->prefix . 'fe_search_ai_summary_cache';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "TRUNCATE TABLE `{$cache_table}`" );
		}
	}

	/**
	 * Test that the summary cache is bypassed when a summary override filter is registered.
	 *
	 * Sites overriding summary generation may produce output that is not a pure
	 * function of the chunk text, so neither reads nor writes should happen.
	 *
	 * @since 1.5.2
	 * @return void
	 */
	public function test_summary_cache_bypassed_when_override_filter_present() {
		global $wpdb;
		\FESearchAI\Core\FE_Search_AI_Activator::create_tables();

		$previous_options = get_option( 'fe_search_ai_settings', [] );
		update_option(
			'fe_search_ai_settings',
			[
				'provider' => [
					'chat'       => 'openai',
					'openai_key' => \FESearchAI\Core\FE_Search_AI_Encryption_Helper::encrypt( 'sk-test-key' ),
				],
				'sync'     => [
					'use_summary_for_embedding' => true,
				],
			]
		);

		$override = function ( $result ) {
			return 'Override summary';
		};
		add_filter( 'fe_search_ai_chunk_summary', $override, 10, 1 );

		$post_id = wp_insert_post(
			[
				'post_title'   => 'Cache bypass test post',
				'post_content' => 'content',
				'post_status'  => 'publish',
			]
		);

		try {
			$handler = new \FESearchAI\Ajax\FE_Search_AI_Sync_Handler();
			$post    = get_post( $post_id );
			$chunks  = [
				[
					'content_chunk' => 'Title: Cache bypass test post\nContent:\nunique chunk text for bypass test',
					'post_id'       => $post_id,
					'title'         => 'Cache bypass test post',
				],
			];

			$result = $handler->prepare_embedding_texts_from_chunks( $post, 'en', $chunks );
			$this->assertSame( 'Override summary', $result['summaries'][0] ?? '' );

			$cache_table = $wpdb->prefix . 'fe_search_ai_summary_cache';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cached_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$cache_table}`" );
			$this->assertSame( 0, $cached_count, 'Override summaries must not be written to the cache' );
		} finally {
			remove_filter( 'fe_search_ai_chunk_summary', $override, 10 );
			update_option( 'fe_search_ai_settings', $previous_options );
			wp_delete_post( $post_id, true );
		}
	}
}
