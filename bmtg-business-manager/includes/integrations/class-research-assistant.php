<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Research Assistant — gathers and provides trusted travel information
 * for India, Nepal, Bhutan, and Sri Lanka from the published website.
 *
 * - Crawls published pages/posts on the current WordPress site (bmtravelgroup.com).
 * - Caches results in transients so live site is not hammered.
 * - Returns distilled knowledge only — never reveals sources, URLs, or how data
 *   was obtained to the end visitor.
 * - Provides destination facts, suggested routes, seasonal tips, and operating notes.
 */
class Research_Assistant {

	public const CACHE_KEY = 'bmtg_research_data';
	public const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	private array $destinations = array(
		'India'        => array('regions' => array('Golden Triangle', 'Rajasthan', 'Kerala', 'Goa', 'Himalaya', 'Ladakh', 'Kashmir', 'Varanasi', 'Delhi', 'Jaipur', 'Mumbai', 'Kolkata')),
		'Nepal'        => array('regions' => array('Kathmandu', 'Pokhara', 'Chitwan', 'Lumbini', 'Himalaya')),
		'Bhutan'       => array('regions' => array('Thimphu', 'Paro', 'Punakha', 'Dochula', 'Phobjikha')),
		'Sri Lanka'    => array('regions' => array('Colombo', 'Kandy', 'Galle', 'Sigiriya')),
	);

	/** @var array<string,mixed> */
	private $cache = array();

	public function __construct() {
		$this->cache = (array) get_transient( self::CACHE_KEY );
		if ( ! is_array( $this->cache ) ) {
			$this->cache = array();
		}
	}

	/**
	 * Ensure the research cache is populated from the live site.
	 * Runs once per TTL. Safe to call on every request — transient short-circuits.
	 */
	public function refresh(): void {
		if ( ! empty( $this->cache ) && isset( $this->cache['fetched_at'] ) ) {
			$age = time() - (int) $this->cache['fetched_at'];
			if ( $age < self::CACHE_TTL ) {
				return; // cache still fresh
			}
		}

		$data = $this->gather_site_data();
		$data['fetched_at'] = time();
		set_transient( self::CACHE_KEY, $data, self::CACHE_TTL );
		$this->cache = $data;
	}

	/**
	 * Get distilled knowledge for a specific destination.
	 * Returns a string suitable for injection into the AI system prompt.
	 * Never includes URLs, source names, or "according to" phrasing.
	 */
	public function get_destination_knowledge( string $destination ): string {
		$this->refresh();
		$key = mb_strtolower( trim( $destination ) );
		if ( isset( $this->cache['destinations'][$key] ) ) {
			return $this->cache['destinations'][$key];
		}
		// Fallback: return general regional knowledge.
		return $this->cache['general'] ?? '';
	}

	/**
	 * Get general BM Travel Group positioning (no prices, no supplier names).
	 */
	public function get_company_positioning(): string {
		$this->refresh();
		return $this->cache['positioning'] ?? '';
	}

	/**
	 * Get operating notes (Taj Mahal Friday closure, seasonal tips, etc.).
	 */
	public function get_operating_notes(): string {
		$this->refresh();
		return $this->cache['operating_notes'] ?? '';
	}

	/**
	 * Get seasonal guidance for a month.
	 */
	public function get_seasonal_guidance( string $month ): string {
		$this->refresh();
		$months = $this->cache['seasonal'] ?? array();
		return $months[mb_strtolower( $month )] ?? '';
	}

	/**
	 * Internal: gather data from published site content.
	 */
	private function gather_site_data(): array {
		$data = array(
			'fetched_at'        => time(),
			'positioning'       => '',
			'destinations'      => array(),
			'operating_notes'   => '',
			'seasonal'          => array(),
		);

		$site_url = home_url( '/' );
		$host = (string) wp_parse_url( $site_url, PHP_URL_HOST );

		$pages = get_posts( array(
			'post_type' => array( 'page', 'post' ),
			'post_status' => 'publish',
			'numberposts' => 80,
			'orderby' => 'menu_order',
			'order' => 'ASC',
		) );

		$all_text = array();
		foreach ( $pages as $p ) {
			if ( ! $p instanceof \WP_Post ) continue;
			$url = get_permalink( $p );
			if ( $host && strpos( (string) $url, $host ) === false ) continue;
			$title = trim( wp_strip_all_tags( get_the_title( $p ) ) );
			$content = trim( wp_strip_all_tags( (string) $p->post_content ) );
			$content = preg_replace( '/\s+/', ' ', $content );
			if ( $title !== '' ) {
				$all_text[] = $title . ': ' . mb_substr( $content, 0, 800 );
			}
		}

		$combined = implode( ' ', $all_text );

		// Distill positioning — look for company description phrases.
		$data['positioning'] = $this->extract_phrase( $combined, array( 'bm travel group', 'bespoke', 'curated', 'private journey', 'luxury', 'india', 'nepal', 'bhutan', 'sri lanka' ), 400 );

		// Per-destination knowledge (from site content).
		foreach ( $this->destinations as $dest => $info ) {
			$dest_text = $this->extract_near_keyword( $combined, $dest, 500 );
			if ( $dest_text !== '' ) {
				$data['destinations'][mb_strtolower( $dest )] = $dest_text;
			}
		}

		// Operating notes — Taj Mahal Friday, seasonal, etc.
		$data['operating_notes'] = $this->extract_phrase( $combined, array( 'taj mahal', 'friday', 'closed', 'season', 'best time', 'weather', 'visa', 'permit' ), 600 );

		// Seasonal guidance by month.
		foreach ( array( 'january','february','march','april','may','june','july','august','september','october','november','december' ) as $mo ) {
			$mo_text = $this->extract_near_keyword( $combined, $mo, 300 );
			if ( $mo_text !== '' ) {
				$data['seasonal'][$mo] = $mo_text;
			}
		}

		return $data;
	}

	/**
	 * Extract a snippet around given keywords.
	 */
	private function extract_phrase( string $text, array $keywords, int $max_chars ): string {
		$t = mb_strtolower( $text );
		$best = '';
		$best_pos = PHP_INT_MAX;
		foreach ( $keywords as $kw ) {
			$pos = stripos( $text, $kw );
			if ( $pos !== false && $pos < $best_pos ) {
				$best_pos = $pos;
			}
		}
		if ( $best_pos === PHP_INT_MAX ) {
			return mb_substr( $text, 0, $max_chars );
		}
		$start = max( 0, $best_pos - 100 );
		$best = mb_substr( $text, $start, $max_chars );
		return trim( preg_replace( '/\s+/', ' ', $best ) );
	}

	/**
	 * Extract text near a keyword.
	 */
	private function extract_near_keyword( string $text, string $keyword, int $max_chars ): string {
		$pos = stripos( $text, $keyword );
		if ( $pos === false ) {
			return '';
		}
		$start = max( 0, $pos - 150 );
		$snippet = mb_substr( $text, $start, $max_chars );
		return trim( preg_replace( '/\s+/', ' ', $snippet ) );
	}

	/**
	 * Get all destination names supported.
	 */
	public function supported_destinations(): array {
		return array_keys( $this->destinations );
	}
}
