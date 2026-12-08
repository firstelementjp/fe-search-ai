<?php
/**
 * Read-side observability queries for sequence-correlated diagnostics.
 *
 * @package    fe-search-ai
 * @subpackage Core
 * @since      1.5.0
 */

namespace FESearchAI\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides read APIs for system events and retrieval traces.
 *
 * These methods expose only the already-normalized diagnostic metadata stored
 * by the plugin. They do not reconstruct prompts, responses, query text, or
 * visitor conversation content.
 *
 * @since 1.5.0
 */
class FE_Search_AI_Observability {

	/**
	 * Normalizes and validates a sequence ID.
	 *
	 * @since 1.5.0
	 * @param string $sequence_id Raw sequence ID.
	 * @return string Normalized sequence ID, or an empty string when invalid.
	 */
	public static function normalize_sequence_id( $sequence_id ) {
		$sequence_id = sanitize_text_field( (string) $sequence_id );
		if ( strlen( $sequence_id ) > 64 || ! preg_match( '/^[a-z]+_[a-z0-9.]+$/i', $sequence_id ) ) {
			return '';
		}
		return $sequence_id;
	}

	/**
	 * Returns system events for one processing sequence.
	 *
	 * New rows use the dedicated sequence columns. Older rows stored the same
	 * values inside extra_data, so those are included as a compatibility path.
	 *
	 * @since 1.5.0
	 * @param string $sequence_id Processing sequence ID.
	 * @param int    $limit       Maximum number of events.
	 * @return array Normalized system events.
	 */
	public static function get_system_events( $sequence_id, $limit = 200 ) {
		$sequence_id = self::normalize_sequence_id( $sequence_id );
		if ( '' === $sequence_id ) {
			return [];
		}

		global $wpdb;
		$table = $wpdb->prefix . 'fe_search_ai_system_logs';
		if ( ! self::table_exists( $table ) ) {
			return [];
		}

		$limit              = min( 500, max( 1, absint( $limit ) ) );
		$legacy_like        = '%"sequence_id":"' . $wpdb->esc_like( $sequence_id ) . '"%';
		$has_sequence_id    = self::column_exists( $table, 'sequence_id' );
		$has_sequence_order = self::column_exists( $table, 'sequence_order' );
		$sequence_select    = $has_sequence_id ? 'sequence_id' : "'' AS sequence_id";
		$order_select       = $has_sequence_order ? 'sequence_order' : '0 AS sequence_order';
		if ( $has_sequence_id ) {
			$where_sql = '(sequence_id = %s OR (sequence_id = %s AND extra_data LIKE %s))';
			$params    = [ $sequence_id, '', $legacy_like ];
		} else {
			$where_sql = 'extra_data LIKE %s';
			$params    = [ $legacy_like ];
		}
		$order_by = $has_sequence_order ? 'sequence_order ASC, created_at ASC, id ASC' : 'created_at ASC, id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, level, message, extra_data, created_at, {$sequence_select}, {$order_select} FROM `{$table}` WHERE {$where_sql} ORDER BY {$order_by} LIMIT %d",
				...array_merge( $params, [ $limit ] )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( array $row ) {
				$extra_data = self::decode_json_object( $row['extra_data'] ?? '' );
				if ( empty( $row['sequence_id'] ) && isset( $extra_data['sequence_id'] ) ) {
					$row['sequence_id'] = (string) $extra_data['sequence_id'];
				}
				if ( empty( $row['sequence_order'] ) && isset( $extra_data['sequence_order'] ) ) {
					$row['sequence_order'] = (int) $extra_data['sequence_order'];
				}
				$row['data'] = $extra_data;
				unset( $row['extra_data'] );
				return $row;
			},
			$rows
		);
	}

	/**
	 * Returns the newest retrieval trace and its items for one sequence.
	 *
	 * @since 1.5.0
	 * @param string $sequence_id Processing sequence ID.
	 * @return array|null Trace payload, or null when no trace exists.
	 */
	public static function get_trace_by_sequence_id( $sequence_id ) {
		$sequence_id = self::normalize_sequence_id( $sequence_id );
		if ( '' === $sequence_id ) {
			return null;
		}

		global $wpdb;
		$traces_table = $wpdb->prefix . 'fe_search_ai_retrieval_traces';
		$items_table  = $wpdb->prefix . 'fe_search_ai_retrieval_trace_items';
		if ( ! self::table_exists( $traces_table ) || ! self::table_exists( $items_table ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$trace = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, trace_id, sequence_id, query_hash, query_length, pipeline, candidate_count, payload, created_at FROM `{$traces_table}` WHERE sequence_id = %s ORDER BY id DESC LIMIT 1",
				$sequence_id
			),
			ARRAY_A
		);
		if ( ! is_array( $trace ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, trace_id, final_rank, post_id, chunk_hash, source, scores, ranks, payload, created_at FROM `{$items_table}` WHERE trace_id = %s ORDER BY final_rank ASC, id ASC",
				(string) $trace['trace_id']
			),
			ARRAY_A
		);

		$trace['pipeline'] = self::decode_json_object( $trace['pipeline'] ?? '' );
		$payload           = self::decode_json_object( $trace['payload'] ?? '' );
		$trace['metadata'] = isset( $payload['metadata'] ) && is_array( $payload['metadata'] ) ? $payload['metadata'] : [];
		unset( $trace['payload'] );

		$trace['items'] = array_map(
			static function ( array $item ) {
				$payload         = self::decode_json_object( $item['payload'] ?? '' );
				$item['scores']  = self::decode_json_object( $item['scores'] ?? '' );
				$item['ranks']   = self::decode_json_object( $item['ranks'] ?? '' );
				$item['title']   = isset( $payload['title'] ) ? (string) $payload['title'] : '';
				$item['payload'] = $payload;
				return $item;
			},
			is_array( $items ) ? $items : []
		);

		return $trace;
	}

	/**
	 * Checks whether a table exists.
	 *
	 * @since 1.5.0
	 * @param string $table Table name.
	 * @return bool Whether the table exists.
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Checks whether a column exists on a table.
	 *
	 * @since 1.5.0
	 * @param string $table Table name.
	 * @param string $column Column name.
	 * @return bool Whether the column exists.
	 */
	private static function column_exists( $table, $column ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null !== $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ), ARRAY_A );
	}

	/**
	 * Decodes a JSON object into an array.
	 *
	 * @since 1.5.0
	 * @param string $json JSON string.
	 * @return array Decoded object or an empty array.
	 */
	private static function decode_json_object( $json ) {
		$decoded = json_decode( (string) $json, true );
		return is_array( $decoded ) ? $decoded : [];
	}
}
