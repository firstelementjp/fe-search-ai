<?php
/**
 * Unit tests for FE Search AI security notices.
 *
 * @package FE_Search_AI\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

/**
 * Security notice tests
 *
 * @since 1.5.1
 */
class SecurityNoticesTest extends TestCase {

	/**
	 * Administrator user ID created by a test.
	 *
	 * @since 1.5.1
	 * @var int
	 */
	private $admin_user_id = 0;

	/**
	 * Clean up after each test.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( 'fe_search_ai_settings' );
		delete_option( \FESearchAI\Admin\FE_Search_AI_Security_Notices::QDRANT_CLOUD_NOTICE_DISMISSED_OPTION );
		wp_set_current_user( 0 );

		if ( $this->admin_user_id ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->admin_user_id );
			$this->admin_user_id = 0;
		}

		parent::tearDown();
	}

	/**
	 * Test Qdrant Cloud endpoint detection.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_is_qdrant_cloud_endpoint() {
		$cloud_endpoints = [
			'https://example.qdrant.io:6333',
			'https://cluster-abc.eu-central-1-0.aws.cloud.qdrant.io:6333',
			'https://qdrant.io:6333',
			'https://EXAMPLE.QDRANT.IO:6333',
		];

		foreach ( $cloud_endpoints as $endpoint ) {
			$this->assertTrue( \FESearchAI\Admin\FE_Search_AI_Security_Notices::is_qdrant_cloud_endpoint( $endpoint ), $endpoint . ' should be detected as Qdrant Cloud' );
		}

		$non_cloud_endpoints = [
			'',
			'https://qdrant.example.com:6333',
			'https://notqdrant.io:6333',
			'https://qdrant.io.evil.example:6333',
			'not-a-url',
		];

		foreach ( $non_cloud_endpoints as $endpoint ) {
			$this->assertFalse( \FESearchAI\Admin\FE_Search_AI_Security_Notices::is_qdrant_cloud_endpoint( $endpoint ), $endpoint . ' should not be detected as Qdrant Cloud' );
		}
	}

	/**
	 * Test that the notice is displayed for an administrator using Qdrant Cloud.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_notice_displayed_for_admin_with_qdrant_cloud_key() {
		$this->create_admin_user();
		$this->update_qdrant_settings( 'https://example.qdrant.io:6333' );

		$notices = new \FESearchAI\Admin\FE_Search_AI_Security_Notices();
		$this->assertTrue( $notices->should_display_qdrant_cloud_notice(), 'Notice should be displayed for a configured Qdrant Cloud API key' );
	}

	/**
	 * Test that the rendered notice contains the rotation guidance and links.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_rendered_notice_contains_rotation_guidance_and_links() {
		$this->create_admin_user();
		$this->update_qdrant_settings( 'https://example.qdrant.io:6333' );

		$notices = new \FESearchAI\Admin\FE_Search_AI_Security_Notices();
		ob_start();
		$notices->maybe_render_qdrant_cloud_notice();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Create a new database API key in Qdrant Cloud.', $output );
		$this->assertStringContainsString( 'admin.php?page=fe-search-ai#tab_sync', $output );
		$this->assertStringContainsString( 'https://qdrant.tech/security/incidents/qdrant-cloud-december-2026/', $output );
		$this->assertStringContainsString( 'notice-warning', $output );
	}

	/**
	 * Test that the notice is not displayed for a self-hosted endpoint.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_notice_not_displayed_for_self_hosted_qdrant() {
		$this->create_admin_user();
		$this->update_qdrant_settings( 'https://qdrant.example.com:6333' );

		$notices = new \FESearchAI\Admin\FE_Search_AI_Security_Notices();
		$this->assertFalse( $notices->should_display_qdrant_cloud_notice(), 'Notice should not be displayed for a self-hosted endpoint' );
	}

	/**
	 * Test that dismissal hides the notice.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_dismissal_hides_notice() {
		$this->create_admin_user();
		$this->update_qdrant_settings( 'https://example.qdrant.io:6333' );
		update_option( \FESearchAI\Admin\FE_Search_AI_Security_Notices::QDRANT_CLOUD_NOTICE_DISMISSED_OPTION, time() );

		$notices = new \FESearchAI\Admin\FE_Search_AI_Security_Notices();
		$this->assertFalse( $notices->should_display_qdrant_cloud_notice(), 'Dismissed notice should not be displayed' );
	}

	/**
	 * Test that users without manage_options do not see the notice.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function test_notice_not_displayed_without_manage_options() {
		$this->update_qdrant_settings( 'https://example.qdrant.io:6333' );
		wp_set_current_user( 0 );

		$notices = new \FESearchAI\Admin\FE_Search_AI_Security_Notices();
		$this->assertFalse( $notices->should_display_qdrant_cloud_notice(), 'Notice should require manage_options' );
	}

	/**
	 * Creates an administrator and makes it the current user.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	private function create_admin_user() {
		$suffix = wp_generate_password( 8, false, false );

		$user_id = wp_insert_user(
			[
				'user_login' => 'test_admin_notice_' . $suffix,
				'user_email' => 'test-admin-notice-' . $suffix . '@example.com',
				'user_pass'  => wp_generate_password( 20 ),
				'role'       => 'administrator',
			]
		);

		$this->assertFalse( is_wp_error( $user_id ), 'Administrator test user should be created' );
		$this->assertIsInt( $user_id, 'Administrator user ID should be an integer' );

		$this->admin_user_id = $user_id;
		wp_set_current_user( $user_id );
	}

	/**
	 * Stores Qdrant settings for notice tests.
	 *
	 * @since 1.5.1
	 * @param string $endpoint Qdrant endpoint URL.
	 * @return void
	 */
	private function update_qdrant_settings( $endpoint ) {
		update_option(
			'fe_search_ai_settings',
			[
				'vector' => [
					'qdrant' => [
						'endpoint'   => $endpoint,
						'api_key'    => 'encrypted-api-key',
						'collection' => 'collection-1',
					],
				],
			]
		);
	}
}
