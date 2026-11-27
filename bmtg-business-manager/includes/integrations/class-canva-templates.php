<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * Canva template selection + fallback (Section 3.6).
 * Behind feature flag BMTG_CANVA_AUTOFILL_ENABLED.
 * If Autofill unavailable on account, falls back to local renderer or raw image + overlay text.
 */
class Canva_Templates {
	public const FEATURE_FLAG = 'BMTG_CANVA_AUTOFILL_ENABLED';

	/** Format slugs. */
	public const FORMATS = array( 'blog_featured_16_9', 'square', 'story_9_16', 'carousel' );

	/** Categories. */
	public const CATEGORIES = array( 'destination', 'trip_type' );

	public function is_autofill_available(): bool {
		return defined( self::FEATURE_FLAG ) && (bool) constant( self::FEATURE_FLAG );
	}

	public function active_path(): string {
		return $this->is_autofill_available() ? 'canva_autofill' : 'local_fallback';
	}

	/**
	 * Get template ref for a channel/category/format, rotating so same layout not used consecutively.
	 * @return string|null template_ref or null
	 */
	public function get_template( string $channel, string $category, string $format ): ?string {
		global $wpdb;
		$table = Content_Migrations::table_channel_templates();
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT template_ref FROM {$table} WHERE channel = %s AND category = %s AND format = %s ORDER BY last_used_at ASC LIMIT 1",
			$channel, $category, $format
		), ARRAY_A );
		if ( $row && ! empty( $row['template_ref'] ) ) {
			// Mark as used.
			$wpdb->update(
				$table,
				array( 'last_used_at' => current_time( 'mysql', true ) ),
				array( 'channel' => $channel, 'category' => $category, 'format' => $format ),
				array( '%s' ),
				array( '%s', '%s', '%s' )
			);
			return $row['template_ref'];
		}
		return null;
	}

	/**
	 * Set template mapping in admin.
	 */
	public function set_template( string $channel, string $category, string $format, string $provider, string $template_ref ): void {
		global $wpdb;
		$table = Content_Migrations::table_channel_templates();
		$wpdb->replace(
			$table,
			array(
				'channel'       => $channel,
				'category'      => $category,
				'format'        => $format,
				'provider'      => $provider,
				'template_ref'  => $template_ref,
				'last_used_at'  => null,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * List all templates (for admin status).
	 * @return array
	 */
	public function list_templates(): array {
		global $wpdb;
		$table = Content_Migrations::table_channel_templates();
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY channel, category, format", ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Local fallback renderer: produce a simple image URL with overlay text using WP image services.
	 * Returns array with url, credit, method.
	 */
	public function render_local( string $title, string $destination, string $format = 'blog_featured_16_9' ): array {
		$dimensions = array(
			'blog_featured_16_9' => '1200x675',
			'square'             => '1080x1080',
			'story_9_16'         => '1080x1920',
			'carousel'           => '1080x1080',
		);
		$dim = $dimensions[ $format ] ?? '1200x675';
		// Use a placeholder service or WP-generated image; credit indicates local fallback.
		$url = add_query_arg( array(
			'text' => urlencode( $title ),
			'dest' => urlencode( $destination ),
		), 'https://via.placeholder.com/' . $dim . '/075e54/ffffff?text=' . urlencode( $title ) );
		return array(
			'url'    => $url,
			'credit' => 'BM Travel Group (local fallback)',
			'method' => 'local_fallback',
		);
	}

	/**
	 * Canva Autofill create (real API call) - only when feature flag is on.
	 * @return array{ok:bool,design_url?:string,job_id?:string,error?:string}
	 */
	public function create_autofill_design( string $brand_template_id, array $data, string $title ): array {
		if ( ! $this->is_autofill_available() ) {
			return array( 'ok' => false, 'error' => 'Canva Autofill feature flag is off.' );
		}
		if ( ! class_exists( '\\BMTG\\Integrations\\Manager' ) ) {
			return array( 'ok' => false, 'error' => 'Integrations Manager unavailable.' );
		}
		try {
			$client = Manager::client( 'canva', 'live' );
			$res = $client->canva_create_autofill( $brand_template_id, $data, $title );
			if ( $res['status'] >= 200 && $res['status'] < 300 ) {
				$body = is_array( $res['body'] ) ? $res['body'] : array();
				return array(
					'ok'       => true,
					'job_id'   => $body['id'] ?? '',
					'design_url'=> $body['design_url'] ?? '',
				);
			}
			return array( 'ok' => false, 'error' => 'Canva autofill failed: ' . $this->sanitize( $res['error'] ?? 'http_' . $res['status'] ) );
		} catch ( \Throwable $e ) {
			return array( 'ok' => false, 'error' => 'Canva autofill exception.' );
		}
	}

	private function sanitize( string $msg ): string {
		return wp_strip_all_tags( mb_substr( $msg, 0, 300 ) );
	}
}
