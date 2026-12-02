<?php
/**
 * Shared text tokenization helpers.
 *
 * Centralizes the tokenizer pipeline used by BM25 keyword indexing and
 * contextual entity extraction: text normalization, Japanese segmenter
 * selection (TinySegmenter or Yahoo MA API following the user's setting),
 * and stop-word resolution from the i18n dictionaries.
 *
 * @package    fe-search-ai
 * @subpackage Core
 */

namespace FESearchAI\Core;

use U7aro\TinySegmenter\TinySegmenter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared tokenizer helpers.
 *
 * @package fe-search-ai
 * @since 1.5.0
 */
class FE_Search_AI_Tokenizer {

	/**
	 * Marker token inserted between texts so a single Yahoo MA request can
	 * be split back into per-text token lists.
	 *
	 * A pure Latin-alphabet run is used because morphological analyzers
	 * reliably keep ASCII words as one token.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	const BATCH_SEPARATOR = 'xfeaisepx';

	/**
	 * Lazy TinySegmenter instance (null when PHP < 8.0).
	 *
	 * @since 1.5.0
	 * @var \U7aro\TinySegmenter\TinySegmenter|null|false
	 */
	private static $segmenter = false;

	/**
	 * Normalizes text the same way the keyword index does.
	 *
	 * Lowercases, folds kana/alphanumeric width, and strips every character
	 * that is not a letter, number, or whitespace.
	 *
	 * @since 1.5.0
	 * @param string $text Source text.
	 * @return string Normalized text.
	 */
	public static function normalize_text( $text ) {
		$text_normalized = mb_strtolower( (string) $text, 'UTF-8' );
		$text_normalized = mb_convert_kana( $text_normalized, 'as', 'UTF-8' );
		return (string) preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text_normalized );
	}

	/**
	 * Resolves the configured Japanese tokenizer engine.
	 *
	 * Follows the `tokenizer.ja.engine` setting (`tinysegmenter` or
	 * `yahoo_ma`). PHP < 8.0 cannot run TinySegmenter, so Yahoo MA is
	 * forced there, mirroring the previous sync-handler behavior.
	 *
	 * @since 1.5.0
	 * @return string Tokenizer engine name.
	 */
	public static function japanese_engine() {
		$settings       = get_option( 'fe_search_ai_settings', [] );
		$tokenizer_root = isset( $settings['tokenizer'] ) && is_array( $settings['tokenizer'] ) ? $settings['tokenizer'] : [];
		$ja_conf        = isset( $tokenizer_root['ja'] ) && is_array( $tokenizer_root['ja'] ) ? $tokenizer_root['ja'] : [];
		$engine         = $ja_conf['engine'] ?? 'tinysegmenter';
		if ( ! in_array( $engine, [ 'tinysegmenter', 'yahoo_ma' ], true ) ) {
			$engine = 'tinysegmenter';
		}
		if ( version_compare( PHP_VERSION, '8.0.0', '<' ) ) {
			$engine = 'yahoo_ma';
		}
		return $engine;
	}

	/**
	 * Resolves the Yahoo application ID for MA API calls.
	 *
	 * Prefers the `FE_SEARCH_AI_YAHOO_APP_ID` constant (and the legacy
	 * `FEAS_YAHOO_APP_ID` constant), then falls back to the encrypted
	 * `tokenizer.ja.yahoo_id` setting.
	 *
	 * @since 1.5.0
	 * @return string Yahoo application ID, or '' when unconfigured.
	 */
	public static function yahoo_app_id() {
		if ( defined( 'FE_SEARCH_AI_YAHOO_APP_ID' ) && FE_SEARCH_AI_YAHOO_APP_ID ) {
			return FE_SEARCH_AI_YAHOO_APP_ID;
		}
		// Legacy constant kept for backward compatibility.
		if ( defined( 'FEAS_YAHOO_APP_ID' ) && FEAS_YAHOO_APP_ID ) {
			return FEAS_YAHOO_APP_ID;
		}
		$settings           = get_option( 'fe_search_ai_settings', [] );
		$tokenizer_root     = isset( $settings['tokenizer'] ) && is_array( $settings['tokenizer'] ) ? $settings['tokenizer'] : [];
		$ja_conf            = isset( $tokenizer_root['ja'] ) && is_array( $tokenizer_root['ja'] ) ? $tokenizer_root['ja'] : [];
		$encrypted_yahoo_id = $ja_conf['yahoo_id'] ?? '';
		if ( empty( $encrypted_yahoo_id ) ) {
			return '';
		}
		return (string) FE_Search_AI_Encryption_Helper::decrypt( $encrypted_yahoo_id );
	}

	/**
	 * Returns the TinySegmenter instance when the runtime supports it.
	 *
	 * @since 1.5.0
	 * @return \U7aro\TinySegmenter\TinySegmenter|null Segmenter or null on PHP < 8.0.
	 */
	public static function segmenter() {
		if ( false === self::$segmenter ) {
			self::$segmenter = version_compare( PHP_VERSION, '8.0.0', '>=' ) && class_exists( TinySegmenter::class )
				? new TinySegmenter()
				: null;
		}
		return self::$segmenter;
	}

	/**
	 * Whether a real Japanese tokenizer is usable this request.
	 *
	 * False when only whitespace splitting would be available, so callers
	 * that need meaningful morphemes (entity extraction) can fall back to
	 * regex-based extraction instead of receiving whole-sentence tokens.
	 *
	 * @since 1.5.0
	 * @return bool
	 */
	public static function ja_tokenizer_available() {
		return null !== self::segmenter()
			|| ( 'yahoo_ma' === self::japanese_engine() && '' !== self::yahoo_app_id() );
	}

	/**
	 * Tokenizes one Japanese text with the configured engine.
	 *
	 * @since 1.5.0
	 * @param string $text Source text (already normalized or raw).
	 * @return string[] Token list.
	 */
	public static function tokenize_ja( $text ) {
		$results = self::tokenize_ja_many( [ $text ] );
		return $results[0] ?? [];
	}

	/**
	 * Tokenizes Japanese texts with the configured engine.
	 *
	 * When the Yahoo MA engine is configured, all texts are joined behind a
	 * separator token so a single API call covers the batch (the API is
	 * rate-limited to roughly one request per second). On Yahoo failure the
	 * batch falls back to TinySegmenter, and finally to whitespace
	 * splitting, mirroring the keyword-index behavior.
	 *
	 * @since 1.5.0
	 * @param string[] $texts Source texts.
	 * @return array Token lists aligned with the input order.
	 */
	public static function tokenize_ja_many( array $texts ) {
		$results = array_fill( 0, count( $texts ), [] );
		if ( empty( $texts ) ) {
			return $results;
		}

		$normalized = array_map( [ __CLASS__, 'normalize_text' ], $texts );

		if ( 'yahoo_ma' === self::japanese_engine() && '' !== self::yahoo_app_id() ) {
			$tokens = self::yahoo_parse( implode( ' ' . self::BATCH_SEPARATOR . ' ', $normalized ) );
			if ( ! is_wp_error( $tokens ) && ! empty( $tokens ) ) {
				$index = 0;
				foreach ( $tokens as $token ) {
					if ( false !== mb_strpos( $token, self::BATCH_SEPARATOR ) ) {
						++$index;
						continue;
					}
					if ( isset( $results[ $index ] ) ) {
						$results[ $index ][] = $token;
					}
				}
				return $results;
			}
		}

		$segmenter = self::segmenter();
		foreach ( $normalized as $i => $text ) {
			if ( null !== $segmenter ) {
				$results[ $i ] = $segmenter->segment( $text );
			} else {
				$split         = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
				$results[ $i ] = is_array( $split ) ? $split : [];
			}
		}
		return $results;
	}

	/**
	 * Tokenizes normalized text with the Yahoo MA API.
	 *
	 * @since 1.5.0
	 * @param string $text_normalized Normalized text.
	 * @return array|\WP_Error Tokenized words (baseform preferred over
	 *                         surface) or error object.
	 */
	public static function yahoo_parse( $text_normalized ) {
		$app_id = self::yahoo_app_id();
		if ( empty( $app_id ) ) {
			return [];
		}

		$endpoint = 'https://jlp.yahooapis.jp/MAService/V2/parse';
		$body     = [
			'id'      => '1',
			'jsonrpc' => '2.0',
			'method'  => 'jlp.maservice.parse',
			'params'  => [
				'q'           => $text_normalized,
				'ma_response' => 'surface,baseform',
			],
		];

		$settings   = get_option( 'fe_search_ai_settings', [] );
		$debug_mode = ! empty( $settings['advanced']['debug_mode'] );
		if ( $debug_mode ) {
			FE_Search_AI_Logger::log(
				'INFO',
				'Yahoo MA API request prepared.',
				[
					'endpoint'     => $endpoint,
					// Since the full text tends to be long, only the beginning is logged.
					'query_length' => mb_strlen( $text_normalized, 'UTF-8' ),
				]
			);
		}

		$response = wp_remote_post(
			$endpoint,
			[
				'headers' => [
					'Content-Type'   => 'application/json',
					'User-Agent'     => 'Yahoo AppID: ' . $app_id,
					'X-Yahoo-App-Id' => $app_id,
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 20,
			]
		);

		if ( is_wp_error( $response ) ) {
			FE_Search_AI_Logger::log(
				'ERROR',
				'Yahoo MA API call failed.',
				[
					'error_code'    => $response->get_error_code(),
					'error_message' => $response->get_error_message(),
				]
			);
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( 200 !== $code || ! isset( $data['result']['tokens'] ) || ! is_array( $data['result']['tokens'] ) ) {
			FE_Search_AI_Logger::log(
				'ERROR',
				'Yahoo MA API returned unexpected response.',
				[
					'http_status' => $code,
				]
			);
			return [];
		}

		$words = [];
		foreach ( $data['result']['tokens'] as $token_row ) {
			// According to API docs: [surface, reading, baseform, pos, ...]
			$surface  = $token_row[0] ?? '';
			$baseform = $token_row[2] ?? '';
			$word     = $baseform ? $baseform : $surface;
			$word     = (string) $word;
			if ( '' !== $word ) {
				$words[] = $word;
			}
		}

		if ( $debug_mode ) {
			FE_Search_AI_Logger::log(
				'INFO',
				'Yahoo MA API call succeeded.',
				[
					'http_status' => $code,
					'token_count' => count( $words ),
				]
			);
		}

		return $words;
	}

	/**
	 * Returns stop words for a locale from its i18n dictionary.
	 *
	 * Falls back to the language code file when the exact locale file does
	 * not exist, then applies the shared `fe_search_ai_stop_words` filter
	 * so Pro custom stop words flow into every consumer.
	 *
	 * @since 1.5.0
	 * @param string $locale WordPress locale (default: site locale).
	 * @return string[] Stop words.
	 */
	public static function stop_terms( $locale = '' ) {
		if ( '' === $locale ) {
			$locale = get_locale();
		}
		$lang_code = strstr( $locale, '_', true );
		if ( false === $lang_code ) {
			$lang_code = $locale;
		}
		$stop_words = [];
		$lang_file  = FE_SEARCH_AI_PLUGIN_DIR . "includes/i18n/{$locale}.php";
		if ( ! file_exists( $lang_file ) ) {
			$lang_file = FE_SEARCH_AI_PLUGIN_DIR . "includes/i18n/{$lang_code}.php";
		}
		if ( file_exists( $lang_file ) ) {
			$lang_data  = include $lang_file;
			$stop_words = $lang_data['stop_words'] ?? [];
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$stop_words = apply_filters( 'fe_search_ai_stop_words', $stop_words, $locale );

		return array_values( array_unique( array_map( 'strval', (array) $stop_words ) ) );
	}

	/**
	 * Returns stop words merged from every i18n dictionary.
	 *
	 * Used where the consumer sees visitor text of unknown language
	 * (contextual entity extraction), so all locale lists apply regardless
	 * of the site locale. The `fe_search_ai_stop_words` filter is applied
	 * once with the site locale.
	 *
	 * @since 1.5.0
	 * @return string[] Merged stop words.
	 */
	public static function stop_terms_all_locales() {
		$terms    = [];
		$i18n_dir = FE_SEARCH_AI_PLUGIN_DIR . 'includes/i18n/';
		$files    = glob( $i18n_dir . '*.php' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				$lang_data = include $file;
				if ( ! empty( $lang_data['stop_words'] ) && is_array( $lang_data['stop_words'] ) ) {
					$terms = array_merge( $terms, $lang_data['stop_words'] );
				}
			}
		}

		$locale = get_locale();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// Hook name is properly prefixed with fe_search_ai_.
		$terms = apply_filters( 'fe_search_ai_stop_words', $terms, $locale );

		return array_values( array_unique( array_map( 'strval', (array) $terms ) ) );
	}
}
