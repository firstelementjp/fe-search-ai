<?php
/**
 * Unit tests for FE Search AI observability read APIs.
 *
 * @package FE_Search_AI\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

/**
 * Observability query-layer tests.
 *
 * @since 1.5.0
 */
class ObservabilityTest extends TestCase {

	/**
	 * Set up test environment before each test.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		\FESearchAI\Core\FE_Search_AI_Activator::create_tables();
		\FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::clear();
		update_option( 'fe_search_ai_settings', [ 'advanced' => [ 'debug_mode' => true, 'retrieval_trace_persistence' => true ] ] );
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();
		\FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::clear();
		delete_option( 'fe_search_ai_settings' );
	}

	/**
	 * Test sequence ID normalization.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_normalize_sequence_id_accepts_expected_format() {
		$this->assertSame( 'chat_ab12cd34', \FESearchAI\Core\FE_Search_AI_Observability::normalize_sequence_id( 'chat_ab12cd34' ) );
		$this->assertSame( '', \FESearchAI\Core\FE_Search_AI_Observability::normalize_sequence_id( '../bad' ) );
		$this->assertSame( '', \FESearchAI\Core\FE_Search_AI_Observability::normalize_sequence_id( str_repeat( 'a', 100 ) ) );
	}

	/**
	 * Test direct sequence columns are written and returned in order.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_get_system_events_reads_direct_sequence_columns() {
		$sequence_id = 'chat_obsdirect1';
		\FESearchAI\Core\FE_Search_AI_Logger::log( 'info', 'second_event', [ 'sequence_id' => $sequence_id, 'sequence_order' => 2 ] );
		\FESearchAI\Core\FE_Search_AI_Logger::log( 'info', 'first_event', [ 'sequence_id' => $sequence_id, 'sequence_order' => 1 ] );

		$events = \FESearchAI\Core\FE_Search_AI_Observability::get_system_events( $sequence_id );

		$this->assertCount( 2, $events );
		$this->assertSame( 'first_event', $events[0]['message'] );
		$this->assertSame( 'second_event', $events[1]['message'] );
		$this->assertSame( $sequence_id, $events[0]['sequence_id'] );
		$this->assertSame( 1, (int) $events[0]['sequence_order'] );
	}

	/**
	 * Test legacy extra_data sequence rows remain readable.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_get_system_events_reads_legacy_extra_data_sequence() {
		global $wpdb;
		$sequence_id = 'chat_obslegacy1';
		$table       = $wpdb->prefix . 'fe_search_ai_system_logs';
		$wpdb->insert(
			$table,
			[
				'level'          => 'info',
				'message'        => 'legacy_event',
				'extra_data'     => wp_json_encode( [ 'sequence_id' => $sequence_id, 'sequence_order' => 7, 'provider' => 'openai' ] ),
				'created_at'     => current_time( 'mysql' ),
				'sequence_id'    => '',
				'sequence_order' => 0,
			]
		);

		$events = \FESearchAI\Core\FE_Search_AI_Observability::get_system_events( $sequence_id );

		$this->assertCount( 1, $events );
		$this->assertSame( 'legacy_event', $events[0]['message'] );
		$this->assertSame( $sequence_id, $events[0]['sequence_id'] );
		$this->assertSame( 7, (int) $events[0]['sequence_order'] );
		$this->assertSame( 'openai', $events[0]['data']['provider'] );
	}

	/**
	 * Test retrieval traces can be read by sequence without exposing raw text.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function test_get_trace_by_sequence_id_returns_header_and_items() {
		$sequence_id = 'chat_obstrace1';
		$trace       = [
			'trace_id'        => 'rt_obs1',
			'sequence_id'     => $sequence_id,
			'query_hash'      => str_repeat( 'a', 64 ),
			'query_length'    => 8,
			'pipeline'        => [ 'bm25' => true, 'qdrant' => true, 'rrf' => true, 'cohere' => false ],
			'candidate_count' => 1,
			'metadata'        => [ 'provider' => 'openai' ],
			'items'           => [
				[
					'final_rank' => 1,
					'post_id'    => 123,
					'title'      => 'Public post title',
					'chunk_hash' => str_repeat( 'b', 64 ),
					'source'     => 'hybrid',
					'scores'     => [ 'bm25_score' => 8.5, 'hybrid_score' => 0.016 ],
					'ranks'      => [ 'bm25_rank' => 2, 'hybrid_rank' => 1 ],
				],
			],
		];

		$this->assertTrue( \FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::record( $trace ) );
		$read = \FESearchAI\Core\FE_Search_AI_Observability::get_trace_by_sequence_id( $sequence_id );

		$this->assertIsArray( $read );
		$this->assertSame( 'rt_obs1', $read['trace_id'] );
		$this->assertSame( $sequence_id, $read['sequence_id'] );
		$this->assertSame( str_repeat( 'a', 64 ), $read['query_hash'] );
		$this->assertTrue( $read['pipeline']['bm25'] );
		$this->assertSame( 'openai', $read['metadata']['provider'] );
		$this->assertCount( 1, $read['items'] );
		$this->assertSame( 'Public post title', $read['items'][0]['title'] );
		$this->assertSame( 8.5, $read['items'][0]['scores']['bm25_score'] );
		$this->assertArrayNotHasKey( 'question', $read );
	}
}
