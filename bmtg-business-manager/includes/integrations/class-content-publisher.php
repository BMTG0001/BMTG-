<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * Publish jobs: creation, idempotency, ordered publishing, retry with
 * exponential backoff, kill switch support. (Section 3.3, 3.4)
 */
class Content_Publisher {
	private Registry $registry;
	private Config $config;
	private Credential_Store $credential_store;
	private Token_Store $token_store;
	private Http_Client $http;
	private Audit $audit;

	public const MAX_ATTEMPTS = 4;
	public const BACKOFF_MINUTES = array( 1, 5, 15, 60 );

	public function __construct(
		Registry $registry,
		Config $config,
		Credential_Store $credential_store,
		Token_Store $token_store,
		Http_Client $http,
		Audit $audit
	) {
		$this->registry         = $registry;
		$this->config           = $config;
		$this->credential_store = $credential_store;
		$this->token_store      = $token_store;
		$this->http             = $http;
		$this->audit            = $audit;
	}

	/**
	 * Create one publish job per selected channel.
	 * Idempotency key = content_id + channel + version.
	 * Returns array of created jobs.
	 */
	public function create_jobs( int $content_id, int $version, array $channels, ?string $schedule = null ): array {
		global $wpdb;
		$table = Content_Migrations::table_publish_jobs();
		$content_table = Content_Migrations::table_content();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT payload_json, status FROM {$content_table} WHERE id = %d", $content_id ), ARRAY_A );
		if ( ! $row ) {
			return array();
		}
		$payload = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$jobs = array();
		$now = current_time( 'mysql', true );

		foreach ( $channels as $channel ) {
			$idempotency = $this->idempotency_key( $content_id, $channel, $version );
			// Skip if already exists (idempotent).
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE idempotency_key = %s",
				$idempotency
			) );
			if ( $existing !== null ) {
				continue;
			}

			$scheduled_for = $schedule;
			if ( $scheduled_for === null && $channel === 'wordpress' ) {
				// WordPress publishes immediately on approval unless a schedule is set.
				$scheduled_for = $now;
			}

			$wpdb->insert(
				$table,
				array(
					'content_id'    => $content_id,
					'channel'       => $channel,
					'version'       => $version,
					'status'        => 'pending',
					'scheduled_for' => $scheduled_for,
					'external_id'   => '',
					'attempts'      => 0,
					'last_error'    => '',
					'idempotency_key'=> $idempotency,
					'created_at'    => $now,
					'updated_at'    => $now,
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);
			$jobs[] = array(
				'content_id'    => $content_id,
				'channel'       => $channel,
				'version'       => $version,
				'status'        => 'pending',
				'scheduled_for' => $scheduled_for,
				'idempotency_key'=> $idempotency,
			);
			$this->audit->log( 'publish', 'job_created', (string) $content_id, 'ok', $channel );
		}

