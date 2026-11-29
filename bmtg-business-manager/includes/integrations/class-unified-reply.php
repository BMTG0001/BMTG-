<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified reply engine (Section 3.8).
 * Normalizes inbound from website chat into a common shape.
 * One reply engine, one CRM link, one handover flow.
 */
class Unified_Reply {
	public const CHANNELS = array( 'website' );
	public const OPTION_KEY = 'bmtg_unified_reply_settings';

	public function defaults(): array {
		return array(
			'staff_away'         => false,
			'business_hours_start' => '09:00',
			'business_hours_end'   => '18:00',
			'business_timezone'    => 'UTC',
			'holding_timeout_min'  => 30,
			'holding_reply'        => 'Thanks for contacting BM Travel Group. Our team is away right now and will reply as soon as possible.',
			'needs_human_flag'     => true,
		);
	}

	public function settings(): array {
		$opts = get_option( self::OPTION_KEY, array() );
		return is_array( $opts ) ? array_merge( $this->defaults(), $opts ) : $this->defaults();
	}

	/**
	 * Normalize an inbound message into a common shape.
	 * @return array{channel,thread_id,contact_id,text,media,received_at}
	 */
	public function normalize( string $channel, array $raw ): array {
		return array(
			'channel'      => $channel,
			'thread_id'    => $raw['thread_id'] ?? $raw['conversation_id'] ?? $raw['sender'] ?? $raw['from'] ?? '',
			'contact_id'   => $raw['contact_id'] ?? $raw['sender'] ?? $raw['from'] ?? '',
			'text'         => trim( wp_strip_all_tags( (string) ( $raw['text'] ?? $raw['message'] ?? $raw['body'] ?? '' ) ) ),
			'media'        => $raw['media'] ?? null,
			'received_at'  => $raw['received_at'] ?? gmdate( 'c' ),
		);
	}

	/**
	 * Check if we're within the messaging window.
	 * Website: always open.
	 * @return array{in_window:bool,reason:string}
	 */
	public function in_messaging_window( string $channel, string $thread_id ): array {
		if ( $channel === 'website' ) {
			return array( 'in_window' => true, 'reason' => 'website_always_open' );
		}
		return array( 'in_window' => false, 'reason' => 'unsupported_channel' );
	}

	/**
	 * Check staff availability (business hours + manual away switch).
	 * @return array{available:bool,reason:string}
	 */
	public function staff_available(): array {
		$s = $this->settings();
		if ( ! empty( $s['staff_away'] ) ) {
			return array( 'available' => false, 'reason' => 'staff_away_manual' );
		}
		$tz = new \DateTimeZone( $s['business_timezone'] ?? 'UTC' );
		$now = new \DateTime( 'now', $tz );
		$start = \DateTime::createFromFormat( 'H:i', $s['business_hours_start'] ?? '09:00', $tz );
		$end   = \DateTime::createFromFormat( 'H:i', $s['business_hours_end'] ?? '18:00', $tz );
		if ( $start === false || $end === false ) {
			return array( 'available' => false, 'reason' => 'invalid_hours' );
		}
		$start->setDate( $now->format( 'Y' ), $now->format( 'm' ), $now->format( 'd' ) );
		$end->setDate( $now->format( 'Y' ), $now->format( 'm' ), $now->format( 'd' ) );
		if ( $now >= $start && $now < $end ) {
			return array( 'available' => true, 'reason' => 'within_business_hours' );
		}
		return array( 'available' => false, 'reason' => 'outside_business_hours' );
	}

	/**
	 * Determine the handling path for an inbound message.
	 * @return array{use_bot:bool,use_human:bool,flag_needs_human:bool,holding:bool,reason:string}
	 */
	public function route( string $channel, string $thread_id ): array {
		$window = $this->in_messaging_window( $channel, $thread_id );
		$staff  = $this->staff_available();

		if ( $staff['available'] && $window['in_window'] ) {
			return array( 'use_bot' => true, 'use_human' => true, 'flag_needs_human' => false, 'holding' => false, 'reason' => 'bot_and_human_available' );
		}
		if ( $window['in_window'] && ! $staff['available'] ) {
			return array( 'use_bot' => true, 'use_human' => false, 'flag_needs_human' => true, 'holding' => false, 'reason' => 'bot_only_no_human' );
		}
		return array( 'use_bot' => true, 'use_human' => false, 'flag_needs_human' => true, 'holding' => false, 'reason' => 'fallback_bot' );
	}

	/**
	 * Get holding reply text.
	 */
	public function holding_reply(): string {
		return (string) ( $this->settings()['holding_reply'] ?? '' );
	}

	/**
	 * Find conversation post ID by channel + thread/sender ID.
	 */
	private function find_conversation_by_thread( string $channel, string $thread_id ): ?int {
		$key = '_bmtg_website_sender';
		$q = new \WP_Query( array(
			'post_type' => 'bmtg_chat_conv',
			'post_status' => 'private',
			'meta_query' => array(
				array( 'key' => $key, 'value' => $thread_id ),
				array( 'key' => '_bmtg_context', 'value' => 'public_website' ),
			),
			'fields' => 'ids',
			'posts_per_page' => 1,
		) );
		if ( ! empty( $q->posts[0] ) ) {
			return (int) $q->posts[0];
		}
		return null;
	}
}
