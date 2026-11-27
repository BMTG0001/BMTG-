<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content & Social Automation schema (Phase 3).
 * Versioned independently via bmtg_content_db_version option.
 */
class Content_Migrations {
	const DB_VERSION = '1';

	public function maybe_migrate(): void {
		$current = get_option( 'bmtg_content_db_version', '0' );
		if ( version_compare( (string) $current, self::DB_VERSION, '<' ) ) {
			$this->migrate();
		}
	}

	public function migrate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$p               = $wpdb->prefix;

		$sql = "CREATE TABLE {$p}bmtg_content (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(16) NOT NULL DEFAULT 'blog',
			topic varchar(255) NOT NULL DEFAULT '',
			source varchar(16) NOT NULL DEFAULT 'manual',
			status varchar(32) NOT NULL DEFAULT 'draft',
			payload_json longtext NULL,
			version bigint(20) unsigned NOT NULL DEFAULT 1,
			wp_post_id bigint(20) unsigned NULL,
			created_by bigint(20) unsigned NULL,
			approved_by bigint(20) unsigned NULL,
			approved_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY source (source),
			KEY type (type),
			KEY wp_post_id (wp_post_id),
			KEY created_by (created_by),
			KEY created_at (created_at),
			KEY version (version)
		) {$charset_collate};

		CREATE TABLE {$p}bmtg_publish_jobs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			content_id bigint(20) unsigned NOT NULL,
			channel varchar(32) NOT NULL DEFAULT '',
			version bigint(20) unsigned NOT NULL DEFAULT 1,
			status varchar(32) NOT NULL DEFAULT 'pending',
			scheduled_for datetime NULL,
			external_id varchar(191) NULL,
			attempts bigint(20) unsigned NOT NULL DEFAULT 0,
			last_error text NULL,
			idempotency_key varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idempotency (idempotency_key),
			KEY content_id (content_id),
			KEY channel (channel),
			KEY status (status),
			KEY scheduled_for (scheduled_for),
			KEY content_channel (content_id, channel, version)
		) {$charset_collate};

		CREATE TABLE {$p}bmtg_media_usage (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			media_hash varchar(64) NOT NULL DEFAULT '',
			phash varchar(16) NOT NULL DEFAULT '',
			source varchar(32) NOT NULL DEFAULT '',
			source_id varchar(191) NOT NULL DEFAULT '',
			credit varchar(255) NOT NULL DEFAULT '',
			content_id bigint(20) unsigned NULL,
			channel varchar(32) NOT NULL DEFAULT '',
			used_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY media_hash (media_hash),
			KEY phash (phash),
			KEY source (source),
			KEY content_id (content_id),
			KEY channel (channel),
			KEY used_at (used_at),
			KEY hash_used (media_hash, used_at),
			KEY phash_used (phash, used_at)
		) {$charset_collate};

		CREATE TABLE {$p}bmtg_topic_queue (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			topic varchar(255) NOT NULL DEFAULT '',
			score decimal(10,4) NOT NULL DEFAULT 0.0000,
			source varchar(32) NOT NULL DEFAULT 'auto',
			status varchar(32) NOT NULL DEFAULT 'queued',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY score (score),
			KEY created_at (created_at)
		) {$charset_collate};

		CREATE TABLE {$p}bmtg_channel_templates (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			channel varchar(32) NOT NULL DEFAULT '',
			category varchar(64) NOT NULL DEFAULT '',
			format varchar(32) NOT NULL DEFAULT '',
			provider varchar(32) NOT NULL DEFAULT '',
			template_ref varchar(191) NOT NULL DEFAULT '',
			last_used_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY channel_category_format (channel, category, format),
			KEY channel (channel),
			KEY category (category),
			KEY format (format),
			KEY provider (provider)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( 'bmtg_content_db_version', self::DB_VERSION, false );
	}

	public static function table_content(): string {
		global $wpdb;
		return $wpdb->prefix . 'bmtg_content';
	}

	public static function table_publish_jobs(): string {
		global $wpdb;
		return $wpdb->prefix . 'bmtg_publish_jobs';
	}

	public static function table_media_usage(): string {
		global $wpdb;
		return $wpdb->prefix . 'bmtg_media_usage';
	}

	public static function table_topic_queue(): string {
		global $wpdb;
		return $wpdb->prefix . 'bmtg_topic_queue';
	}

	public static function table_channel_templates(): string {
		global $wpdb;
		return $wpdb->prefix . 'bmtg_channel_templates';
	}
}