		return $jobs;
	}

	/**
	 * Run due publish jobs (scheduler tick). Returns count processed.
	 * Honors kill switch (bmtg_scheduler_paused).
	 */
	public function run_due_jobs(): int {
		if ( (bool) get_option( 'bmtg_scheduler_paused', false ) ) {
			return 0;
		}
		global $wpdb;
		$table = Content_Migrations::table_publish_jobs();
		$now = current_time( 'mysql', true );

		$due = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . Content_Migrations::table_publish_jobs() . "
			 WHERE status = 'pending' AND scheduled_for <= %s
			 ORDER BY scheduled_for ASC
			 LIMIT 50",
			$now
		), ARRAY_A );

		$processed = 0;
		if ( is_array( $due ) ) {
			foreach ( $due as $job ) {
				$result = $this->publish_one( (int) $job['id'], $job );
				if ( $result ) {
					$processed++;
				}
			}
		}
		return $processed;
	}

	/**
	 * Publish a single job.
	 * Idempotent: if external_id already set, skip.
	 * Retry with exponential backoff on transient errors; permanent errors fail immediately.
	 */
	private function publish_one( int $job_id, array $job ): bool {
		global $wpdb;
		$table = Content_Migrations::table_publish_jobs();
		$content_table = Content_Migrations::table_content();

		// Idempotency: already published.
		if ( $job['external_id'] !== '' && $job['external_id'] !== null ) {
			return true;
		}

		// Retry limit reached -> permanent failure.
		if ( (int) $job['attempts'] >= self::MAX_ATTEMPTS ) {
			$this->fail_job( $job_id, 'max_attempts_reached', $job );
			return false;
		}

		$content_id = (int) $job['content_id'];
		$channel = $job['channel'];
		$version = (int) $job['version'];

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT payload_json, status, type FROM {$content_table} WHERE id = %d", $content_id ), ARRAY_A );
		if ( ! $row ) {
			$this->fail_job( $job_id, 'content_not_found', $job );
			return false;
		}

		$payload = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		if ( $channel !== 'wordpress' ) {
			return $this->fail_job( $job_id, 'unsupported_channel', $job );
		}

		// --- WordPress post creation ---
		$res = $this->create_wp_post( $content_id, $row, $payload );
		if ( ! empty( $res['error'] ) ) {
			$retry = $this->is_transient_error( $res['error'] );
			$this->record_attempt( $job_id, $retry, $res['error'] );
			return $retry;
		}
		$wp_post_id = $res['post_id'] ?? null;
		// Update content row with wp_post_id and mark published.
		$wpdb->update(
			$content_table,
			array( 'wp_post_id' => (int) $wp_post_id, 'status' => 'published', 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $content_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
		$this->update_job_success( $job_id, (string) $wp_post_id );
		$this->audit->log( 'publish', 'wordpress_post', (string) $content_id, 'ok', 'post_id:' . $wp_post_id );

		return true;
	}

	/* ------------------------------------------------------------------ */
	/* WordPress post creation                                            */
	/* ------------------------------------------------------------------ */

	private function create_wp_post( int $content_id, array $row, array $payload ): array {
		$seo = $payload['seo'] ?? array();
		$draft = $payload['draft'] ?? '';
		$title = $seo['title'] ?? $row['topic'] ?? 'Untitled';
		$slug = $seo['slug'] ?? sanitize_title( $title );
		$meta_desc = $seo['meta_description'] ?? '';

		$post_id = wp_insert_post( array(
			'post_title'   => $title,
			'post_content' => $draft,
			'post_excerpt' => $meta_desc,
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_author'  => get_current_user_id() ?: 1,
		), true );

		if ( is_wp_error( $post_id ) ) {
			return array( 'error' => $post_id->get_error_message() );
		}

		$permalink = get_permalink( $post_id );
		return array( 'post_id' => (int) $post_id, 'permalink' => $permalink );
	}

	/* ------------------------------------------------------------------ */
	/* Job state helpers                                                  */
	/* ------------------------------------------------------------------ */

	private function idempotency_key( int $content_id, string $channel, int $version ): string {
		return hash( 'sha256', $content_id . '|' . $channel . '|' . $version );
	}

	private function update_job_success( int $job_id, string $external_id ): void {
		global $wpdb;
		$wpdb->update(
			Content_Migrations::table_publish_jobs(),
			array( 'status' => 'published', 'external_id' => $external_id, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $job_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	private function record_attempt( int $job_id, bool $retry, string $error ): void {
		global $wpdb;
		$table = Content_Migrations::table_publish_jobs();
		$now = current_time( 'mysql', true );
		$attempts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT attempts FROM {$table} WHERE id = %d", $job_id ) );
		$new_attempts = $attempts + 1;
		if ( ! $retry || $new_attempts >= self::MAX_ATTEMPTS ) {
			// Permanent failure or max attempts.
			$wpdb->update(
				$table,
				array( 'status' => 'failed', 'attempts' => $new_attempts, 'last_error' => $error, 'updated_at' => $now ),
				array( 'id' => $job_id ),
				array( '%s', '%d', '%s', '%s' ),
				array( '%d' )
			);
			$this->audit->log( 'publish', 'job_failed', (string) $job_id, 'error', $error );
		} else {
			// Schedule retry with exponential backoff.
			$backoff_index = min( $new_attempts - 1, count( self::BACKOFF_MINUTES ) - 1 );
			$minutes = self::BACKOFF_MINUTES[ $backoff_index ];
			$next = gmdate( 'Y-m-d H:i:s', time() + ( $minutes * MINUTE_IN_SECONDS ) );
			$wpdb->update(
				$table,
				array( 'status' => 'pending', 'attempts' => $new_attempts, 'last_error' => $error, 'scheduled_for' => $next, 'updated_at' => $now ),
				array( 'id' => $job_id ),
				array( '%s', '%d', '%s', '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	private function fail_job( int $job_id, string $reason, array $job ): void {
		global $wpdb;
		$wpdb->update(
			Content_Migrations::table_publish_jobs(),
			array( 'status' => 'failed', 'last_error' => $reason, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $job_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	private function is_transient_error( string $error ): bool {
		$e = strtolower( $error );
		$transient_keywords = array( 'timeout', 'temporary', 'rate', '429', '500', '502', '503', '504', 'network', 'unavailable', 'try again' );
		foreach ( $transient_keywords as $kw ) {
			if ( strpos( $e, $kw ) !== false ) {
				return true;
			}
		}
		return false;
	}
}
