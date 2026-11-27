<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * Auto topic suggestion engine (Section 3.1 AUTO).
 * Inputs: existing published pages, keyword-volume connector (behind interface),
 * destination × experience × segment matrix. Never auto-publishes without approval.
 */
class Content_Topic_Engine {
	private Registry $registry;
	private Config $config;
	private Audit $audit;

	public function __construct( Registry $registry, Config $config, Audit $audit ) {
		$this->registry = $registry;
		$this->config   = $config;
		$this->audit    = $audit;
	}

	/**
	 * Generate topic suggestions and insert them into the queue.
 * @return array{ok:bool,suggested:int,topics:array,error?:string}
	 */
	public function suggest(): array {
		global $wpdb;
		$table = Content_Migrations::table_topic_queue();

		$candidates = $this->build_candidate_matrix();
		$scored = array();

		// Get existing coverage (published pages/posts titles) to penalize duplicates.
		$existing = $this->get_existing_coverage();

		foreach ( $candidates as $candidate ) {
			$score = $this->score_candidate( $candidate, $existing );
			if ( $score > 0 ) {
				$scored[] = array(
					'topic' => $candidate['title'],
					'score' => $score,
					'source'=> 'auto',
					'status'=> 'queued',
				);
			}
		}

		// Sort by score desc, take top N.
		usort( $scored, function( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		$top = array_slice( $scored, 0, 20 );

		$inserted = 0;
		$now = current_time( 'mysql', true );
		foreach ( $top as $t ) {
			// Avoid exact duplicates already in queue.
			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE topic = %s AND status = 'queued' LIMIT 1",
				$t['topic']
			) );
			if ( $exists !== null ) {
				continue;
			}
			$wpdb->insert(
				$table,
				array(
					'topic'     => $t['topic'],
					'score'     => $t['score'],
					'source'    => 'auto',
					'status'    => 'queued',
					'created_at'=> $now,
				),
				array( '%s', '%s', '%s', '%s', '%s' )
			);
			$inserted++;
		}

		$this->audit->log( 'content', 'topics_suggest', null, 'ok', 'inserted:' . $inserted );

		return array(
			'ok'       => true,
			'suggested'=> $inserted,
			'topics'   => $top,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Candidate matrix                                                   */
	/* ------------------------------------------------------------------ */

	private function build_candidate_matrix(): array {
		$destinations = array( 'India', 'Nepal', 'Bhutan', 'Sri Lanka' );
		$experiences  = array( 'heritage', 'wildlife', 'wellness', 'adventure', 'culinary', 'luxury' );
		$segments     = array( 'families', 'couples', 'solo travellers', 'seniors' );

		$candidates = array();
		foreach ( $destinations as $dest ) {
			foreach ( $experiences as $exp ) {
				foreach ( $segments as $seg ) {
					$candidates[] = array(
						'title'   => "Bespoke {$exp} journey in {$dest} for {$seg}",
						'dest'    => $dest,
						'exp'     => $exp,
						'seg'     => $seg,
					);
				}
			}
		}
		return $candidates;
	}

	/* ------------------------------------------------------------------ */
	/* Scoring                                                            */
	/* ------------------------------------------------------------------ */

	private function score_candidate( array $candidate, array $existing ): float {
		$score = 0.0;

		// Base demand score (mock: destination × experience popularity).
		$demand = array(
			'India' => 30, 'Nepal' => 20, 'Bhutan' => 15, 'Sri Lanka' => 15,
			'heritage' => 25, 'wildlife' => 20, 'wellness' => 15, 'adventure' => 20, 'culinary' => 10, 'luxury' => 15,
			'families' => 20, 'couples' => 20, 'solo travellers' => 15, 'seniors' => 10,
		);
		$score += $demand[ $candidate['dest'] ] ?? 10;
		$score += $demand[ $candidate['exp'] ] ?? 10;
		$score += $demand[ $candidate['seg'] ] ?? 10;

		// Penalize duplicates: if existing coverage already exists, reduce score.
		$title_lower = strtolower( $candidate['title'] );
		foreach ( $existing as $existing_title ) {
			if ( stripos( $existing_title, $candidate['dest'] ) !== false && stripos( $existing_title, $candidate['exp'] ) !== false ) {
				$score -= 25; // strong penalty for duplicate coverage
			}
		}

		// Link value to money pages: destinations with more commercial intent score higher.
		if ( in_array( $candidate['dest'], array( 'India', 'Nepal' ), true ) ) {
			$score += 10;
		}

		return max( 0.0, round( $score, 4 ) );
	}

	private function get_existing_coverage(): array {
		$titles = array();
		$posts = get_posts( array(
			'post_type' => array( 'page', 'post' ),
			'post_status' => 'publish',
			'numberposts' => 100,
			'fields' => 'ids',
		) );
		foreach ( $posts as $id ) {
			$titles[] = get_the_title( $id );
		}
		return $titles;
	}
}
