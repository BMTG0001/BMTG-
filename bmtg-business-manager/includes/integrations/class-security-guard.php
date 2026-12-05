<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security Guard — protects every page of the site.
 *
 * - IP-based rate limiting per endpoint
 * - Spam pattern detection on chat/message payloads
 * - User-agent and header analysis
 * - Attacker detection and redirect-back (route back to referrer/source)
 * - Blocklist/allowlist support via options
 * - Lightweight, runs early via 'init' so it guards all front-end pages
 */
class Security_Guard {

	public const OPTION_BLOCKED_IPS = 'bmtg_security_blocked_ips';
	public const OPTION_RATE_LIMIT = 'bmtg_security_rate_limit';
	public const OPTION_BLOCKED_UAS = 'bmtg_security_blocked_uas';
	public const MAX_REQUESTS_PER_MINUTE = 30;
	public const MAX_CHAT_MESSAGES_PER_MINUTE = 10;
	public const BLOCK_DURATION_SECONDS = 3600; // 1 hour

	/** @var array<string,mixed> */
	private $config = array();

	/** @var bool */
	private $is_blocked = false;
	/** @var string|null */
	private $block_reason = null;

	public function __construct( array $config = array() ) {
		$this->config = array_merge( array(
			'enabled'          => true,
			'block_attackers'  => true,
			'redirect_back'    => true,
			'log_events'       => true,
		), $config );
	}

	/**
	 * Entry point — called on 'init' with high priority so it guards pages early.
	 * Returns true if the request should continue, false if it should be stopped/redirected.
	 */
	public function guard(): bool {
		if ( ! $this->config['enabled'] ) {
			return true;
		}

		$ip = $this->get_client_ip();
		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
		$uri = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );

		// Never block WordPress admin / login areas (they have their own protection).
		if ( strpos( $uri, '/wp-admin/' ) === 0 || strpos( $uri, '/wp-login.php' ) === 0 || strpos( $uri, '/xmlrpc.php' ) === 0 ) {
			// Still apply rate limiting on admin, but skip attack-pattern block for these paths.
			if ( ! $this->check_rate_limit( 'page_' . $ip, self::MAX_REQUESTS_PER_MINUTE, 60 ) ) {
				$this->is_blocked = true;
				$this->block_reason = 'rate_limited';
				if ( $this->config['block_attackers'] ) {
					$this->route_attacker_back();
				}
				return false;
			}
			return true;
		}

		// 1. Check IP blocklist.
		if ( $this->is_ip_blocked( $ip ) ) {
			$this->is_blocked = true;
			$this->block_reason = 'ip_blocked';
			if ( $this->config['block_attackers'] ) {
				$this->route_attacker_back();
			}
			return false;
		}

		// 2. Check blocked user-agents (bots/scrapers/attack tools).
		if ( $this->is_ua_blocked( $ua ) ) {
			$this->is_blocked = true;
			$this->block_reason = 'ua_blocked';
			if ( $this->config['block_attackers'] ) {
				$this->route_attacker_back();
			}
			return false;
		}

		// 3. Rate limiting — general page requests.
		if ( ! $this->check_rate_limit( 'page_' . $ip, self::MAX_REQUESTS_PER_MINUTE, 60 ) ) {
			$this->is_blocked = true;
			$this->block_reason = 'rate_limited';
			$this->maybe_auto_block_ip( $ip, 'rate_limit' );
			if ( $this->config['block_attackers'] ) {
				$this->route_attacker_back();
			}
			return false;
		}

		// 4. Detect common attack patterns in URI / query / headers.
		if ( $this->detect_attack_pattern( $uri, $_SERVER['QUERY_STRING'] ?? '', $_SERVER['HTTP_REFERER'] ?? '' ) ) {
			$this->is_blocked = true;
			$this->block_reason = 'attack_pattern';
			$this->maybe_auto_block_ip( $ip, 'attack' );
			if ( $this->config['block_attackers'] ) {
				$this->route_attacker_back();
			}
			return false;
		}

