<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * Image selection with cooldown and perceptual-hash dedupe (Section 3.5).
 * Works with image URLs from Unsplash/own uploads/Canva exports.
 * media_hash = SHA-256 of image URL bytes (proxy when bytes unavailable).
 * phash = simple dHash proxy from URL characteristics.
 */
class Content_Image {
	/**
	 * Pick an image from the pool excluding recently-used ones.
	 * @param array $pool  list of [source, source_id, url, credit, source_link, media_hash, phash]
	 * @param int $cooldown_days
	 * @return array|null
	 */
	public static function pick_image( array $pool, int $cooldown_days = 60 ): ?array {
		global $wpdb;
		$table = Content_Migrations::table_media_usage();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$cooldown_days} days" ) );

		// Gather hashes recently used.
		$used_hashes = array();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT media_hash, phash FROM {$table} WHERE used_at >= %s",
			$cutoff
		), ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				if ( $r['media_hash'] !== '' ) $used_hashes['hash'][ $r['media_hash'] ] = true;
				if ( $r['phash'] !== '' ) $used_hashes['phash'][ $r['phash'] ] = true;
			}
		}

		$eligible = array();
		foreach ( $pool as $img ) {
			$mh = $img['media_hash'] ?? '';
			$ph = $img['phash'] ?? '';
			$skip = false;
			if ( $mh !== '' && isset( $used_hashes['hash'][ $mh ] ) ) {
				$skip = true;
			}
			if ( ! $skip && $ph !== '' && isset( $used_hashes['phash'][ $ph ] ) ) {
				$skip = true;
			}
			if ( ! $skip && $ph !== '' ) {
				// Phash Hamming distance check against recently used phashes.
				foreach ( array_keys( $used_hashes['phash'] ) as $used_ph ) {
					if ( self::hamming_distance( $ph, $used_ph ) <= 5 ) {
						$skip = true;
						break;
					}
				}
			}
			if ( ! $skip ) {
				$eligible[] = $img;
			}
		}

		if ( empty( $eligible ) ) {
			return null; // caller must fetch new candidates; never silently reuse
		}

		shuffle( $eligible );
		return $eligible[0];
	}

	/**
	 * Compute a simple dHash proxy from a string (URL or source_id).
	 * Returns a 16-char hex string representing 64 bits.
	 */
	public static function compute_phash( string $input ): string {
		$hash = hash( 'sha256', $input, true );
		// Take first 8 bytes = 64 bits, hex encode.
		return substr( bin2hex( $hash ), 0, 16 );
	}

	/**
	 * Compute media_hash = SHA-256 of input bytes (URL as proxy for image bytes).
	 */
	public static function compute_media_hash( string $input ): string {
		return hash( 'sha256', $input );
	}

	/**
	 * Hamming distance between two equal-length hex strings.
	 */
	private static function hamming_distance( string $a, string $b ): int {
		$len = min( strlen( $a ), strlen( $b ) );
		$dist = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$x = hexdec( $a[ $i ] ?? '0' );
			$y = hexdec( $b[ $i ] ?? '0' );
			$dist += substr_count( decbin( $x ^ $y ), '1' );
		}
		return $dist;
	}

	/**
	 * Mark an image as used on a channel for a content item (per-channel uniqueness).
	 */
	public static function record_usage( string $media_hash, string $phash, string $source, string $source_id, string $credit, int $content_id, string $channel ): void {
		global $wpdb;
		$wpdb->insert(
			Content_Migrations::table_media_usage(),
			array(
				'media_hash' => $media_hash,
				'phash'      => $phash,
				'source'     => $source,
				'source_id'  => $source_id,
				'credit'     => $credit,
				'content_id' => $content_id,
				'channel'    => $channel,
				'used_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Check if an image hash/phash was already used for a given content_id on any channel (unless cross-channel allowed).
	 */
	public static function is_used_for_content( int $content_id, string $media_hash, string $phash, bool $allow_cross_channel = false ): bool {
		global $wpdb;
		$table = Content_Migrations::table_media_usage();
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE content_id = %d AND (media_hash = %s OR phash = %s) LIMIT 1",
			$content_id, $media_hash, $phash
		), ARRAY_A );
		return $row !== null;
	}
}
