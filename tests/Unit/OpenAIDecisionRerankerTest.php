<?php
/**
 * Unit tests for FE Search AI OpenAI Decision Reranker.
 *
 * @package FE_Search_AI\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

/**
 * OpenAI decision reranker functionality tests.
 *
 * @since 1.6.0
 */
class OpenAIDecisionRerankerTest extends TestCase {

	/**
	 * Set up test environment before each test.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		delete_option( 'fe_search_ai_settings' );
		remove_all_filters( 'pre_http_request' );
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( 'fe_search_ai_settings' );
		parent::tearDown();
	}

	/**
	 * Test that the OpenAI decision reranker class exists.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_openai_decision_reranker_class_exists() {
		$this->assertTrue( class_exists( 'FESearchAI\Core\FE_Search_AI_OpenAI_Decision_Reranker' ), 'OpenAI decision reranker class should exist' );
	}

	/**
	 * Test decision reranking orders chunks by predicate probability.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_maybe_rerank_chunks_orders_by_decision_probability() {
		update_option(
			'fe_search_ai_settings',
			[
				'rerank'   => [
					'enabled' => true,
					'top_n'   => 2,
				],
				'provider' => [
					'rerank'     => 'openai_decision',
					'openai_key' => 'test-openai-key',
				],
			]
		);

		$captured_body = null;
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$captured_body ) {
				if ( 'https://api.openai.com/v1/decisions' !== $url ) {
					return $preempt;
				}
				$captured_body = json_decode( $args['body'], true );
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'answers' => [
								[
									'type'        => 'predicate',
									'name'        => 'candidate_1',
									'probability' => 0.21,
								],
								[
									'type'        => 'predicate',
									'name'        => 'candidate_2',
									'probability' => 0.93,
								],
							],
							'usage'   => [
								'input_tokens'  => 120,
								'output_tokens' => 0,
							],
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);

		$chunks = [
			[
				'content_chunk' => 'Less relevant chunk',
				'post_id'       => 1,
			],
			[
				'content_chunk' => 'Most relevant chunk',
				'post_id'       => 2,
			],
		];

		$result = \FESearchAI\Core\FE_Search_AI_Cohere_Reranker::maybe_rerank_chunks( $chunks, 'test question' );

		$this->assertCount( 2, $result, 'Both chunks should be returned' );
		$this->assertSame( 2, $result[0]['post_id'], 'The higher-probability candidate should rank first' );
		$this->assertSame( 0.93, $result[0]['decision_relevance_score'], 'The decision score should be attached' );
		$this->assertSame( 1, $result[0]['decision_rank'], 'The decision rank should be attached' );
		$this->assertSame( 1, $result[1]['post_id'], 'The lower-probability candidate should rank second' );
		$this->assertSame( 'gpt-6-luna', $captured_body['model'], 'The fixed free-tier decision model should be used' );
		$this->assertCount( 2, $captured_body['questions'], 'One predicate question should be sent per candidate' );
		$this->assertSame( 'predicate', $captured_body['questions'][0]['type'], 'Candidate scoring should use predicate questions' );
		$this->assertStringContainsString( '[C1]', $captured_body['input'], 'Candidates should be numbered in the shared input' );
	}

	/**
	 * Test missing OpenAI API key falls back to the original order.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_maybe_rerank_chunks_missing_key_falls_back_to_original_order() {
		update_option(
			'fe_search_ai_settings',
			[
				'rerank'   => [
					'enabled' => true,
					'top_n'   => 2,
				],
				'provider' => [
					'rerank'     => 'openai_decision',
					'openai_key' => '',
				],
			]
		);

		$chunks = [
			[ 'content_chunk' => 'First chunk', 'post_id' => 1 ],
			[ 'content_chunk' => 'Second chunk', 'post_id' => 2 ],
		];

		$result = \FESearchAI\Core\FE_Search_AI_Cohere_Reranker::maybe_rerank_chunks( $chunks, 'test question' );

		$this->assertSame( 1, $result[0]['post_id'], 'Original order should be preserved without an API key' );
		$this->assertArrayNotHasKey( 'decision_relevance_score', $result[0], 'No decision score should be attached on fallback' );
	}

	/**
	 * Test API errors fall back to the original order.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_maybe_rerank_chunks_api_error_falls_back_to_original_order() {
		update_option(
			'fe_search_ai_settings',
			[
				'rerank'   => [
					'enabled' => true,
					'top_n'   => 2,
				],
				'provider' => [
					'rerank'     => 'openai_decision',
					'openai_key' => 'test-openai-key',
				],
			]
		);

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				if ( 'https://api.openai.com/v1/decisions' !== $url ) {
					return $preempt;
				}
				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'error' => [ 'message' => 'Server error' ] ] ),
					'response' => [
						'code'    => 500,
						'message' => 'Internal Server Error',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);

		$chunks = [
			[ 'content_chunk' => 'First chunk', 'post_id' => 1 ],
			[ 'content_chunk' => 'Second chunk', 'post_id' => 2 ],
		];

		$result = \FESearchAI\Core\FE_Search_AI_Cohere_Reranker::maybe_rerank_chunks( $chunks, 'test question' );

		$this->assertSame( 1, $result[0]['post_id'], 'Original order should be preserved after an API error' );
		$this->assertArrayNotHasKey( 'decision_relevance_score', $result[0], 'No decision score should be attached after an API error' );
	}
}
