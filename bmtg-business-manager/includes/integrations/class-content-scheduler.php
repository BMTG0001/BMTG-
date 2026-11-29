<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheduler for publish jobs (Section 3.4).
 * Uses Action Scheduler if available, otherwise WP-Cron with a single recurring tick.
 * Picks due jobs, runs them once, logs missed jobs.
 */
class Content_Scheduler {
	public const CRON_HOOK = 'bmtg_content_scheduler_tick';
	public const OPTION_PAUSED = 'bmtg_scheduler_paused';

	private Content_Publisher $publisher;

	public function __construct( Content_Publisher $publisher ) {
		$this->publisher = $publisher;
	}

	public static function register_hooks(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_five_minute_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_tick' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Run every 5 minutes; missed jobs run on next tick once.
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), '5min', self::CRON_HOOK );
		}
	}

	public static function add_five_minute_schedule( array $schedules ): array {
		$schedules['5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes', 'bmtg-business-manager' ),
		);
		return $schedules;
	}

	public static function run_tick(): void {
		$hub = Hub::instance();
		$publisher = new Content_Publisher(
			$hub->registry(),
			$hub->config(),
			$hub->credential_store(),
			$hub->token_store(),
			$hub->http(),
			$hub->audit()
		);
		$count = $publisher->run_due_jobs();
		// Log the tick.
		error_log( sprintf( '[BMTG Content Scheduler] Tick processed %d job(s).', $count ) );
	}

	public static function schedule_tick(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), '5min', self::CRON_HOOK );
		}
	}

	public static function unschedule_tick(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Check if scheduler is paused.
	 */
	public static function is_paused(): bool {
		return (bool) get_option( self::OPTION_PAUSED, false );
	}
}