		// 5. Chat-specific rate limiting (handled in REST layer too, but early guard helps).
		if ( strpos( $uri, '/bmtg/v1/chatbot/' ) !== false ) {
			if ( ! $this->check_rate_limit( 'chat_' . $ip, self::MAX_CHAT_MESSAGES_PER_MINUTE, 60 ) ) {
				$this->is_blocked = true;
				$this->block_reason = 'chat_rate_limited';
				$this->maybe_auto_block_ip( $ip, 'chat_spam' );
				if ( $this->config['block_attackers'] ) {
					$this->route_attacker_back();
				}
				return false;
			}
		}

		return true;
	}

	/**
	 * Scan a chat/message payload for spam and attack content.
	 * Returns array('ok'=>bool, 'reason'=>string|null).
	 */
	public function scan_message( string $message, string $ip ): array {
		if ( ! $this->config['enabled'] ) {
			return array( 'ok' => true );
		}

		$t = mb_strtolower( $message );

		// Spam patterns.
		$spam_patterns = array(
			'/viagra|cialis|casino|poker|bitcoin|crypto|loan|credit|debt|insurance|mortgage|pharmacy|cialis|xanax|ambien|tramadol/i',
			'/http[s]?:\/\/[^\s]+\.(ru|cn|top|xyz|bid|win|loan|date|review|stream|download)\b/i',
			'/^(.)\1{5,}/', // repeated characters
			'/<script|javascript:|on\w+\s*=|eval\(|base64_decode/i',
			'/union\s+select|drop\s+table|insert\s+into|delete\s+from|--|#|;\s*drop/i', // SQL injection hints
			/'\s*or\s+['"]?1['"]?\s*=\s*['"]?1/i, // classic SQLi
			'/\.\.\/\.\.\//', // path traversal
		);

		foreach ( $spam_patterns as $pattern ) {
			if ( preg_match( $pattern, $t ) ) {
				$this->maybe_auto_block_ip( $ip, 'spam_message' );
				return array( 'ok' => false, 'reason' => 'spam_detected' );
			}
		}

		// Length sanity.
		if ( mb_strlen( $message ) > 2000 ) {
			return array( 'ok' => false, 'reason' => 'message_too_long' );
		}

		// URL flood in a single message.
		if ( substr_count( $message, 'http' ) > 3 ) {
			return array( 'ok' => false, 'reason' => 'url_flood' );
		}

		return array( 'ok' => true );
	}

	/**
	 * Check if an IP is currently blocked.
	 */
	public function is_ip_blocked( string $ip ): bool {
		$blocked = (array) get_option( self::OPTION_BLOCKED_IPS, array() );
		if ( ! isset( $blocked[$ip] ) ) {
			return false;
		}
		$record = $blocked[$ip];
		if ( ! is_array( $record ) ) {
			return true;
		}
		$blocked_at = (int) ( $record['at'] ?? 0 );
		$reason = (string) ( $record['reason'] ?? '' );
		if ( time() - $blocked_at > self::BLOCK_DURATION_SECONDS ) {
			// Block expired — auto-clean.
			unset( $blocked[$ip] );
			update_option( self::OPTION_BLOCKED_IPS, $blocked );
			return false;
		}
		return true;
	}

	/**
	 * Check if a user-agent is blocked.
	 */
	public function is_ua_blocked( string $ua ): bool {
		$blocked_uas = (array) get_option( self::OPTION_BLOCKED_UAS, array() );
		if ( empty( $blocked_uas ) ) {
			return false;
		}
		$ua_l = mb_strtolower( $ua );
		foreach ( $blocked_uas as $pattern ) {
			if ( stripos( $ua_l, mb_strtolower( (string) $pattern ) ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Manually block an IP (admin action).
	 */
	public function block_ip( string $ip, string $reason = 'manual' ): void {
		$blocked = (array) get_option( self::OPTION_BLOCKED_IPS, array() );
		$blocked[$ip] = array( 'at' => time(), 'reason' => $reason );
		update_option( self::OPTION_BLOCKED_IPS, $blocked );
		$this->log( 'ip_blocked', $ip, $reason );
	}

	/**
	 * Unblock an IP.
	 */
	public function unblock_ip( string $ip ): void {
		$blocked = (array) get_option( self::OPTION_BLOCKED_IPS, array() );
		unset( $blocked[$ip] );
		update_option( self::OPTION_BLOCKED_IPS, $blocked );
	}

	/**
	 * Get list of blocked IPs.
	 */
	public function get_blocked_ips(): array {
		return (array) get_option( self::OPTION_BLOCKED_IPS, array() );
	}

	/**
	 * Auto-block an IP after repeated violations.
	 */
	private function maybe_auto_block_ip( string $ip, string $reason ): void {
		$blocked = (array) get_option( self::OPTION_BLOCKED_IPS, array() );
		if ( isset( $blocked[$ip] ) ) {
			return; // already blocked
		}
		// Count recent violations via transient.
		$key = 'bmtg_sec_viol_' . md5( $ip );
		$count = (int) get_transient( $key );
		$count++;
		set_transient( $key, $count, 3600 );
		if ( $count >= 5 ) {
			$this->block_ip( $ip, 'auto_' . $reason );
		}
	}

	/**
	 * Rate limit check using transients.
	 */
	private function check_rate_limit( string $key, int $max, int $window ): bool {
		$k = 'bmtg_rl_' . md5( $key );
		$v = (int) get_transient( $k );
		if ( $v >= $max ) {
			return false;
		}
		set_transient( $k, $v + 1, $window );
		return true;
	}

	/**
	 * Detect common attack patterns in URI / query / referer.
	 */
	private function detect_attack_pattern( string $uri, string $query, string $referer ): bool {
		$combined = $uri . ' ' . $query . ' ' . $referer;
		$patterns = array(
			'/(\.\.\/){2,}/', // path traversal
			'/<script|<iframe|<object|<embed/i', // XSS tags
			'/eval\(|base64_decode|system\(|exec\(|passthru|shell_exec/i', // PHP functions
			'/union\s+select|drop\s+table|insert\s+into|delete\s+from|update\s+set/i', // SQL
			'/wp-admin|wp-login|xmlrpc|wp-config|\.env|\.git/i', // sensitive paths
			'/etc\/passwd|proc\/self\/environ|/etc\/shadow/i', // Linux files
			'/cmd=|exec=|shell=|root=/i', // command injection
		);
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $combined ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Route the attacker back to their source (referrer) or home.
	 * Stops further execution.
	 */
	private function route_attacker_back(): void {
		$referer = $_SERVER['HTTP_REFERER'] ?? '';
		if ( $this->config['redirect_back'] && $referer !== '' && $this->is_safe_url( $referer ) ) {
			wp_safe_redirect( $referer );
		} else {
			wp_safe_redirect( home_url( '/' ) );
		}
		exit;
	}

	/**
	 * Basic open-redirect guard.
	 */
	private function is_safe_url( string $url ): bool {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$url_host = wp_parse_url( $url, PHP_URL_HOST );
		return $url_host !== false && $url_host === $host;
	}

	/**
	 * Get real client IP accounting for proxies.
	 */
	private function get_client_ip(): string {
		$headers = array( 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR' );
		foreach ( $headers as $h ) {
			if ( isset( $_SERVER[$h] ) && $_SERVER[$h] !== '' ) {
				$ips = explode( ',', $_SERVER[$h] );
				$ip = trim( $ips[0] );
				if ( $ip !== '' && $ip !== 'unknown' ) {
					return $ip;
				}
			}
		}
		return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
	}

	/**
	 * Log security event.
	 */
	private function log( string $event, string $ip, string $detail = '' ): void {
		if ( ! $this->config['log_events'] ) {
			return;
		}
		error_log( sprintf( '[BMTG Security Guard] %s | IP: %s | Detail: %s | Time: %s', $event, $ip, $detail, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Public accessor for middleware checks.
	 */
	public function is_blocked(): bool {
		return $this->is_blocked;
	}

	public function block_reason(): ?string {
		return $this->block_reason;
	}
}
