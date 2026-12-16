<?php
/**
 * Handles all content synchronization and data retrieval tasks.
 *
 * This file defines the fe_search_ai_Sync_Handler class, which is responsible for
 * all processes related to indexing content, creating vector embeddings, and
 * retrieving relevant information from the database for the chat handler.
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

use FESearchAI\Core\FE_Search_AI_License;
use WP_Error;

/**
 * Main controller for all data synchronization processes.
 *
 * This class manages both manual (AJAX-based) and real-time (hook-based)
 * content synchronization. It also provides the core search method (`find_similar_chunks`)
 * used by other classes to retrieve contextually relevant data.
 *
 * @since 0.9.0
 * @package    fe-search-ai
 * @subpackage Ajax
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_Sync_Handler {

	/**
	 * Plugin options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * License activation status.
	 *
	 * @var bool
	 */
	private $is_license_active;

	/**
	 * Japanese tokenizer engine identifier.
	 *
	 * @var string
	 */
	private $japanese_tokenizer = 'tinysegmenter';

	/**
	 * Initializes options, tokenizer selection, license status, and hooks.
	 *
	 * @return void
	 */
	public function __construct() {

		$this->options = get_option( 'fe_search_ai_settings', [] );

		$this->is_license_active = FE_Search_AI_License::is_pro_active();

		add_filter( 'fe_search_ai_tokenizer_status', [ $this, 'add_japanese_tokenizer_status' ] );
		add_action( 'wp_ajax_fe_search_ai_start_sync', [ $this, 'ajax_start_sync' ] );
		add_action( 'wp_ajax_fe_search_ai_process_batch', [ $this, 'ajax_process_batch' ] );
		add_action( 'wp_ajax_fe_search_ai_update_sync_timestamp', [ $this, 'ajax_update_sync_timestamp' ] );
		add_action( 'wp_ajax_fe_search_ai_delete_vectors', [ $this, 'ajax_delete_vectors' ] );
		add_action( 'wp_ajax_fe_search_ai_start_smart_sync', [ $this, 'ajax_start_smart_sync' ] );
		add_action( 'wp_ajax_fe_search_ai_update_settings_hash', [ $this, 'ajax_update_settings_hash' ] );

		if ( is_admin() ) {
			add_action( 'admin_notices', [ $this, 'render_i18n_notice' ] );
		}
	}

	/**
	 * Builds embedding input texts from chunks.
	 *
	 * When the sync option "use_summary_for_embedding" is enabled, this method
	 * generates a normalized summary per chunk using the selected chat provider
	 * and uses that summary as the embedding input. Summaries are stored for
	 * later inspection and troubleshooting.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_Post $post             The post being processed.
	 * @param string   $lang_code         Language code (e.g. "en", "ja").
	 * @param array    $chunks_with_meta  Chunk array as returned by create_chunks_from_post().
	 * @return array{embedding_texts: array, summaries: array, summary_hashes: array}
	 */
	public function prepare_embedding_texts_from_chunks( $post, $lang_code, $chunks_with_meta ) {
		$options     = get_option( 'fe_search_ai_settings', [] );
		$sync_root   = isset( $options['sync'] ) && is_array( $options['sync'] ) ? $options['sync'] : [];
		$use_summary = ! empty( $sync_root['use_summary_for_embedding'] );

		$embedding_texts = [];
		$summaries       = [];
		$summary_hashes  = [];

		$failure_count      = 0;
		$first_error_code   = '';
		$first_error_detail = '';

		$summary_cache = $use_summary ? $this->load_summary_cache( $chunks_with_meta, $post, $lang_code ) : [];

		foreach ( $chunks_with_meta as $index => $chunk_item ) {
			$chunk_text = isset( $chunk_item['content_chunk'] ) ? (string) $chunk_item['content_chunk'] : '';
			if ( '' === trim( $chunk_text ) ) {
				$embedding_texts[ $index ] = '';
				$summaries[ $index ]       = '';
				$summary_hashes[ $index ]  = '';
				continue;
			}

			if ( ! $use_summary ) {
				$embedding_texts[ $index ] = $chunk_text;
				$summaries[ $index ]       = '';
				$summary_hashes[ $index ]  = '';
				continue;
			}

			$summary_hash = md5( $chunk_text );
			$cache_key    = $this->get_summary_cache_key( $chunk_item, $post, $lang_code );
			if ( null !== $summary_cache && '' !== $cache_key && isset( $summary_cache[ $cache_key ] ) ) {
				$summary = $summary_cache[ $cache_key ];
			} else {
				$summary = $this->generate_summary_for_chunk( $chunk_item, $post, $lang_code );
				if ( ! is_wp_error( $summary ) && '' !== trim( (string) $summary ) && null !== $summary_cache && '' !== $cache_key ) {
					$this->store_summary_cache( $cache_key, (string) $summary );
				}
			}

			if ( is_wp_error( $summary ) ) {
				++$failure_count;
				if ( '' === $first_error_code ) {
					$first_error_code   = (string) $summary->get_error_code();
					$first_error_detail = (string) $summary->get_error_message();
					$error_data         = $summary->get_error_data();
					if ( is_array( $error_data ) && ! empty( $error_data['upstream_message'] ) ) {
						$first_error_detail .= ' (' . (string) $error_data['upstream_message'] . ')';
					}
				}
				$summary = '';
			} else {
				$summary = is_string( $summary ) ? trim( $summary ) : '';
			}

			if ( '' === $summary ) {
				// Fail safe: fall back to the original chunk for embedding.
				$embedding_texts[ $index ] = $chunk_text;
				$summaries[ $index ]       = '';
				$summary_hashes[ $index ]  = '';
				continue;
			}

			$embedding_texts[ $index ] = $summary;
			$summaries[ $index ]       = $summary;
			$summary_hashes[ $index ]  = $summary_hash;
		}

		if ( $failure_count > 0 ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Summary generation failed; falling back to raw chunk text for embedding.',
				[
					'post_id'        => $post->ID,
					'failed_chunks'  => $failure_count,
					'error_code'     => $first_error_code,
					'error_detail'   => $first_error_detail,
					'embedding_note' => 'Affected chunks were embedded without summaries.',
				]
			);
		}

		return [
			'embedding_texts' => $embedding_texts,
			'summaries'       => $summaries,
			'summary_hashes'  => $summary_hashes,
		];
	}

	/**
	 * Starts a full rebuild of the index.
	 *
	 * Truncates vector and keyword tables and returns target post IDs
	 * and pagination data to the client.
	 *
	 * @return void
	 */
	public function ajax_start_sync() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		global $wpdb;
		$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
		$index_table   = $wpdb->prefix . 'fe_search_ai_keyword_index';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Table name is interpolated but controlled internally.
		$wpdb->query( "TRUNCATE TABLE `{$vectors_table}`" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Table name is interpolated but controlled internally.
		$wpdb->query( "TRUNCATE TABLE `{$index_table}`" );

		// Drop all Qdrant points for this site so that posts no longer
		// eligible (protected, unpublished, excluded) do not linger.
		$this->delete_all_site_vectors_from_qdrant();

		// Normalize sync options structure to a safe array using new schema.
		$sync_root = $this->options['sync'] ?? [];
		if ( ! is_array( $sync_root ) ) {
			$sync_root = [];
		}
		$targets = isset( $sync_root['targets'] ) && is_array( $sync_root['targets'] ) ? $sync_root['targets'] : [];

		$include_ids_str = '';
		$exclude_ids_str = '';
		if ( isset( $sync_root['include'] ) && is_array( $sync_root['include'] ) ) {
			$include_ids_str = (string) ( $sync_root['include']['ids'] ?? '' );
		}
		if ( isset( $sync_root['exclude'] ) && is_array( $sync_root['exclude'] ) ) {
			$exclude_ids_str = (string) ( $sync_root['exclude']['ids'] ?? '' );
		}

		$limit = isset( $sync_root['limit'] ) ? (int) $sync_root['limit'] : -1;

		$post_types_to_sync = [];
		if ( ! empty( $targets ) ) {
			foreach ( $targets as $pt_slug => $pt_options ) {
				if ( ! empty( $pt_options['enabled'] ) ) {
					$include_title   = (bool) ( $pt_options['snippet_include_title'] ?? $pt_options['include_title'] ?? false );
					$include_content = (bool) ( $pt_options['snippet_include_content'] ?? $pt_options['include_content'] ?? false );
					$include_date    = (bool) ( $pt_options['snippet_include_date'] ?? $pt_options['include_date'] ?? false );
					$include_author  = (bool) ( $pt_options['snippet_include_author'] ?? $pt_options['include_author'] ?? false );

					// Skip if no Include in Chunk Data options are selected
					$has_any_snippet = (
					$include_title ||
					$include_content ||
					$include_date ||
					$include_author ||
					! empty(
						array_filter(
							array_map(
								function ( $tax_config ) {
									return ! empty( $tax_config['enabled'] );
								},
								$pt_options['snippet_taxonomies'] ?? []
							)
						)
					)
					);
					// Hook name is properly prefixed with fe_search_ai_.
					$has_any_snippet = (bool) apply_filters( 'fe_search_ai_sync_target_has_snippet', $has_any_snippet, $pt_options, $pt_slug );
					if ( $has_any_snippet ) {
						$post_types_to_sync[] = $pt_slug;
					}
				}
			}
		}

		$args = [
			'post_status'    => 'publish',
			'has_password'   => false,
			'fields'         => 'ids',
			'cache_results'  => false,
			'posts_per_page' => $limit,
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

		$include_ids = array_filter( array_map( 'intval', explode( ',', $include_ids_str ) ) );
		$exclude_ids = array_filter( array_map( 'intval', explode( ',', $exclude_ids_str ) ) );

		if ( ! empty( $include_ids ) ) {
			$args['post__in'] = $include_ids;
		} else {
			$args['post_type'] = empty( $post_types_to_sync ) ? [ 'post', 'page' ] : $post_types_to_sync;
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			// Exclusion is necessary for user-specified post IDs to exclude from sync.
			if ( ! empty( $exclude_ids ) ) {
				$args['post__not_in'] = $exclude_ids;
			}
		}

		/**
		 * Filters the query arguments used to fetch posts for synchronization.
		 *
		 * This hook allows developers to add custom query parameters (e.g., meta_query,
		 * category__in) to modify which posts are selected for indexing by the AI.
		 *
		 * @since 0.9.0
		 *
		 * @param array $args The array of query arguments passed to `get_posts()`.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$args = apply_filters( 'fe_search_ai_sync_query_args', $args );

		$all_post_ids = get_posts( $args );
		$total_posts  = count( $all_post_ids );

		$sync_options   = isset( $this->options['sync'] ) && is_array( $this->options['sync'] ) ? $this->options['sync'] : [];
		$raw_batch_size = isset( $sync_options['batch_size'] ) ? (int) $sync_options['batch_size'] : 10;
		$batch_size     = max( 1, $raw_batch_size );
		$total_pages    = ( $total_posts > 0 ) ? ceil( $total_posts / $batch_size ) : 0;

		wp_send_json_success(
			[
				'total_pages' => $total_pages,
				'total_posts' => $total_posts,
				'post_ids'    => $all_post_ids, // Pass the list of IDs to be processed to JS
				'batch_size'  => $batch_size,
			]
		);
	}

	/**
	 * Starts a smart (incremental) sync based on the last sync timestamp.
	 *
	 * Detects deleted and updated posts and returns only the IDs that
	 * need to be reindexed.
	 *
	 * @return void
	 */
	public function ajax_start_smart_sync() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		// Use the new sync schema for static configuration: enabled post types,
		// limits, etc. are stored under fe_search_ai_settings['sync'].
		$sync_root = $this->options['sync'] ?? [];
		if ( ! is_array( $sync_root ) ) {
			$sync_root = [];
		}
		$targets    = isset( $sync_root['targets'] ) && is_array( $sync_root['targets'] ) ? $sync_root['targets'] : [];
		$sync_limit = isset( $sync_root['limit'] ) ? (int) $sync_root['limit'] : -1;

		// Runtime state (status/settings) is stored separately in
		// fe_search_ai_sync_state to avoid interference from settings sanitization
		// or other code paths that update fe_search_ai_settings.
		$sync_state         = get_option( 'fe_search_ai_sync_state', [] );
		$sync_status        = isset( $sync_state['status'] ) && is_array( $sync_state['status'] ) ? $sync_state['status'] : [];
		$state_settings     = isset( $sync_state['settings'] ) && is_array( $sync_state['settings'] ) ? $sync_state['settings'] : [];
		$post_types_to_sync = [];
		if ( ! empty( $targets ) ) {
			foreach ( $targets as $pt_slug => $pt_options ) {
				if ( ! empty( $pt_options['enabled'] ) ) {
					// Skip if no Include in Chunk Data options are selected
					$has_any_snippet = (
					! empty( $pt_options['include_title'] ) ||
					! empty( $pt_options['include_content'] ) ||
					! empty( $pt_options['include_date'] ) ||
					! empty( $pt_options['include_author'] ) ||
					! empty(
						array_filter(
							array_map(
								function ( $tax_config ) {
									return ! empty( $tax_config['enabled'] );
								},
								$pt_options['snippet_taxonomies'] ?? []
							)
						)
					)
					);
					// Hook name is properly prefixed with fe_search_ai_.
					$has_any_snippet = (bool) apply_filters( 'fe_search_ai_sync_target_has_snippet', $has_any_snippet, $pt_options, $pt_slug );
					if ( $has_any_snippet ) {
						$post_types_to_sync[] = $pt_slug;
					}
				}
			}
		}

		if ( empty( $post_types_to_sync ) ) {
			wp_send_json_success(
				[
					'total_pages' => 0,
					'total_posts' => 0,
					'post_ids'    => [],
				]
			);
			return;
		}

		// Check if sync settings have changed.
		// Derive a pure "settings snapshot" from the static sync config by
		// removing any runtime fields before hashing.
		$settings_root = $sync_root;
		unset( $settings_root['status'], $settings_root['settings'] );
		$current_settings_hash = md5( wp_json_encode( $settings_root ) );
		$last_settings_hash    = $state_settings['hash'] ?? '';
		$last_sync_timestamp   = (int) ( $state_settings['last_sync_timestamp'] ?? 0 );

		if ( $last_sync_timestamp && $current_settings_hash !== $last_settings_hash ) {
			wp_send_json_error( [ 'message' => __( 'Sync settings have changed. Please use "Rebuild All" to apply the new settings.', 'fe-search-ai' ) ] );
		}

		// Find deleted posts
		global $wpdb;
		$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name is interpolated but controlled internally.
		$indexed_post_ids      = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT post_id FROM {$vectors_table}" ) );
		$all_existing_post_ids = array_map(
			'intval',
			get_posts(
				[
					'post_type'      => $post_types_to_sync,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'post_status'    => 'publish',
					'has_password'   => false,
				]
			)
		);
		$deleted_post_ids      = array_diff( $indexed_post_ids, $all_existing_post_ids );

		if ( ! empty( $deleted_post_ids ) ) {
			foreach ( $deleted_post_ids as $post_id ) {
				$GLOBALS['fe_search_ai_sync_hooks']->delete_post_from_index( $post_id );
				$this->delete_vectors_from_qdrant( $post_id );
			}
		}

		// --- 4. Find new and updated posts ---
		// Baseline is now stored only in sync['status']['last_sync_timestamp'].
		$last_sync = isset( $sync_status['last_sync_timestamp'] ) ? (int) $sync_status['last_sync_timestamp'] : 0;

		// If there is no previous sync timestamp, we treat this as "no baseline"
		// and do NOT attempt a Smart Sync (to avoid syncing the entire site by mistake).
		if ( 0 === $last_sync ) {
			wp_send_json_success(
				[
					'total_pages' => 0,
					'total_posts' => 0,
					'post_ids'    => [],
					'message'     => __( 'No previous sync baseline found. Please run "Rebuild Index" once before using "Sync Changes".', 'fe-search-ai' ),
				]
			);
		}
		// Convert the stored Unix timestamp to a GMT datetime string for post_modified_gmt.
		$last_sync_gmt_datetime = gmdate( 'Y-m-d H:i:s', $last_sync );

		$updated_post_ids = get_posts(
			[
				'post_type'      => $post_types_to_sync,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'has_password'   => false,
				'date_query'     => [
					[
						'column' => 'post_modified_gmt',
						'after'  => $last_sync_gmt_datetime,
					],
				],
			]
		);

		// --- 5. Apply global sync limit and return the list of IDs to process to JavaScript ---
		$post_ids_to_process = array_values( array_unique( $updated_post_ids ) );
		if ( $sync_limit > 0 && count( $post_ids_to_process ) > $sync_limit ) {
			$post_ids_to_process = array_slice( $post_ids_to_process, 0, $sync_limit );
		}
		$total_posts = count( $post_ids_to_process );

		// Enforce a minimum batch size of 1 to avoid division by zero.
		$raw_batch_size = isset( $sync_options['batch_size'] ) ? (int) $sync_options['batch_size'] : 10;
		$batch_size     = max( 1, $raw_batch_size );
		$total_pages    = ( $total_posts > 0 ) ? ceil( $total_posts / $batch_size ) : 0;

		// After a successful sync, the settings hash should be updated.
		// We do this here, assuming the JS process will complete.
		// update_option( 'fe_search_ai_last_settings_hash', $current_settings_hash );

		wp_send_json_success(
			[
				'total_pages' => $total_pages,
				'total_posts' => $total_posts,
				'post_ids'    => $post_ids_to_process,
				'batch_size'  => $batch_size,
			]
		);
	}

	/**
	 * Updates the saved hash of the sync settings.
	 * This is called after a successful sync process.
	 */
	public function ajax_update_settings_hash() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		// Pull the freshest static sync configuration from the main settings.
		$options   = get_option( 'fe_search_ai_settings', [] );
		$sync_root = isset( $options['sync'] ) && is_array( $options['sync'] ) ? $options['sync'] : [];

		// Derive the same settings snapshot used in ajax_start_smart_sync by
		// removing runtime/state fields before hashing.
		$settings_root = $sync_root;
		unset( $settings_root['status'], $settings_root['settings'] );
		$current_settings_hash = md5( wp_json_encode( $settings_root ) );

		// Runtime state (status/settings) is stored in a dedicated option so that
		// it is not affected by settings sanitization or other writers.
		$state = get_option( 'fe_search_ai_sync_state', [] );
		if ( ! is_array( $state ) ) {
			$state = [];
		}
		if ( ! isset( $state['settings'] ) || ! is_array( $state['settings'] ) ) {
			$state['settings'] = [];
		}
		if ( ! isset( $state['status'] ) || ! is_array( $state['status'] ) ) {
			$state['status'] = [];
		}

		$now = time();
		if ( empty( $state['status']['last_sync_timestamp'] ) ) {
			$state['status']['last_sync_timestamp'] = $now;
		}

		$state['settings']['hash']                = $current_settings_hash;
		$state['settings']['last_sync_timestamp'] = (int) $state['status']['last_sync_timestamp'];

		update_option( 'fe_search_ai_sync_state', $state );

		wp_send_json_success();
	}

	/**
	 * Processes a batch of posts for indexing.
	 *
	 * Creates text chunks, requests embeddings, stores vectors, and
	 * builds the keyword index for the given post IDs.
	 *
	 * @return void
	 */
	public function ajax_process_batch() {
		try {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			// Required for long-running batch processing.
			set_time_limit( 0 );
			ob_start();

			check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( [ 'message' => 'Permission denied.' ] );
			}

			// Process input data
			$page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
			// Input is JSON string, validated by json_decode().
			$post_ids_json  = isset( $_POST['post_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['post_ids'] ) ) : '[]';
			$post_ids       = json_decode( $post_ids_json, true );
			$sync_options   = isset( $this->options['sync'] ) && is_array( $this->options['sync'] ) ? $this->options['sync'] : [];
			$raw_batch_size = isset( $sync_options['batch_size'] ) ? (int) $sync_options['batch_size'] : 10;
			$batch_size     = max( 1, $raw_batch_size );
			$offset         = ( $page - 1 ) * $batch_size;
			$batch_ids      = array_slice( $post_ids, $offset, $batch_size );

			if ( empty( $batch_ids ) ) {
				ob_end_clean();
				wp_send_json_success( [ 'message' => 'No more posts to process.' ] );
				return;
			}

			// Retrieve post data
			$posts_batch = get_posts(
				[
					'post__in'            => $batch_ids,
					'post_type'           => 'any',
					'orderby'             => 'post__in',
					'posts_per_page'      => count( $batch_ids ),
					'ignore_sticky_posts' => 1,
					'post_status'         => 'publish',
					'has_password'        => false,
				]
			);

			// Determine language code once per batch.
			$locale    = get_locale();
			$lang_code = strstr( $locale, '_', true );
			if ( false === $lang_code ) {
				$lang_code = $locale;
			}

			// Read vector store configuration to determine if Qdrant is enabled.
			$settings      = get_option( 'fe_search_ai_settings', [] );
			$vector_config = isset( $settings['vector'] ) && is_array( $settings['vector'] ) ? $settings['vector'] : [];
			$qdrant_config = isset( $vector_config['qdrant'] ) && is_array( $vector_config['qdrant'] ) ? $vector_config['qdrant'] : [];
			$vector_store  = $vector_config['store'] ?? 'mariadb';
			$stores        = isset( $vector_config['stores'] ) && is_array( $vector_config['stores'] ) ? $vector_config['stores'] : [];
			$qdrant_store  = isset( $stores['qdrant'] ) ? ! empty( $stores['qdrant'] ) : ( 'qdrant' === $vector_store );

			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'INFO',
				'Qdrant config check in ajax_process_batch.',
				[
					'vector_store'  => $vector_store,
					'stores'        => $stores,
					'vector_config' => $vector_config,
					'qdrant_config' => $qdrant_config,
					'collection'    => $qdrant_config['collection'] ?? 'NOT_SET',
					'endpoint'      => $qdrant_config['endpoint'] ?? 'NOT_SET',
					'api_key_set'   => ! empty( $qdrant_config['api_key'] ),
				]
			);

			$qdrant_enabled = (
				$qdrant_store
				&& ! empty( $qdrant_config['endpoint'] )
				&& ! empty( $qdrant_config['api_key'] )
				&& ! empty( $qdrant_config['collection'] )
			);

			// Process each post
			foreach ( $posts_batch as $post ) {
				$chunks_with_meta = $this->create_chunks_from_post( $post );
				if ( empty( $chunks_with_meta ) ) {
					continue;
				}

				$prepared        = $this->prepare_embedding_texts_from_chunks( $post, $lang_code, $chunks_with_meta );
				$embedding_texts = $prepared['embedding_texts'] ?? [];
				$summaries       = $prepared['summaries'] ?? [];
				$summary_hashes  = $prepared['summary_hashes'] ?? [];
				foreach ( $chunks_with_meta as $i => $chunk_item ) {
					$chunks_with_meta[ $i ]['summary_text'] = isset( $summaries[ $i ] ) ? (string) $summaries[ $i ] : '';
				}
				$embedding_texts    = array_values( $embedding_texts );
				$embedding_response = $this->get_embeddings_via_selected_provider( $embedding_texts );

				if ( ! is_wp_error( $embedding_response ) && ! empty( $embedding_response['data'] ) ) {
					$embedding_model = $embedding_response['embedding_model'] ?? '';
					$embedding_dim   = (int) ( $embedding_response['embedding_dim'] ?? 0 );
					global $wpdb;
					$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
					$index_table   = $wpdb->prefix . 'fe_search_ai_keyword_index';
					$vectors_data  = $embedding_response['data'];

					foreach ( $vectors_data as $index => $vector_item ) {
						if ( empty( $vector_item['embedding'] ) ) {
							continue;
						}

						$chunk_item          = $chunks_with_meta[ $index ];
						$summary_text        = isset( $summaries[ $index ] ) ? (string) $summaries[ $index ] : '';
						$summary_hash        = isset( $summary_hashes[ $index ] ) ? (string) $summary_hashes[ $index ] : '';
						$keyword_index_data  = $this->build_keyword_index_data( $chunk_item['content_chunk'] );
						$keyword_token_count = (int) ( $keyword_index_data['token_count'] ?? 0 );
						$term_frequencies    = isset( $keyword_index_data['term_frequencies'] ) && is_array( $keyword_index_data['term_frequencies'] ) ? $keyword_index_data['term_frequencies'] : [];

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						// Direct insert required for custom table. Table name is controlled internally.
						$wpdb->insert(
							$vectors_table,
							[
								'post_id'             => $post->ID,
								'lang'                => $lang_code,
								'chunk_index'         => $index,
								'content_chunk'       => $chunk_item['content_chunk'],
								'summary_text'        => $summary_text,
								'summary_hash'        => $summary_hash,
								'vector_data'         => wp_json_encode( $vector_item['embedding'] ),
								'embedding_model'     => $embedding_model,
								'embedding_dim'       => $embedding_dim,
								'keyword_token_count' => $keyword_token_count,
								'created_at'          => current_time( 'mysql' ),
							]
						);
						$vector_id = $wpdb->insert_id;

						if ( $vector_id ) {
							$this->insert_keyword_index_terms( $index_table, $vector_id, $lang_code, $term_frequencies );
						}
					}

					// Mirror vectors to Qdrant when enabled in Pro settings.
					if ( $qdrant_enabled ) {
						$this->upsert_vectors_to_qdrant( $post, $lang_code, $chunks_with_meta, $vectors_data, $qdrant_config );
					}
				}
			}

			ob_end_clean(); // Discard all unintended outputs even in case of success.
			wp_send_json_success( [ 'message' => 'Batch ' . $page . ' processed.' ] );

		} catch ( \Throwable $t ) {
			if ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			if ( ! headers_sent() ) {
				wp_send_json_error( [ 'message' => 'A fatal error occurred on the server: ' . $t->getMessage() ] );
			}
		}
	}

	/**
	 * Updates the stored timestamp of the last successful sync.
	 *
	 * This timestamp is used as the baseline for smart sync.
	 *
	 * @return void
	 */
	public function ajax_update_sync_timestamp() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		$now = time();

		// Runtime state is stored in a dedicated option to avoid interference
		// from settings sanitization or other writers of fe_search_ai_settings.
		$state = get_option( 'fe_search_ai_sync_state', [] );
		if ( ! is_array( $state ) ) {
			$state = [];
		}
		if ( ! isset( $state['status'] ) || ! is_array( $state['status'] ) ) {
			$state['status'] = [];
		}
		$state['status']['last_sync_timestamp'] = $now;
		update_option( 'fe_search_ai_sync_state', $state );
		// Keep an in-memory mirror if needed by this request lifecycle.
		$this->options['sync_status'] = $state['status'];

		wp_send_json_success();
	}

	/**
	 * Deletes all vectors and keyword index records.
	 *
	 * Also resets sync-related timestamps and legacy options.
	 *
	 * @return void
	 */
	public function ajax_delete_vectors() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		global $wpdb;
		$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
		$index_table   = $wpdb->prefix . 'fe_search_ai_keyword_index';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Table name is interpolated but controlled internally.
		$wpdb->query( "TRUNCATE TABLE `{$vectors_table}`" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Table name is interpolated but controlled internally.
		$wpdb->query( "TRUNCATE TABLE `{$index_table}`" );

		// Reset last sync timestamps inside the main settings array.
		$options = $this->options;
		if ( is_array( $options ) && isset( $options['sync'] ) && is_array( $options['sync'] ) ) {
			if ( isset( $options['sync']['status'] ) && is_array( $options['sync']['status'] ) ) {
				$options['sync']['status']['last_sync_timestamp'] = 0;
			}
			if ( isset( $options['sync']['options'] ) && is_array( $options['sync']['options'] ) ) {
				$options['sync']['options']['last_sync_timestamp'] = 0;
			}
			update_option( 'fe_search_ai_settings', $options );
			$this->options = $options;
		}

		wp_send_json_success( __( 'All sync data has been deleted.', 'fe-search-ai' ) );
	}

	/**
	 * Upserts vectors for a single post into Qdrant when configured in Pro settings.
	 *
	 * @param \WP_Post $post             The post being processed.
	 * @param string   $lang_code        Language code (e.g. "en", "ja").
	 * @param array    $chunks_with_meta Array of chunks with permalink metadata.
	 * @param array    $vectors_data     Embedding response data from provider.
	 * @param array    $qdrant_config    Qdrant configuration from Pro settings.
	 * @return void
	 */
	public function upsert_vectors_to_qdrant( $post, $lang_code, $chunks_with_meta, $vectors_data, $qdrant_config ) {
		\FESearchAI\Core\FE_Search_AI_Logger::log(
			'INFO',
			'Qdrant upsert invoked.',
			[ 'post_id' => $post->ID ]
		);

		$endpoint   = isset( $qdrant_config['endpoint'] ) ? rtrim( $qdrant_config['endpoint'], '/' ) : '';
		$collection = $qdrant_config['collection'] ?? '';
		$api_key    = isset( $qdrant_config['api_key'] ) && ! empty( $qdrant_config['api_key'] )
			? \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $qdrant_config['api_key'] )
			: '';

		if ( empty( $endpoint ) || empty( $collection ) || empty( $api_key ) ) {
			return;
		}

		$points = [];
		foreach ( $vectors_data as $index => $vector_item ) {
			if ( empty( $vector_item['embedding'] ) || empty( $chunks_with_meta[ $index ] ) ) {
				continue;
			}

			$chunk        = $chunks_with_meta[ $index ];
			$summary_text = isset( $chunk['summary_text'] ) ? (string) $chunk['summary_text'] : '';
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$snippet_length = (int) apply_filters( 'fe_search_ai_qdrant_snippet_length', 1000, $post, $chunk );
			if ( $snippet_length <= 0 ) {
				$snippet_length = 1000;
			}

			// The snippet always carries the raw chunk text so retrieval can
			// ground answers in the original content; the summary is stored in
			// its own payload field and only ever serves as embedding input or
			// reranking material.
			$content_for_snippet = isset( $chunk['content_chunk'] ) ? (string) $chunk['content_chunk'] : '';

			$points[] = [
				'id'      => (int) ( $post->ID * 10000 + $index ),
				'vector'  => $vector_item['embedding'],
				'payload' => [
					'site_id'         => get_current_blog_id(),
					'post_id'         => $post->ID,
					'permalink'       => $chunk['permalink'] ?? get_permalink( $post ),
					'title'           => get_the_title( $post ),
					'content_snippet' => mb_substr( $content_for_snippet, 0, $snippet_length ),
					'summary'         => $summary_text,
					'language'        => $lang_code,
					'source'          => 'post',
				],
			];
		}

		if ( empty( $points ) ) {
			return;
		}

		$body     = [ 'points' => $points ];
		$url      = $endpoint . '/collections/' . rawurlencode( $collection ) . '/points';
		$response = wp_remote_request(
			$url,
			[
				'method'  => 'PUT',
				'headers' => [
					'Content-Type' => 'application/json',
					'api-key'      => $api_key,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 20,
			]
		);

		if ( is_wp_error( $response ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant upsert request failed.',
				[
					'post_id'       => $post->ID,
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
				]
			);
			return;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			$body_text = wp_remote_retrieve_body( $response );
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant upsert returned non-2xx status.',
				[
					'post_id'              => $post->ID,
					'http_status'          => $status_code,
					'response_body_length' => mb_strlen( $body_text ),
					'error_summary'        => mb_substr( $body_text, 0, 300 ),
				]
			);
		}
	}

	/**
	 * Deletes all Qdrant points associated with a post.
	 *
	 * Points are removed via a payload filter on `post_id` (and `site_id` so
	 * shared collections on multisite installs are not affected), since the
	 * exact point IDs depend on the chunk count at indexing time. Failures
	 * are logged but never interrupt the caller: retrieval-time visibility
	 * filtering keeps stale points out of answers regardless.
	 *
	 * @since 1.4.1
	 * @param int $post_id The post ID whose points should be deleted.
	 * @return void
	 */
	public function delete_vectors_from_qdrant( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		$this->delete_qdrant_points(
			[
				[
					'key'   => 'post_id',
					'match' => [ 'value' => $post_id ],
				],
				[
					'key'   => 'site_id',
					'match' => [ 'value' => get_current_blog_id() ],
				],
			]
		);
	}

	/**
	 * Deletes every Qdrant point belonging to the current site.
	 *
	 * Called during a full rebuild so that points for posts no longer
	 * eligible for indexing (e.g. newly password-protected posts) do not
	 * linger in the collection.
	 *
	 * @since 1.4.1
	 * @return void
	 */
	private function delete_all_site_vectors_from_qdrant() {
		$this->delete_qdrant_points(
			[
				[
					'key'   => 'site_id',
					'match' => [ 'value' => get_current_blog_id() ],
				],
			]
		);
	}

	/**
	 * Returns the Qdrant configuration when the Qdrant store is enabled.
	 *
	 * The returned array contains the raw settings values, including the
	 * still-encrypted API key; callers decrypt it as needed. Returns null
	 * when the Qdrant store is disabled or the configuration is incomplete.
	 *
	 * @since 1.4.1
	 * @return array|null Qdrant configuration array, or null.
	 */
	public function get_enabled_qdrant_config() {
		$settings      = get_option( 'fe_search_ai_settings', [] );
		$vector_config = isset( $settings['vector'] ) && is_array( $settings['vector'] ) ? $settings['vector'] : [];
		$qdrant_config = isset( $vector_config['qdrant'] ) && is_array( $vector_config['qdrant'] ) ? $vector_config['qdrant'] : [];
		$vector_store  = $vector_config['store'] ?? 'mariadb';
		$stores        = isset( $vector_config['stores'] ) && is_array( $vector_config['stores'] ) ? $vector_config['stores'] : [];
		$qdrant_store  = isset( $stores['qdrant'] ) ? ! empty( $stores['qdrant'] ) : ( 'qdrant' === $vector_store );

		$endpoint   = isset( $qdrant_config['endpoint'] ) ? rtrim( $qdrant_config['endpoint'], '/' ) : '';
		$collection = $qdrant_config['collection'] ?? '';
		$api_key    = isset( $qdrant_config['api_key'] ) && ! empty( $qdrant_config['api_key'] )
			? \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $qdrant_config['api_key'] )
			: '';

		if ( ! $qdrant_store || empty( $endpoint ) || empty( $collection ) || empty( $api_key ) ) {
			return null;
		}

		return $qdrant_config;
	}

	/**
	 * Issues a Qdrant points/delete request for the given must-conditions.
	 *
	 * No-op when Qdrant is not configured or not enabled as a vector store.
	 *
	 * @since 1.4.1
	 * @param array $must List of Qdrant filter conditions combined with AND.
	 * @return void
	 */
	private function delete_qdrant_points( $must ) {
		$qdrant_config = $this->get_enabled_qdrant_config();
		if ( null === $qdrant_config ) {
			return;
		}

		$endpoint   = rtrim( $qdrant_config['endpoint'], '/' );
		$collection = $qdrant_config['collection'];
		$api_key    = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $qdrant_config['api_key'] );

		$url          = $endpoint . '/collections/' . rawurlencode( $collection ) . '/points/delete';
		$request_args = [
			'method'  => 'POST',
			'headers' => [
				'Content-Type' => 'application/json',
				'api-key'      => $api_key,
			],
			'body'    => wp_json_encode( [ 'filter' => [ 'must' => $must ] ] ),
			'timeout' => 20,
		];
		$response     = wp_remote_request( $url, $request_args );

		// Strict-mode collections reject filtered deletes without a payload
		// index; create the missing indexes once and retry the delete.
		if ( ! is_wp_error( $response ) ) {
			$status_code = (int) wp_remote_retrieve_response_code( $response );
			if ( $status_code < 200 || $status_code >= 300 ) {
				$body_text = wp_remote_retrieve_body( $response );
				if ( false !== strpos( $body_text, 'Index required but not found' )
					&& $this->ensure_qdrant_payload_indexes( $endpoint, $collection, $api_key, $must )
				) {
					$response = wp_remote_request( $url, $request_args );
				}
			}
		}

		if ( is_wp_error( $response ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant delete request failed.',
				[
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
				]
			);
			return;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			$body_text = wp_remote_retrieve_body( $response );
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant delete returned non-2xx status.',
				[
					'http_status'          => $status_code,
					'response_body_length' => mb_strlen( $body_text ),
					'error_summary'        => mb_substr( $body_text, 0, 300 ),
				]
			);
		}
	}

	/**
	 * Creates integer payload indexes for the given filter keys.
	 *
	 * Qdrant collections running in strict mode reject filtered deletes
	 * when a payload index is missing. Creating the indexes on demand
	 * keeps collections set up before this requirement functional
	 * without manual intervention.
	 *
	 * @since 1.5.0
	 * @param string $endpoint   Qdrant endpoint URL.
	 * @param string $collection Collection name.
	 * @param string $api_key    Decrypted Qdrant API key.
	 * @param array  $must       Filter conditions whose keys need indexes.
	 * @return bool True when every required index was created successfully.
	 */
	private function ensure_qdrant_payload_indexes( $endpoint, $collection, $api_key, $must ) {
		$success = true;

		foreach ( $must as $condition ) {
			$field = isset( $condition['key'] ) ? (string) $condition['key'] : '';
			if ( '' === $field ) {
				continue;
			}

			$response = wp_remote_request(
				$endpoint . '/collections/' . rawurlencode( $collection ) . '/index',
				[
					'method'  => 'PUT',
					'headers' => [
						'Content-Type' => 'application/json',
						'api-key'      => $api_key,
					],
					'body'    => wp_json_encode(
						[
							'field_name'   => $field,
							'field_schema' => [
								'type'   => 'integer',
								'lookup' => true,
								'range'  => false,
							],
						]
					),
					'timeout' => 20,
				]
			);

			if ( is_wp_error( $response ) ) {
				$success = false;
				\FESearchAI\Core\FE_Search_AI_Logger::log(
					'ERROR',
					'Qdrant payload index creation request failed.',
					[
						'field'         => $field,
						'error_code'    => $response->get_error_code(),
						'error_message' => $response->get_error_message(),
					]
				);
				continue;
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			if ( $status_code < 200 || $status_code >= 300 ) {
				$success    = false;
				$index_body = wp_remote_retrieve_body( $response );
				\FESearchAI\Core\FE_Search_AI_Logger::log(
					'ERROR',
					'Qdrant payload index creation returned non-2xx status.',
					[
						'field'                => $field,
						'http_status'          => $status_code,
						'response_body_length' => mb_strlen( $index_body ),
						'error_summary'        => mb_substr( $index_body, 0, 300 ),
					]
				);
			}
		}

		return $success;
	}

	/**
	 * Builds the cache key for a chunk summary.
	 *
	 * The key covers the language and the raw chunk text, which are the inputs
	 * of the default summary prompt. Sites customizing the prompt through
	 * filters should salt the key or disable the cache.
	 *
	 * @since 1.5.2
	 * @param array    $chunk_item Chunk item.
	 * @param \WP_Post $post      The post.
	 * @param string   $lang_code  Language code.
	 * @return string Cache key, or an empty string when caching is unavailable.
	 */
	private function get_summary_cache_key( $chunk_item, $post, $lang_code ) {
		$chunk_text = isset( $chunk_item['content_chunk'] ) ? (string) $chunk_item['content_chunk'] : '';
		if ( '' === trim( $chunk_text ) ) {
			return '';
		}
		$key = md5( $lang_code . ':' . $chunk_text );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$key = apply_filters( 'fe_search_ai_summary_cache_key', $key, $chunk_item, $post, $lang_code );
		return is_string( $key ) ? substr( $key, 0, 32 ) : '';
	}

	/**
	 * Loads cached summaries for the given chunks in a single query.
	 *
	 * Returns null when the cache is disabled or bypassed, in which case
	 * neither reads nor writes should happen. Sites overriding summary
	 * generation through the fe_search_ai_chunk_summary or
	 * fe_search_ai_summary_chat_result filters are bypassed automatically
	 * because their output may not be a pure function of the chunk text.
	 *
	 * @since 1.5.2
	 * @param array    $chunks_with_meta Chunk items.
	 * @param \WP_Post $post            The post.
	 * @param string   $lang_code        Language code.
	 * @return array<string,string>|null Map of cache key to summary, or null when disabled.
	 */
	private function load_summary_cache( $chunks_with_meta, $post, $lang_code ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$enabled = apply_filters( 'fe_search_ai_summary_cache_enabled', true );
		if ( ! $enabled ) {
			return null;
		}
		if ( has_filter( 'fe_search_ai_chunk_summary' ) || has_filter( 'fe_search_ai_summary_chat_result' ) ) {
			return null;
		}

		$keys = [];
		foreach ( $chunks_with_meta as $chunk_item ) {
			$key = $this->get_summary_cache_key( $chunk_item, $post, $lang_code );
			if ( '' !== $key ) {
				$keys[] = $key;
			}
		}
		$keys = array_values( array_unique( $keys ) );
		if ( empty( $keys ) ) {
			return [];
		}

		global $wpdb;
		$cache_table  = $wpdb->prefix . 'fe_search_ai_summary_cache';
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// Table name is interpolated but controlled internally; the IN-clause placeholders are generated dynamically and prepared.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cache_key, summary_text FROM `{$cache_table}` WHERE cache_key IN ( {$placeholders} )",
				$keys
			),
			ARRAY_A
		);
		// phpcs:enable

		$map = [];
		foreach ( (array) $rows as $row ) {
			if ( isset( $row['cache_key'], $row['summary_text'] ) && '' !== (string) $row['summary_text'] ) {
				$map[ (string) $row['cache_key'] ] = (string) $row['summary_text'];
			}
		}
		return $map;
	}

	/**
	 * Stores a generated summary in the persistent cache.
	 *
	 * @since 1.5.2
	 * @param string $cache_key Cache key.
	 * @param string $summary   Generated summary.
	 * @return void
	 */
	private function store_summary_cache( $cache_key, $summary ) {
		global $wpdb;
		$cache_table = $wpdb->prefix . 'fe_search_ai_summary_cache';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// Direct write required for custom table. Table name is controlled internally.
		$wpdb->replace(
			$cache_table,
			[
				'cache_key'    => $cache_key,
				'summary_text' => $summary,
				'created_at'   => current_time( 'mysql' ),
			]
		);
	}

	/**
	 * Generates a normalized summary for a single chunk.
	 *
	 * @since 1.1.0
	 *
	 * @param array    $chunk_item Chunk item.
	 * @param \WP_Post $post      The post.
	 * @param string   $lang_code Language code.
	 * @return string|WP_Error
	 */
	private function generate_summary_for_chunk( $chunk_item, $post, $lang_code ) {
		$raw_chunk = isset( $chunk_item['content_chunk'] ) ? (string) $chunk_item['content_chunk'] : '';
		if ( '' === trim( $raw_chunk ) ) {
			return '';
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$override = apply_filters( 'fe_search_ai_chunk_summary', null, $chunk_item, $post, $lang_code );
		if ( null !== $override ) {
			return is_string( $override ) ? $override : '';
		}
		$context = $this->build_summary_prompt_context( $chunk_item, $post, $lang_code );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$context = apply_filters( 'fe_search_ai_chunk_summary_prompt_context', $context, $chunk_item, $post, $lang_code );
		$prompt  = $this->build_default_summary_prompt( $context, $lang_code );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$prompt = apply_filters( 'fe_search_ai_chunk_summary_generation_prompt', $prompt, $context, $chunk_item, $post, $lang_code );
		$result = $this->request_chat_completion_for_summary( $prompt );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$summary = trim( (string) $result );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$summary = apply_filters( 'fe_search_ai_chunk_summary_output_postprocess', $summary, $chunk_item, $post, $lang_code );
		return trim( (string) $summary );
	}

	/**
	 * Builds summary prompt context from a chunk.
	 *
	 * @since 1.1.0
	 * @param array    $chunk_item Chunk item.
	 * @param \WP_Post $post      The post.
	 * @param string   $lang_code Language code.
	 * @return array{attr:string, content:string}
	 */
	private function build_summary_prompt_context( $chunk_item, $post, $lang_code ) {
		unset( $lang_code );

		$raw_chunk = isset( $chunk_item['content_chunk'] ) ? (string) $chunk_item['content_chunk'] : '';
		$lines     = preg_split( '/\r\n|\r|\n/u', $raw_chunk );
		$attr      = [];
		$content   = [];
		$in_body   = false;
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			if ( 'Content:' === $line ) {
				$in_body = true;
				continue;
			}
			if ( ! $in_body && preg_match( '/^(ID|Title|URL|Date|Metadata):\s*(.*)$/u', $line, $m ) ) {
				$key    = strtolower( (string) $m[1] );
				$value  = (string) $m[2];
				$attr[] = sprintf( 'ATTR: %s=%s', $key, $value );
				continue;
			}
			if ( $in_body ) {
				$content[] = $line;
			}
		}
		if ( empty( $attr ) ) {
			$attr[] = 'ATTR: post_id=' . ( isset( $chunk_item['post_id'] ) ? (string) $chunk_item['post_id'] : (string) $post->ID );
			$attr[] = 'ATTR: title=' . ( isset( $chunk_item['title'] ) ? (string) $chunk_item['title'] : (string) $post->post_title );
			$attr[] = 'ATTR: permalink=' . ( isset( $chunk_item['permalink'] ) ? (string) $chunk_item['permalink'] : (string) get_permalink( $post ) );
		}
		return [
			'attr'    => implode( "\n", $attr ),
			'content' => implode( "\n", $content ),
		];
	}

	/**
	 * Builds the default summary prompt.
	 *
	 * @since 1.1.0
	 * @param array  $context  Prompt context.
	 * @param string $lang_code Language code.
	 * @return string
	 */
	private function build_default_summary_prompt( $context, $lang_code ) {
		$attr          = isset( $context['attr'] ) ? (string) $context['attr'] : '';
		$content       = isset( $context['content'] ) ? (string) $context['content'] : '';
		$language_line = '';
		if ( '' !== $lang_code ) {
			$language_line = "- Output language: Use the same language as the input. If unclear, use {$lang_code}.";
		}
		return "You are a text normalizer for semantic search embeddings.\n"
			. "Your task is to create a compact, factual, structured summary for embedding.\n\n"
			. "Rules:\n"
			. "- Do NOT guess or infer missing facts.\n"
			. "- If a value is not present in ATTR or CONTENT, write '不明'.\n"
			. "- Avoid marketing language and opinions.\n"
			. "- Keep sentences short. Prefer bullet-like lines.\n"
			. "- Always output the required fields in the exact order.\n"
			. ( $language_line ? "{$language_line}\n" : '' )
			. "\nINPUT ATTRIBUTES:\n{$attr}\n\n"
			. "INPUT CONTENT:\n{$content}\n\n"
			. "OUTPUT FORMAT (exact labels):\n"
			. "Title: ...\n"
			. "Main topic: ...\n"
			. "Key facts:\n- ...\n- ...\n"
			. "Entities: ...\n"
			. "Audience/Target: ...\n"
			. "Constraints/Requirements: ...\n"
			. "Categories/Tags: ...\n"
			. "Keywords: kw1, kw2, ...\n"
			. "Summary: ...\n";
	}

	/**
	 * Requests a chat completion for summary generation.
	 *
	 * @since 1.1.0
	 * @param string $prompt Prompt.
	 * @return string|WP_Error
	 */
	private function request_chat_completion_for_summary( $prompt ) {
		$provider = isset( $this->options['provider']['chat'] ) ? (string) $this->options['provider']['chat'] : 'openai';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$override = apply_filters( 'fe_search_ai_summary_chat_result', null, $prompt, $provider );
		if ( null !== $override ) {
			return is_string( $override ) ? $override : '';
		}
		switch ( $provider ) {
			case 'google':
				return $this->request_summary_via_gemini( $prompt );
			case 'anthropic':
				return $this->request_summary_via_claude( $prompt );
			case 'openai':
			default:
				return $this->request_summary_via_openai( $prompt );
		}
	}

	/**
	 * Requests a summary from OpenAI.
	 *
	 * @since 1.1.0
	 * @param string $prompt Prompt.
	 * @return string|WP_Error
	 */
	private function request_summary_via_openai( $prompt ) {
		$encrypted_key = $this->options['provider']['openai_key'] ?? '';
		$api_key       = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'api_key_missing', __( 'The OpenAI API key is not configured.', 'fe-search-ai' ) );
		}
		$model = 'gpt-6-luna';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$model = (string) apply_filters( 'fe_search_ai_summary_model', $model, 'openai' );
		$body  = [
			'model'    => $model,
			'messages' => [
				[ 'role' => 'system', 'content' => 'You are a helpful assistant.' ],
				[ 'role' => 'user', 'content' => $prompt ],
			],
		];

		$reasoning_effort = \FESearchAI\Ajax\FE_Search_AI_Chat_Handler::resolve_openai_reasoning_effort( $model, 'summary', 'openai' );
		if ( '' !== $reasoning_effort ) {
			$body['reasoning_effort'] = $reasoning_effort;
		}

		// Reasoning models reject sampling parameters unless reasoning_effort
		// is "none", so only send temperature when the model supports it.
		if ( \FESearchAI\Ajax\FE_Search_AI_Chat_Handler::openai_supports_sampling_params( $model ) || 'none' === $reasoning_effort ) {
			$body['temperature'] = 0.1;
		}

		$response = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			[
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$upstream_message = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
			return new WP_Error(
				'api_error',
				__( 'API Error', 'fe-search-ai' ),
				[
					'http_status'      => $code,
					'upstream_message' => $upstream_message,
				]
			);
		}
		$text = $data['choices'][0]['message']['content'] ?? '';
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Requests a summary from Gemini.
	 *
	 * @since 1.1.0
	 * @param string $prompt Prompt.
	 * @return string|WP_Error
	 */
	private function request_summary_via_gemini( $prompt ) {
		$encrypted_key = $this->options['provider']['google_key'] ?? '';
		$api_key       = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'api_key_missing', __( 'The Google Cloud API key is not configured.', 'fe-search-ai' ) );
		}
		$model = 'gemini-3.5-flash-lite';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$model = (string) apply_filters( 'fe_search_ai_summary_model', $model, 'google' );
		$url   = sprintf(
			'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
			rawurlencode( $model ),
			rawurlencode( $api_key )
		);
		$body  = [
			'contents' => [
				[ 'role' => 'user', 'parts' => [ [ 'text' => $prompt ] ] ],
			],
		];
		if ( \FESearchAI\Ajax\FE_Search_AI_Chat_Handler::gemini_supports_sampling_params( $model ) ) {
			$body['generationConfig'] = [ 'temperature' => 0.1 ];
		}
		$response = wp_remote_post(
			$url,
			[ 'headers' => [ 'Content-Type' => 'application/json' ], 'body' => wp_json_encode( $body ), 'timeout' => 60 ]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$upstream_message = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
			return new WP_Error(
				'api_error',
				__( 'API Error', 'fe-search-ai' ),
				[
					'http_status'      => $code,
					'upstream_message' => $upstream_message,
				]
			);
		}
		$text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Requests a summary from Claude.
	 *
	 * @since 1.1.0
	 * @param string $prompt Prompt.
	 * @return string|WP_Error
	 */
	private function request_summary_via_claude( $prompt ) {
		$encrypted_key = $this->options['provider']['anthropic_key'] ?? '';
		$api_key       = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'api_key_missing', __( 'The Anthropic API key is not configured.', 'fe-search-ai' ) );
		}
		$model = 'claude-haiku-5-5';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$model = (string) apply_filters( 'fe_search_ai_summary_model', $model, 'anthropic' );
		$body  = [
			'model'      => $model,
			'max_tokens' => 1024,
			'messages'   => [ [ 'role' => 'user', 'content' => $prompt ] ],
		];
		if ( \FESearchAI\Ajax\FE_Search_AI_Chat_Handler::claude_supports_sampling_params( $model ) ) {
			$body['temperature'] = 0.1;
		}
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'headers' => [
					'Content-Type'      => 'application/json',
					'x-api-key'         => $api_key,
					'anthropic-version' => '2023-06-01',
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$upstream_message = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
			return new WP_Error(
				'api_error',
				__( 'API Error', 'fe-search-ai' ),
				[
					'http_status'      => $code,
					'upstream_message' => $upstream_message,
				]
			);
		}
		$blocks = $data['content'] ?? [];
		if ( is_array( $blocks ) && ! empty( $blocks[0]['text'] ) ) {
			return (string) $blocks[0]['text'];
		}
		return '';
	}

	/**
	 * Retrieves similar chunks from Qdrant using the user's question.
	 *
	 * Uses the selected embedding provider to embed the question, performs
	 * a vector search against the configured Qdrant collection, and returns
	 * an array compatible with the keyword-based find_similar_chunks method.
	 *
	 * @param string   $question      The end user's question text.
	 * @param array    $qdrant_config Qdrant configuration from Pro settings.
	 * @param int|null $limit_override Optional search limit override.
	 * @return array An array of the most relevant text chunks and their permalinks.
	 */
	private function find_similar_chunks_via_qdrant( $question, $qdrant_config, $limit_override = null ) {
		// Get sequence ID from global context
		$sequence_id = '';
		if ( isset( $GLOBALS['fe_search_ai_current_sequence_id'] ) ) {
			$sequence_id = $GLOBALS['fe_search_ai_current_sequence_id'];
		}

		$endpoint   = isset( $qdrant_config['endpoint'] ) ? rtrim( $qdrant_config['endpoint'], '/' ) : '';
		$collection = $qdrant_config['collection'] ?? '';
		$api_key    = isset( $qdrant_config['api_key'] ) && ! empty( $qdrant_config['api_key'] )
			? \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $qdrant_config['api_key'] )
			: '';

		if ( empty( $endpoint ) || empty( $collection ) || empty( $api_key ) ) {
			return new WP_Error( 'qdrant_error', 'Qdrant configuration is missing.' );
		}

		// Log embedding generation start
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Starting embedding generation for Qdrant search',
			[],
			$sequence_id
		);

		$embedding_response = $this->get_embeddings_via_selected_provider( [ $question ], $sequence_id );
		if ( is_wp_error( $embedding_response ) || empty( $embedding_response['data'][0]['embedding'] ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
				'ERROR',
				'Embedding generation failed for Qdrant search',
				[
					'error' => is_wp_error( $embedding_response ) ? $embedding_response->get_error_message() : 'No embedding data',
				],
				$sequence_id
			);
			return new WP_Error( 'qdrant_error', 'Embedding generation failed.' );
		}

		$vector = $embedding_response['data'][0]['embedding'];

		// Log embedding generation completion
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Embedding generation completed, starting Qdrant search',
			[
				'vector_dimension' => count( $vector ),
			],
			$sequence_id
		);

		$default_limit = 50;
		$settings      = get_option( 'fe_search_ai_settings', [] );
		$rerank        = isset( $settings['rerank'] ) && is_array( $settings['rerank'] ) ? $settings['rerank'] : [];
		if ( isset( $rerank['initial_k'] ) ) {
			$default_limit = (int) $rerank['initial_k'];
		}
		if ( null !== $limit_override ) {
			$limit = (int) $limit_override;
		} else {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$limit = (int) apply_filters( 'fe_search_ai_qdrant_search_limit', $default_limit, $question );
		}
		if ( $limit <= 0 ) {
			$limit = $default_limit;
		}

		$body = [
			'vector'       => $vector,
			'limit'        => $limit,
			'with_payload' => true,
			'with_vector'  => false,
		];

		$url = $endpoint . '/collections/' . rawurlencode( $collection ) . '/points/search';

		$response = wp_remote_request(
			$url,
			[
				'method'  => 'POST',
				'headers' => [
					'Content-Type' => 'application/json',
					'api-key'      => $api_key,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 20,
			]
		);

		if ( is_wp_error( $response ) ) {
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant search request failed.',
				[
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
				]
			);
			return new WP_Error( 'qdrant_error', $response->get_error_message() );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			$body_text = wp_remote_retrieve_body( $response );
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Qdrant search returned non-2xx status.',
				[
					'http_status'          => $status_code,
					'response_body_length' => mb_strlen( $body_text ),
					'error_summary'        => mb_substr( $body_text, 0, 300 ),
				]
			);
			return new WP_Error( 'qdrant_error', 'Qdrant returned non-2xx status.' );
		}

		$body_text = wp_remote_retrieve_body( $response );
		$data      = json_decode( $body_text, true );
		if ( ! is_array( $data ) || ! isset( $data['result'] ) || ! is_array( $data['result'] ) ) {
			return new WP_Error( 'qdrant_error', 'Qdrant response is invalid.' );
		}

		$results     = [];
		$qdrant_rank = 0;
		foreach ( $data['result'] as $point ) {
			if ( empty( $point['payload'] ) || ! is_array( $point['payload'] ) ) {
				continue;
			}
			$payload         = $point['payload'];
			$content_snippet = isset( $payload['content_snippet'] ) ? (string) $payload['content_snippet'] : '';
			$permalink       = isset( $payload['permalink'] ) ? (string) $payload['permalink'] : '';
			$post_id         = isset( $payload['post_id'] ) ? (int) $payload['post_id'] : 0;
			$title           = isset( $payload['title'] ) ? (string) $payload['title'] : '';

			if ( '' === $content_snippet || '' === $permalink ) {
				continue;
			}

			// If we don't have post_id or title from payload, try to extract them
			if ( 0 === $post_id ) {
				$url_parts = wp_parse_url( $permalink );
				if ( isset( $url_parts['path'] ) ) {
					$path_parts = explode( '/', trim( $url_parts['path'], '/' ) );
					$last_part  = end( $path_parts );
					if ( is_numeric( $last_part ) ) {
						$post_id = (int) $last_part;
					}
				}
			}

			if ( empty( $title ) && $post_id > 0 ) {
				$post = get_post( $post_id );
				if ( $post ) {
					$title = $post->post_title;
				}
			}

			++$qdrant_rank;
			$qdrant_score = isset( $point['score'] ) ? (float) $point['score'] : 0.0;
			$results[]    = [
				'content_chunk' => $content_snippet,
				'summary_text'  => isset( $payload['summary'] ) ? (string) $payload['summary'] : '',
				'permalink'     => $permalink,
				'post_id'       => $post_id,
				'title'         => $title ? $title : 'Untitled',
				'source'        => 'qdrant',
				'score'         => $qdrant_score,
				'qdrant_score'  => $qdrant_score,
				'qdrant_rank'   => $qdrant_rank,
			];
		}

		$results = $this->filter_chunks_by_post_visibility( $results );

		// Log Qdrant search completion
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Qdrant search completed',
			[
				'hits'              => count( $results ),
				'sample_permalinks' => array_slice(
					array_column( $results, 'permalink' ),
					0,
					3
				),
			],
			$sequence_id
		);

		return $results;
	}

	/**
	 * Performs a fast, keyword-based recall of relevant content chunks.
	 *
	 * Extracts keywords from the end user's question, looks up matching
	 * chunks in a regular relational database (without using a vector DB),
	 * and returns up to 500 of the most relevant chunks. The result is
	 * intended to be passed as context to an LLM so that you can obtain
	 * practical-quality answers without incurring heavy vector search
	 * costs or timeouts.
	 *
	 * @param string $question The end user's question text.
	 * @return array An array of the most relevant text chunks and their permalinks.
	 */
	public function find_similar_chunks( $question ) {
		// Get sequence ID from logger if available (passed via global or static context)
		$sequence_id = '';
		if ( isset( $GLOBALS['fe_search_ai_current_sequence_id'] ) ) {
			$sequence_id = $GLOBALS['fe_search_ai_current_sequence_id'];
		}

		// When Qdrant is enabled, prefer vector search via Qdrant.
		$settings      = get_option( 'fe_search_ai_settings', [] );
		$vector_config = isset( $settings['vector'] ) && is_array( $settings['vector'] ) ? $settings['vector'] : [];
		$qdrant_config = isset( $vector_config['qdrant'] ) && is_array( $vector_config['qdrant'] ) ? $vector_config['qdrant'] : [];
		$vector_store  = $vector_config['store'] ?? 'mariadb';
		$stores        = isset( $vector_config['stores'] ) && is_array( $vector_config['stores'] ) ? $vector_config['stores'] : [];
		$qdrant_store  = isset( $stores['qdrant'] ) ? ! empty( $stores['qdrant'] ) : ( 'qdrant' === $vector_store );

		$qdrant_enabled = (
			$qdrant_store &&
			! empty( $qdrant_config['endpoint'] ) &&
			! empty( $qdrant_config['api_key'] ) &&
			! empty( $qdrant_config['collection'] )
		);

		$hybrid_search = ! empty( $vector_config['hybrid_search'] );
		if ( $hybrid_search && $qdrant_enabled ) {
			$hybrid_candidate_limit = $this->get_hybrid_candidate_limit( $settings, $question );
			$qdrant_results         = $this->find_similar_chunks_via_qdrant( $question, $qdrant_config, $hybrid_candidate_limit );
			$keyword_results        = $this->find_similar_chunks_via_keyword_index( $question, $sequence_id, $hybrid_candidate_limit );
			if ( ! is_wp_error( $qdrant_results ) && ! empty( $qdrant_results ) ) {
				return $this->merge_hybrid_search_results( $qdrant_results, $keyword_results, $question, $sequence_id );
			}
			// If Qdrant search fails or returns empty results, fall back to keyword search results.
			if ( ! is_wp_error( $keyword_results ) ) {
				return $keyword_results;
			}
		}

		if ( $qdrant_enabled ) {
			$results = $this->find_similar_chunks_via_qdrant( $question, $qdrant_config );
			if ( ! is_wp_error( $results ) ) {
				return $results;
			}
		}

		return $this->find_similar_chunks_via_keyword_index( $question, $sequence_id );
	}

	/**
	 * Retrieves similar chunks from the local keyword index using BM25 ranking.
	 *
	 * @param string   $question    The end user's question text.
	 * @param string   $sequence_id Optional log sequence ID.
	 * @param int|null $max_chunks_override Optional result limit override.
	 * @param int|null $post_id     Optional post ID to restrict matching chunks to a single post.
	 * @return array An array of the most relevant text chunks and their permalinks.
	 */
	private function find_similar_chunks_via_keyword_index( $question, $sequence_id = '', $max_chunks_override = null, $post_id = null ) {
		global $wpdb;
		$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
		$index_table   = $wpdb->prefix . 'fe_search_ai_keyword_index';

		$keywords = array_unique( $this->tokenize_text( $question ) );
		if ( empty( $keywords ) ) {
			return [];
		}

		$valid_keywords = array_values(
			array_filter(
				$keywords,
				function ( $kw ) {
					return mb_strlen( (string) $kw ) > 1;
				}
			)
		);

		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'DEBUG',
			'Keyword extraction from user question.',
			[
				'initial_keywords' => count( $keywords ),
				'valid_keywords'   => count( $valid_keywords ),
				'keywords_hash'    => md5( wp_json_encode( array_values( $valid_keywords ) ) ),
			],
			$sequence_id
		);

		if ( empty( $valid_keywords ) ) {
			return [];
		}

		/**
		 * Filters the maximum number of chunks returned for use as LLM context.
		 *
		 * @param int    $max_chunks Default maximum number of chunks.
		 * @param string $question   The end user's question text.
		 */
		if ( null !== $max_chunks_override ) {
			$max_chunks = (int) $max_chunks_override;
		} else {
			$settings           = get_option( 'fe_search_ai_settings', [] );
			$rerank             = isset( $settings['rerank'] ) && is_array( $settings['rerank'] ) ? $settings['rerank'] : [];
			$default_max_chunks = isset( $rerank['keyword_initial_k'] ) ? (int) $rerank['keyword_initial_k'] : 100;
			if ( $default_max_chunks <= 0 ) {
				$default_max_chunks = 100;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$max_chunks = (int) apply_filters( 'fe_search_ai_max_chunks_for_llm', $default_max_chunks, $question );
		}
		if ( $max_chunks <= 0 ) {
			$max_chunks = 100;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$candidate_limit = (int) apply_filters( 'fe_search_ai_bm25_candidate_limit', max( 500, $max_chunks * 20 ), $question );
		if ( $candidate_limit <= 0 ) {
			$candidate_limit = max( 500, $max_chunks * 20 );
		}

		$keyword_placeholders = implode( ', ', array_fill( 0, count( $valid_keywords ), '%s' ) );
		$post_id_clause       = '';
		$matched_row_params   = $valid_keywords;
		if ( null !== $post_id ) {
			$post_id_clause       = ' AND v.`post_id` = %d';
			$matched_row_params[] = (int) $post_id;
		}
		$matched_row_params[] = $candidate_limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table names are interpolated but controlled internally, keywords, post ID and limit are prepared.
		$matched_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.`keyword`, i.`vector_id`, i.`term_frequency`, v.`keyword_token_count` FROM `{$index_table}` i INNER JOIN `{$vectors_table}` v ON v.`id` = i.`vector_id` WHERE i.`keyword` IN ( {$keyword_placeholders} ){$post_id_clause} LIMIT %d",
				$matched_row_params
			),
			ARRAY_A
		);

		if ( empty( $matched_rows ) ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name is interpolated but controlled internally.
		$total_documents = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$vectors_table}`" );
		if ( $total_documents <= 0 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name is interpolated but controlled internally.
		$average_document_length = (float) $wpdb->get_var( "SELECT AVG(NULLIF(`keyword_token_count`, 0)) FROM `{$vectors_table}`" );
		if ( $average_document_length <= 0 ) {
			$average_document_length = 1.0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name is interpolated but controlled internally, keywords are prepared.
		$document_frequency_rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT `keyword`, COUNT(DISTINCT `vector_id`) AS document_frequency FROM `{$index_table}` WHERE `keyword` IN ( {$keyword_placeholders} ) GROUP BY `keyword`",
				$valid_keywords
			),
			ARRAY_A
		);
		$document_frequencies = [];
		foreach ( $document_frequency_rows as $row ) {
			$document_frequencies[ (string) $row['keyword'] ] = max( 1, (int) $row['document_frequency'] );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$k1 = (float) apply_filters( 'fe_search_ai_bm25_k1', 1.2, $question );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$b = (float) apply_filters( 'fe_search_ai_bm25_b', 0.75, $question );
		if ( $k1 <= 0 ) {
			$k1 = 1.2;
		}
		if ( $b < 0 || $b > 1 ) {
			$b = 0.75;
		}

		$vector_scores = [];
		foreach ( $matched_rows as $row ) {
			$keyword            = (string) $row['keyword'];
			$vector_id          = (int) $row['vector_id'];
			$term_frequency     = max( 1, (int) $row['term_frequency'] );
			$document_length    = max( 1.0, (float) $row['keyword_token_count'] );
			$document_frequency = $document_frequencies[ $keyword ] ?? 1;
			$idf                = log( 1 + ( ( $total_documents - $document_frequency + 0.5 ) / ( $document_frequency + 0.5 ) ) );
			$denominator        = $term_frequency + ( $k1 * ( 1 - $b + ( $b * ( $document_length / $average_document_length ) ) ) );
			$score              = $denominator > 0 ? $idf * ( ( $term_frequency * ( $k1 + 1 ) ) / $denominator ) : 0;

			if ( ! isset( $vector_scores[ $vector_id ] ) ) {
				$vector_scores[ $vector_id ] = 0.0;
			}
			$vector_scores[ $vector_id ] += $score;
		}

		arsort( $vector_scores, SORT_NUMERIC );
		$vector_scores = array_slice( $vector_scores, 0, $max_chunks, true );
		$vector_ids    = array_map( 'intval', array_keys( $vector_scores ) );

		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'DEBUG',
			'BM25 keyword index search completed.',
			[
				'keywords_searched_count' => count( $valid_keywords ),
				'keywords_hash'           => md5( wp_json_encode( array_values( $valid_keywords ) ) ),
				'candidate_rows'          => count( $matched_rows ),
				'matched_vector_ids'      => count( $vector_ids ),
				'total_documents'         => $total_documents,
				'average_document_length' => $average_document_length,
				'k1'                      => $k1,
				'b'                       => $b,
			],
			$sequence_id
		);

		if ( empty( $vector_ids ) ) {
			return [];
		}

		$vector_placeholders = implode( ', ', array_fill( 0, count( $vector_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table names are interpolated but controlled internally, vector IDs are prepared.
		$chunks_data = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT v.`id`, v.`content_chunk`, v.`summary_text`, v.`post_id` FROM `{$vectors_table}` v WHERE v.`id` IN ( {$vector_placeholders} )",
				$vector_ids
			),
			ARRAY_A
		);

		$chunks_by_id = [];
		foreach ( $chunks_data as $row ) {
			$chunks_by_id[ (int) $row['id'] ] = $row;
		}

		$results   = [];
		$bm25_rank = 0;
		foreach ( $vector_ids as $vector_id ) {
			if ( ! isset( $chunks_by_id[ $vector_id ] ) ) {
				continue;
			}
			$row  = $chunks_by_id[ $vector_id ];
			$post = get_post( $row['post_id'] );
			++$bm25_rank;
			$results[] = [
				'content_chunk' => $row['content_chunk'],
				'summary_text'  => isset( $row['summary_text'] ) ? (string) $row['summary_text'] : '',
				'permalink'     => get_permalink( $row['post_id'] ),
				'post_id'       => $row['post_id'],
				'title'         => $post ? $post->post_title : 'Untitled',
				'source'        => 'keyword',
				'bm25_score'    => $vector_scores[ $vector_id ] ?? 0,
				'bm25_rank'     => $bm25_rank,
			];
		}

		return $this->filter_chunks_by_post_visibility( $results );
	}

	/**
	 * Retrieves the most relevant chunks belonging to a single post.
	 *
	 * Used by the chat page-context feature to guarantee that the page the
	 * visitor is currently viewing is represented in the LLM context. Chunks
	 * are ranked by the same BM25 keyword index as regular retrieval, scoped
	 * to the given post. When no keyword matches, the first chunks of the
	 * post are returned so the page is always represented.
	 *
	 * @since 1.3.0
	 * @param string $question The end user's question text.
	 * @param int    $post_id  The post ID whose chunks should be returned.
	 * @param int    $limit    Maximum number of chunks to return.
	 * @return array An array of chunk rows in the same shape as find_similar_chunks().
	 */
	public function find_chunks_for_post( $question, $post_id, $limit = 3 ) {
		global $wpdb;
		$post_id = (int) $post_id;
		$limit   = max( 1, (int) $limit );
		if ( $post_id <= 0 ) {
			return [];
		}

		$results = $this->find_similar_chunks_via_keyword_index( $question, '', $limit, $post_id );
		if ( ! empty( $results ) ) {
			foreach ( $results as &$chunk ) {
				$chunk['source'] = 'current_page';
			}
			unset( $chunk );
			return $results;
		}

		$vectors_table = $wpdb->prefix . 'fe_search_ai_vectors';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Table name is interpolated but controlled internally, values are prepared.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT `id`, `content_chunk`, `summary_text`, `post_id` FROM `{$vectors_table}` WHERE `post_id` = %d ORDER BY `id` ASC LIMIT %d",
				$post_id,
				$limit
			),
			ARRAY_A
		);

		$results = [];
		$post    = get_post( $post_id );
		foreach ( (array) $rows as $row ) {
			$results[] = [
				'content_chunk' => $row['content_chunk'],
				'summary_text'  => (string) ( $row['summary_text'] ?? '' ),
				'permalink'     => get_permalink( $post_id ),
				'post_id'       => $post_id,
				'title'         => $post ? $post->post_title : 'Untitled',
				'source'        => 'current_page',
			];
		}

		return $this->filter_chunks_by_post_visibility( $results );
	}

	/**
	 * Removes chunks belonging to posts that are not publicly viewable.
	 *
	 * Defense in depth: indexing excludes unpublished and password-protected
	 * posts, but stale rows can linger when a post is protected or unpublished
	 * after indexing. Chunks whose post is missing, not published, or password
	 * protected are dropped before they reach the LLM prompt. Chunks without a
	 * resolvable post ID are dropped as well because their visibility cannot
	 * be verified.
	 *
	 * @since 1.4.1
	 * @param array $chunks Retrieved chunk rows; each may contain a 'post_id' key.
	 * @return array Chunks limited to publicly viewable posts.
	 */
	public function filter_chunks_by_post_visibility( $chunks ) {
		if ( ! is_array( $chunks ) || empty( $chunks ) ) {
			return [];
		}

		$post_ids = [];
		foreach ( $chunks as $chunk ) {
			if ( isset( $chunk['post_id'] ) && (int) $chunk['post_id'] > 0 ) {
				$post_ids[] = (int) $chunk['post_id'];
			}
		}

		if ( empty( $post_ids ) ) {
			return [];
		}

		$post_ids      = array_values( array_unique( $post_ids ) );
		$viewable_ids  = array_map(
			'intval',
			get_posts(
				[
					'post__in'            => $post_ids,
					'post_type'           => 'any',
					'post_status'         => 'publish',
					'has_password'        => false,
					'posts_per_page'      => count( $post_ids ),
					'fields'              => 'ids',
					'ignore_sticky_posts' => true,
				]
			)
		);
		$viewable_keys = array_fill_keys( $viewable_ids, true );

		return array_values(
			array_filter(
				$chunks,
				function ( $chunk ) use ( $viewable_keys ) {
					return isset( $viewable_keys[ (int) ( $chunk['post_id'] ?? 0 ) ] );
				}
			)
		);
	}

	/**
	 * Gets the per-source candidate limit used before hybrid RRF.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $question The end user's question text.
	 * @return int Candidate limit.
	 */
	private function get_hybrid_candidate_limit( $settings, $question ) {
		$rerank = isset( $settings['rerank'] ) && is_array( $settings['rerank'] ) ? $settings['rerank'] : [];
		$limit  = isset( $rerank['hybrid_candidate_limit'] ) ? (int) $rerank['hybrid_candidate_limit'] : 50;
		if ( $limit <= 0 ) {
			$limit = 50;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$limit = (int) apply_filters( 'fe_search_ai_hybrid_candidate_limit', $limit, $question );
		if ( $limit <= 0 ) {
			$limit = 50;
		}

		return $limit;
	}

	/**
	 * Merges vector and keyword search results using Reciprocal Rank Fusion.
	 *
	 * @param array  $qdrant_results  Results returned from Qdrant.
	 * @param array  $keyword_results Results returned from the keyword index.
	 * @param string $question        The end user's question text.
	 * @param string $sequence_id     Optional log sequence ID.
	 * @return array Merged and ranked search results.
	 */
	private function merge_hybrid_search_results( $qdrant_results, $keyword_results, $question, $sequence_id = '' ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$rrf_k = (int) apply_filters( 'fe_search_ai_hybrid_rrf_k', 60, $question );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$max_results = (int) apply_filters( 'fe_search_ai_hybrid_search_limit', 100, $question );
		if ( $rrf_k <= 0 ) {
			$rrf_k = 60;
		}
		if ( $max_results <= 0 ) {
			$max_results = 100;
		}

		$merged = [];
		$lists  = [
			'qdrant'  => is_array( $qdrant_results ) ? $qdrant_results : [],
			'keyword' => is_array( $keyword_results ) ? $keyword_results : [],
		];

		foreach ( $lists as $source => $results ) {
			foreach ( array_values( $results ) as $rank => $chunk ) {
				if ( ! is_array( $chunk ) ) {
					continue;
				}
				$key = $this->get_hybrid_search_result_key( $chunk );
				if ( '' === $key ) {
					continue;
				}
				if ( ! isset( $merged[ $key ] ) ) {
					$merged[ $key ]                    = $chunk;
					$merged[ $key ]['hybrid_score']    = 0.0;
					$merged[ $key ]['hybrid_sources']  = [];
					$merged[ $key ]['hybrid_rankings'] = [];
				}
				$merged[ $key ]['hybrid_score']              += 1 / ( $rrf_k + $rank + 1 );
				$merged[ $key ]['hybrid_sources'][ $source ]  = true;
				$merged[ $key ]['hybrid_rankings'][ $source ] = $rank + 1;
			}
		}

		$results = array_values( $merged );
		usort(
			$results,
			function ( $a, $b ) {
				return ( $b['hybrid_score'] ?? 0 ) <=> ( $a['hybrid_score'] ?? 0 );
			}
		);
		$results = array_slice( $results, 0, $max_results );
		foreach ( $results as $index => $result ) {
			$results[ $index ]['hybrid_rank'] = $index + 1;
		}

		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Hybrid search completed.',
			[
				'qdrant_hits'  => is_array( $qdrant_results ) ? count( $qdrant_results ) : 0,
				'keyword_hits' => is_array( $keyword_results ) ? count( $keyword_results ) : 0,
				'merged_hits'  => count( $results ),
				'rrf_k'        => $rrf_k,
				'max_results'  => $max_results,
			],
			$sequence_id
		);

		return $results;
	}

	/**
	 * Builds a stable deduplication key for hybrid search results.
	 *
	 * @param array $chunk Search result chunk.
	 * @return string Deduplication key.
	 */
	private function get_hybrid_search_result_key( $chunk ) {
		if ( ! is_array( $chunk ) ) {
			return '';
		}
		$post_id = isset( $chunk['post_id'] ) ? (int) $chunk['post_id'] : 0;
		$url     = isset( $chunk['permalink'] ) ? (string) $chunk['permalink'] : '';
		$content = isset( $chunk['content_chunk'] ) ? (string) $chunk['content_chunk'] : '';
		return md5( $post_id . '|' . $url . '|' . $content );
	}

	/**
	 * Creates text chunks from a post object, combining metadata into prose.
	 *
	 * @param \WP_Post $post The post object to process.
	 * @return array An array of text chunks.
	 */
	public function create_chunks_from_post( $post ) {
		$sync_root  = $this->options['sync'] ?? [];
		$targets    = isset( $sync_root['targets'] ) && is_array( $sync_root['targets'] ) ? $sync_root['targets'] : [];
		$pt_options = $targets[ $post->post_type ] ?? [];
		if ( ! is_array( $pt_options ) ) {
			$pt_options = [];
		}

		$pt_options['include_title']   = (bool) ( $pt_options['snippet_include_title'] ?? $pt_options['include_title'] ?? false );
		$pt_options['include_content'] = (bool) ( $pt_options['snippet_include_content'] ?? $pt_options['include_content'] ?? false );
		$pt_options['include_date']    = (bool) ( $pt_options['snippet_include_date'] ?? $pt_options['include_date'] ?? false );
		$pt_options['include_author']  = (bool) ( $pt_options['snippet_include_author'] ?? $pt_options['include_author'] ?? false );

		// If there is no explicit config for this post type yet (e.g. after schema change),
		// fall back to sensible defaults so that content is actually indexed.
		if ( empty( $pt_options ) ) {
			$pt_options = [
				'include_title'      => true,
				'include_content'    => true,
				'include_date'       => true,
				'include_author'     => true,
				'snippet_taxonomies' => [],
			];
		}

		$meta_parts = [];
		$body_text  = '';

		// Build metadata in compact format
		$meta_parts[] = sprintf( 'ID: %d', $post->ID );
		if ( ! empty( $pt_options['include_title'] ) ) {
			$meta_parts[] = sprintf( 'Title: %s', $post->post_title );
		}
		$meta_parts[] = sprintf( 'URL: %s', get_permalink( $post ) );

		if ( ! empty( $pt_options['include_date'] ) ) {
			$meta_parts[] = sprintf( 'Date: %s', gmdate( 'Y-m-d', strtotime( $post->post_date ) ) );
		}
		if ( ! empty( $pt_options['include_author'] ) ) {
			$user = get_user_by( 'ID', $post->post_author );
			if ( $user instanceof \WP_User ) {
				$nickname   = (string) get_the_author_meta( 'nickname', $post->post_author );
				$user_email = (string) $user->user_email;
				$user_login = (string) $user->user_login;

				// If nickname is effectively just an email address or the raw user login/ID,
				// we treat it as non-user-friendly and do NOT include author information
				// in the chunk to avoid exposing personal data.
				$looks_like_email = (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/u', $nickname );
				if (
					! empty( $nickname ) &&
					! $looks_like_email &&
					$nickname !== $user_email &&
					$nickname !== $user_login
				) {
					$meta_parts[] = sprintf( 'Author: %s', $nickname );
				}
			}
		}

		if ( ! empty( $pt_options['snippet_taxonomies'] ) ) {
			$metadata_items = [];
			foreach ( $pt_options['snippet_taxonomies'] as $tax_slug => $tax_config ) {
				if ( empty( $tax_config['enabled'] ) ) {
					continue;
				}

				$terms = get_the_terms( $post->ID, $tax_slug );
				if ( is_wp_error( $terms ) || empty( $terms ) ) {
					continue;
				}

				$taxonomy = get_taxonomy( $tax_slug );
				if ( ! $taxonomy ) {
					continue;
				}

				// Filter terms based on behavior and term_ids
				$behavior = $tax_config['behavior'] ?? 'include_terms';
				$term_ids = ! empty( $tax_config['term_ids'] ) ? array_map( 'intval', explode( ',', $tax_config['term_ids'] ) ) : [];

				if ( 'include_terms' === $behavior && ! empty( $term_ids ) ) {
					$terms = array_filter(
						$terms,
						function ( $term ) use ( $term_ids ) {
							return in_array( $term->term_id, $term_ids, true );
						}
					);
				} elseif ( 'exclude_terms' === $behavior && ! empty( $term_ids ) ) {
					$terms = array_filter(
						$terms,
						function ( $term ) use ( $term_ids ) {
							return ! in_array( $term->term_id, $term_ids, true );
						}
					);
				}

				if ( empty( $terms ) ) {
					continue;
				}

				$label      = $taxonomy->label;
				$term_names = wp_list_pluck( $terms, 'name' );
				foreach ( $term_names as $term_name ) {
					$metadata_items[] = sprintf( '[%s:%s]', $label, $term_name );
				}
			}
			if ( ! empty( $metadata_items ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				// Hook name is properly prefixed with fe_search_ai_.
				$metadata_items = apply_filters( 'fe_search_ai_taxonomy_items', $metadata_items, $post, $pt_options );
				$meta_parts[]   = 'Metadata: ' . implode( '', $metadata_items );
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$meta_parts = apply_filters( 'fe_search_ai_post_metadata_parts', $meta_parts, $post, $pt_options );

		// Add the main content.
		if ( ! empty( $pt_options['include_content'] ) ) {
			$content   = strip_shortcodes( $post->post_content );
			$content   = wp_strip_all_tags( $content );
			$body_text = $content;
		}

		if ( empty( $meta_parts ) && '' === trim( (string) $body_text ) ) {
			return [];
		}

		// Join metadata into a single block of text.
		$meta_text = implode( "\n", $meta_parts );

		/**
		 * A filter hook for customizing the chunk size used when splitting text.
		 * Hook name: fe_search_ai_chunk_size
		 *
		 * The chunk size controls how much context each piece carries when
		 * creating text chunks for embeddings and keyword indexing.
		 *
		 * @param int      $chunk_size Default chunk size in characters.
		 * @param \WP_Post $post       The post being processed.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$chunk_size = (int) apply_filters( 'fe_search_ai_chunk_size', 1000, $post );
		$chunks     = [];
		$meta_text  = trim( (string) $meta_text );
		$body_text  = trim( (string) $body_text );

		// If there is no body, create a single chunk from metadata only.
		if ( '' === $body_text ) {
			$single = $meta_text;
			if ( '' !== $single ) {
				$chunks[] = $single;
			}
		} else {
			// Determine how many characters are available for the body part in each chunk.
			$available_for_body = $chunk_size;
			if ( '' !== $meta_text ) {
				$available_for_body = $chunk_size - mb_strlen( $meta_text ) - 1; // 1 for the newline between meta and body.
			}
			if ( $available_for_body <= 0 ) {
				$available_for_body = 1;
			}

			if ( mb_strlen( $body_text ) <= $available_for_body ) {
				// Everything fits into a single chunk.
				if ( '' !== $meta_text ) {
					$chunks[] = trim( $meta_text . "\n\nContent:\n" . $body_text );
				} else {
					$chunks[] = "Content:\n" . trim( $body_text );
				}
			} else {
				// Split the body into sentence-based chunks, each limited by available_for_body.
				$sentences    = preg_split( '/(?<=[。．！？\n])\s*/u', $body_text, -1, PREG_SPLIT_NO_EMPTY );
				$current_body = '';
				foreach ( $sentences as $sentence ) {
					if ( mb_strlen( $current_body . $sentence ) > $available_for_body ) {
						// Flush the current body chunk.
						if ( '' !== $meta_text ) {
							$chunks[] = trim( $meta_text . "\n\nContent:\n" . $current_body );
						} else {
							$chunks[] = "Content:\n" . trim( $current_body );
						}
						$current_body = $sentence;
					} else {
						$current_body .= $sentence;
					}
				}
				if ( '' !== $current_body ) {
					if ( '' !== $meta_text ) {
						$chunks[] = trim( $meta_text . "\n\nContent:\n" . $current_body );
					} else {
						$chunks[] = "Content:\n" . trim( $current_body );
					}
				}
			}
		}

		$permalink        = get_permalink( $post );
		$chunks_with_meta = [];
		foreach ( $chunks as $chunk_content ) {
			// Add the chunk content and its metadata to the list.
			$chunks_with_meta[] = [
				'content_chunk' => $chunk_content,
				'permalink'     => $permalink,
				'post_id'       => $post->ID,
				'title'         => $post->post_title,
			];
		}

		return $chunks_with_meta;
	}

	/**
	 * Normalizes a custom field value into a flat, human-readable string.
	 *
	 * Attempts to unserialize string values, flattens arrays/objects recursively
	 * into a comma-separated list, and converts scalar/boolean values to strings.
	 * This is used when embedding custom field values into text chunks so that
	 * LLMs can consume them consistently (e.g. "place=tokyo").
	 *
	 * @param mixed $value Raw meta value retrieved from get_post_meta().
	 * @return string Normalized string representation of the value.
	 */
	private function normalize_custom_field_value( $value ) {
		if ( is_string( $value ) ) {
			$value = maybe_unserialize( $value );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			$flat = [];
			foreach ( (array) $value as $sub_value ) {
				$sub_normalized = $this->normalize_custom_field_value( $sub_value );
				if ( '' !== $sub_normalized ) {
					$flat[] = $sub_normalized;
				}
			}
			return implode( ', ', $flat );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * Dispatches embedding requests to the selected provider.
	 *
	 * Allows third parties to override the result via a filter hook
	 * before falling back to built-in providers.
	 *
	 * @param array  $texts List of text chunks to embed.
	 * @param string $sequence_id Log sequence ID.
	 * @return array|WP_Error Embedding response or error object.
	 */
	public function get_embeddings_via_selected_provider( $texts, $sequence_id = '' ) {

		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'Embedding process started.',
			[
				'provider'     => $this->options['provider']['embedding'] ?? 'openai',
				'chunks_count' => count( $texts ),
			],
			$sequence_id
		);

		$provider = $this->options['provider']['embedding'] ?? 'openai';

		/**
		 * A filter hook for interposing your own embedding provider processing.
		 * Hook name: fe_search_ai_embedding_result_for_{provider slug}
		 *
		 * @param WP_Error|array|null $result Result. If null, the default processing will be performed.
		 * @param array               $texts  Array of text to vectorize.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$result = apply_filters( "fe_search_ai_embedding_result_for_{$provider}", null, $texts );

		if ( null !== $result ) {
			return $result;
		}

		switch ( $provider ) {
			case 'google':
				return $this->fetch_embeddings_for_gemini( $texts, $sequence_id );
			case 'openai':
			default:
				return $this->fetch_embeddings_for_openai( $texts, $sequence_id );
		}
	}

	/**
	 * Requests embeddings from the OpenAI (or compatible) API.
	 *
	 * Uses the configured API key and endpoint and logs failures
	 * and performance metrics.
	 *
	 * @param array  $texts Text chunks to embed.
	 * @param string $sequence_id Log sequence ID.
	 * @return array|WP_Error API response body or error object.
	 */
	public function fetch_embeddings_for_openai( $texts, $sequence_id = '' ) {
		// Start the timer.
		$start_time = microtime( true );

		$encrypted_key = $this->options['provider']['openai_key'] ?? '';
		$api_key       = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			// Log the error before returning.
			\FESearchAI\Core\FE_Search_AI_Logger::log( 'ERROR', 'OpenAI Embedding API call skipped: API Key is not set.' );
			return new \WP_Error( 'api_key_missing', __( 'The OpenAI API key is not configured.', 'fe-search-ai' ) );
		}

		$api_url = 'https://api.openai.com/v1/embeddings';
		if ( $this->is_license_active ) {
			$provider_root     = isset( $this->options['provider'] ) && is_array( $this->options['provider'] ) ? $this->options['provider'] : [];
			$openai_compatible = isset( $provider_root['openai_compatible'] ) && is_array( $provider_root['openai_compatible'] ) ? $provider_root['openai_compatible'] : [];
			$embedding_conf    = isset( $openai_compatible['embedding'] ) && is_array( $openai_compatible['embedding'] ) ? $openai_compatible['embedding'] : [];
			$custom_endpoint   = $embedding_conf['endpoint'] ?? '';
			if ( ! empty( $custom_endpoint ) ) {
				$api_url = $custom_endpoint;
			}
		}

		$body = [
			'model' => 'text-embedding-3-small',
			'input' => $texts,
		];

		$response = wp_remote_post(
			$api_url,
			[
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			]
		);

		// Calculate the duration in milliseconds.
		$duration = round( ( microtime( true ) - $start_time ) * 1000 );

		if ( is_wp_error( $response ) ) {
			// Log the connection failure.
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'OpenAI Embedding API call failed.',
				[
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
					'duration_ms'   => $duration,
				]
			);
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $response_code ) {
			$error_message = isset( $response_body['error']['message'] )
				? $response_body['error']['message']
				: __( 'Unknown API Error', 'fe-search-ai' );

			// Log the API error.
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'OpenAI Embedding API call failed (API Error).',
				[
					'http_status'   => $response_code,
					'error_message' => $error_message,
					'duration_ms'   => $duration,
				]
			);

			return new WP_Error( 'api_error', __( 'API Error', 'fe-search-ai' ) . ': ' . $error_message );
		}

		$usage = $response_body['usage'] ?? [];

		// Derive embedding metadata for downstream storage.
		$embedding_model = $body['model'] ?? ( $response_body['model'] ?? '' );
		$first_vector    = $response_body['data'][0]['embedding'] ?? [];
		$embedding_dim   = is_array( $first_vector ) ? count( $first_vector ) : 0;

		// Attach normalized metadata keys for internal use.
		$response_body['embedding_model'] = $embedding_model;
		$response_body['embedding_dim']   = $embedding_dim;

		// Log the successful call.
		\FESearchAI\Core\FE_Search_AI_Logger::log_with_sequence(
			'INFO',
			'OpenAI Embedding API call succeeded.',
			[
				'http_status'     => wp_remote_retrieve_response_code( $response ),
				'duration_ms'     => $duration,
				'total_tokens'    => $usage['total_tokens'] ?? 'N/A',
				'embedding_model' => $embedding_model,
				'embedding_dim'   => $embedding_dim,
			],
			$sequence_id
		);

		return $response_body;
	}

	/**
	 * Requests embeddings from the Gemini API and normalizes the response.
	 *
	 * Wraps Google Generative Language API for embedding generation
	 * and converts the result to the same format as OpenAI.
	 *
	 * @param array $texts Text chunks to embed.
	 * @return array|WP_Error Normalized response data or error object.
	 */
	public function fetch_embeddings_for_gemini( $texts ) {
		// Start the timer.
		$start_time = microtime( true );

		// Read Google API key from the same schema as the settings page.
		$encrypted_key = $this->options['provider']['google_key'] ?? '';
		$api_key       = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		if ( empty( $api_key ) ) {
			// Log the error before returning.
			\FESearchAI\Core\FE_Search_AI_Logger::log( 'ERROR', 'Gemini Embedding API call skipped: API Key is not set.' );
			return new \WP_Error( 'api_key_missing', __( 'The Google Cloud API key is not configured.', 'fe-search-ai' ) );
		}

		$api_url = 'https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:batchEmbedContents?key=' . $api_key;

		// The request body structure is different
		$requests = [];
		foreach ( $texts as $text ) {
			$requests[] = [
				'model'   => 'models/text-embedding-004',
				'content' => [
					'parts' => [
						[ 'text' => $text ],
					],
				],
			];
		}
		$body = [ 'requests' => $requests ];

		$response = wp_remote_post(
			$api_url,
			[
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			]
		);

		// Calculate the duration in milliseconds.
		$duration = round( ( microtime( true ) - $start_time ) * 1000 );

		if ( is_wp_error( $response ) ) {
			// Log the connection failure.
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Gemini Embedding API call failed.',
				[
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
					'duration_ms'   => $duration,
				]
			);
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $response_code ) {
			$error_message = isset( $response_body['error']['message'] )
				? $response_body['error']['message']
				: __( 'Unknown API Error', 'fe-search-ai' );

			// Log the API error.
			\FESearchAI\Core\FE_Search_AI_Logger::log(
				'ERROR',
				'Gemini Embedding API call failed (API Error).',
				[
					'http_status'   => $response_code,
					'error_message' => $error_message,
					'duration_ms'   => $duration,
				]
			);

			return new WP_Error( 'api_error', __( 'API Error', 'fe-search-ai' ) . ': ' . $error_message );
		}

		// The structure for extracting vector data from the response is different
		$vectors = [];
		if ( isset( $response_body['embeddings'] ) ) {
			foreach ( $response_body['embeddings'] as $embedding_data ) {
				$vectors[] = $embedding_data['values'];
			}
		}

		// Normalize the response to match the OpenAI-like structure used elsewhere.
		$normalized_data = [];
		if ( ! empty( $response_body['embeddings'] ) && is_array( $response_body['embeddings'] ) ) {
			foreach ( $response_body['embeddings'] as $index => $embedding ) {
				$normalized_data[] = [
					'index'     => $index,
					'embedding' => $embedding['values'] ?? [],
				];
			}
		}

		$duration        = round( ( microtime( true ) - $start_time ) * 1000 );
		$first_embedding = $normalized_data[0]['embedding'] ?? [];
		$embedding_dim   = is_array( $first_embedding ) ? count( $first_embedding ) : 0;
		$embedding_model = 'text-embedding-004';

		// Log success.
		\FESearchAI\Core\FE_Search_AI_Logger::log(
			'INFO',
			'Gemini Embedding API call succeeded.',
			[
				'http_status'     => $response_code,
				'duration_ms'     => $duration,
				'count'           => count( $normalized_data ),
				'embedding_model' => $embedding_model,
				'embedding_dim'   => $embedding_dim,
			]
		);

		return [
			'data'            => $normalized_data,
			'embedding_model' => $embedding_model,
			'embedding_dim'   => $embedding_dim,
		];
	}

	/**
	 * Split text into keywords according to language.
	 *
	 * @param  string $text The text to split.
	 * @return array  An array of keywords.
	 */
	public function tokenize_text( $text ) {
		return $this->tokenize_text_tokens( $text, true );
	}

	/**
	 * Builds keyword index data used by BM25 search.
	 *
	 * @param string $text The text to tokenize.
	 * @return array Token count and term frequency map.
	 */
	public function build_keyword_index_data( $text ) {
		$tokens = array_filter(
			$this->tokenize_text_tokens( $text, false ),
			function ( $word ) {
				return mb_strlen( (string) $word ) > 1;
			}
		);
		$tokens = array_values( $tokens );

		return [
			'token_count'      => count( $tokens ),
			'term_frequencies' => array_count_values( $tokens ),
		];
	}

	/**
	 * Inserts BM25 keyword index rows for a stored vector.
	 *
	 * @param string $index_table      Keyword index table name.
	 * @param int    $vector_id        Stored vector row ID.
	 * @param string $lang_code        Language code for the indexed content.
	 * @param array  $term_frequencies Keyword frequency map.
	 * @return void
	 */
	public function insert_keyword_index_terms( $index_table, $vector_id, $lang_code, $term_frequencies ) {
		global $wpdb;

		foreach ( $term_frequencies as $keyword => $frequency ) {
			if ( mb_strlen( (string) $keyword ) <= 1 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			// Table name is interpolated but controlled internally, values are prepared.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$index_table}` (`keyword`, `vector_id`, `lang`, `term_frequency`) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE `term_frequency` = VALUES(`term_frequency`), `lang` = VALUES(`lang`)",
					$keyword,
					$vector_id,
					$lang_code,
					max( 1, (int) $frequency )
				)
			);
		}
	}

	/**
	 * Tokenizes text and optionally returns unique keywords.
	 *
	 * @param string $text        The text to split.
	 * @param bool   $unique_only Whether duplicate tokens should be removed.
	 * @return array Tokenized words.
	 */
	private function tokenize_text_tokens( $text, $unique_only ) {
		$text_normalized = \FESearchAI\Core\FE_Search_AI_Tokenizer::normalize_text( $text );

		$locale    = get_locale();
		$lang_code = strstr( $locale, '_', true );
		if ( false === $lang_code ) {
			$lang_code = $locale;
		}
		$stop_words = \FESearchAI\Core\FE_Search_AI_Tokenizer::stop_terms( $locale );

		if ( 'ja' === $lang_code ) {
			$words = \FESearchAI\Core\FE_Search_AI_Tokenizer::tokenize_ja( $text_normalized );
		} else {
			$words = preg_split( '/\s+/', $text_normalized, -1, PREG_SPLIT_NO_EMPTY );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$words = apply_filters( 'fe_search_ai_tokens_for_lang', $words, $text_normalized, $lang_code );

		$words_after_diff = array_diff( (array) $words, (array) $stop_words );

		if ( 'ja' !== $lang_code ) {
			try {
				$stemmer_manager = new \Wamania\Snowball\StemmerManager();
				if ( in_array( $lang_code, $stemmer_manager->getAvailableLanguages(), true ) ) {
					$stemmer       = $stemmer_manager->create( $lang_code );
					$stemmed_words = [];
					foreach ( $words_after_diff as $word ) {
						$stemmed_words[] = $stemmer->stem( $word );
					}
					$words_after_diff = $stemmed_words;
				}
			} catch ( \Throwable $t ) {
				unset( $t );
			}
		}

		$words_after_diff = array_filter(
			$words_after_diff,
			function ( $word ) {
				return ! empty( trim( (string) $word ) );
			}
		);

		$final_words = array_values( $unique_only ? array_unique( $words_after_diff ) : $words_after_diff );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$final_words = apply_filters( 'fe_search_ai_tokenize_text', $final_words, $text_normalized, $locale );

		return $final_words;
	}

	/**
	 * Gets the Japanese tokenizer engine.
	 *
	 * @return string Tokenizer engine name.
	 */
	private function get_japanese_tokenizer_engine() {
		return \FESearchAI\Core\FE_Search_AI_Tokenizer::japanese_engine();
	}

	/**
	 * Gets the Yahoo application ID.
	 *
	 * @return string Yahoo application ID.
	 */
	private function get_yahoo_app_id() {
		return \FESearchAI\Core\FE_Search_AI_Tokenizer::yahoo_app_id();
	}

	/**
	 * Renders an administrator notification about internationalization
	 */
	public function render_i18n_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// This is a display method, not a form handler. No nonce verification needed.
		// Do not show the notice if it was recently dismissed.
		if ( get_transient( 'fe_search_ai_i18n_notice_dismissed' ) ) {
			return;
		}

		// Only show the notice when there is no bundled i18n file
		// for the current locale or its language code.
		$locale    = get_locale();
		$lang_code = strstr( $locale, '_', true );
		if ( false === $lang_code ) {
			$lang_code = $locale;
		}
		$lang_file = FE_SEARCH_AI_PLUGIN_DIR . "includes/i18n/{$locale}.php";
		if ( ! file_exists( $lang_file ) ) {
			$lang_file = FE_SEARCH_AI_PLUGIN_DIR . "includes/i18n/{$lang_code}.php";
		}
		if ( file_exists( $lang_file ) ) {
			return;
		}

		if (
			isset( $_GET['fe-search-ai-dismiss-i18n-notice'], $_GET['_wpnonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'fe_search_ai_dismiss_i18n_notice' )
		) {
			// Flag to hide this notification for one week
			set_transient( 'fe_search_ai_i18n_notice_dismissed', true, WEEK_IN_SECONDS );
			return;
		}
		?>
		<div class="notice notice-info is-dismissible" data-dismiss-url="<?php echo esc_url( wp_nonce_url( add_query_arg( 'fe-search-ai-dismiss-i18n-notice', '1' ), 'fe_search_ai_dismiss_i18n_notice' ) ); ?>">
			<p>
				<b>FE Search AI:</b> <?php esc_html_e( 'Your site language is not fully optimized for keyword search. We welcome contributions for new languages!', 'fe-search-ai' ); ?>
				<a href="https://github.com/firstelementjp/fe-search-ai" target="_blank" style="margin-left: 10px;"><?php esc_html_e( 'Contribute on GitHub', 'fe-search-ai' ); ?></a>
			</p>
		</div>
		<script>
			// Handle dismissing the notice and flagging it without reloading the page.
			document.addEventListener('DOMContentLoaded', function () {
				var notice = document.querySelector('div[data-dismiss-url]');
				if (!notice) {
					return;
				}
				var dismissButton = notice.querySelector('.notice-dismiss');
				if (!dismissButton) {
					return;
				}
				dismissButton.addEventListener('click', function (e) {
					e.preventDefault();
					try {
						var dismissUrl = notice.getAttribute('data-dismiss-url');
						if (dismissUrl) {
							fetch(dismissUrl, {
								method: 'GET',
								credentials: 'same-origin'
							});
						}
					} catch (error) {
						// Silently ignore errors; the notice will still be hidden locally.
					}
					notice.style.display = 'none';
				});
			});
		</script>
		<?php
	}

	/**
	 * Adds the Japanese tokenizer status to the sync page UI.
	 *
	 * This method hooks into the 'fe_search_ai_tokenizer_status' filter.
	 *
	 * @since 0.9.0
	 * @param array $statuses The existing status messages.
	 * @return array The modified status messages.
	 */
	public function add_japanese_tokenizer_status( $statuses ) {
		if ( 'ja' !== get_locale() ) {
			return $statuses;
		}

		$status_label = '<strong>' . esc_html__( 'Japanese Tokenizer Status', 'fe-search-ai' ) . ':</strong>';
		$engine       = $this->get_japanese_tokenizer_engine();
		$yahoo_id     = $this->get_yahoo_app_id();
		if ( 'yahoo_ma' === $engine && ! empty( $yahoo_id ) ) {
			$this->japanese_tokenizer = 'yahoo_ma';
			$status_text              = '<span style="color:#46b450;">' . esc_html__( 'Yahoo! Japanese MA API (App ID configured)', 'fe-search-ai' ) . '</span>';
		} elseif ( 'yahoo_ma' === $engine ) {
			$this->japanese_tokenizer = 'yahoo_ma';
			$status_text              = '<span style="color:#dc3232;">' . esc_html__( 'Yahoo! Japanese MA API (App ID missing)', 'fe-search-ai' ) . '</span>';
		} else {
			$this->japanese_tokenizer = 'tinysegmenter';
			$status_text              = '<span style="color:#a0a5aa;">' . esc_html__( 'Built-in (TinySegmenter)', 'fe-search-ai' ) . '</span>';
		}

		/**
		 * Filter the Japanese tokenizer status HTML shown in the Sync page.
		 *
		 * This allows developers to replace the default MeCab/TinySegmenter
		 * label with their own description (for example, when providing a
		 * custom tokenizer implementation via other hooks).
		 *
		 * @since 0.9.0
		 *
		 * @param string $status_text        The HTML snippet describing the tokenizer.
		 * @param string $japanese_tokenizer The current tokenizer identifier (e.g. 'tinysegmenter', 'mecab').
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$status_text = apply_filters( 'fe_search_ai_japanese_tokenizer_status_text', $status_text, $this->japanese_tokenizer );

		$statuses[] = $status_label . ' ' . $status_text;
		return $statuses;
	}
}
