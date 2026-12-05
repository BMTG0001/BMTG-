<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public Website Chatbot module — redesigned for progressive, research-backed
 * travel assistance for India, Nepal, Bhutan, and Sri Lanka.
 *
 * Design principles:
 *   - One question at a time; never overwhelm the visitor.
 *   - Research-backed responses from the published website; sources never revealed.
 *   - PDF itinerary generation on request, with preview/download.
 *   - Form capture or contact-us redirection for sales handoff.
 *   - Persistent conversation storage; survives page reloads until cache cleared.
 *   - Security integration: every message scanned for spam/attacks.
 */
class Chatbot {

	public const OPTION_KEY = 'bmtg_chatbot_settings';
	public const CONVERSATION_CPT = 'bmtg_chat_conv';
	public const CRON_RETENTION = 'bmtg_chatbot_retention_cleanup';

	// Progressive disclosure stages.
	const STAGE_GREETING   = 'greeting';
	const STAGE_DESTINATION = 'destination';
	const STAGE_DURATION    = 'duration';
	const STAGE_TRAVELLERS  = 'travellers';
	const STAGE_INTERESTS   = 'interests';
	const STAGE_OFFER_PDF   = 'offer_pdf';
	const STAGE_COMPLETE    = 'complete';

	private Hub $hub;
	private ?Research_Assistant $research = null;
	private ?Security_Guard $security = null;

	public function __construct( Hub $hub ) {
		$this->hub = $hub;
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_storage' ), 5 );
		add_shortcode( 'bmtg_chatbot', array( $this, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_footer', array( $this, 'maybe_auto_inject' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( self::CRON_RETENTION, array( $this, 'run_retention_cleanup' ) );
		if ( ! wp_next_scheduled( self::CRON_RETENTION ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_RETENTION );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Storage / CPT                                                      */
	/* ------------------------------------------------------------------ */

	public function register_storage(): void {
		register_post_type( self::CONVERSATION_CPT, array(
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
			'label'        => 'BMTG Chat Conversations',
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                           */
	/* ------------------------------------------------------------------ */

	public function defaults(): array {
		return array(
			'enabled'              => false,
			'auto_inject'          => false,
			'excluded_pages'       => array(),
			'greeting'             => "Welcome to BM Travel Group. How may I assist with your journey through India, Nepal, Bhutan, or Sri Lanka?",
			'operating_hours'      => '',
			'fallback_message'     => "I’m unable to assist with that right now. I can connect you with our team if you would like.",
			'handover_message'     => "A member of our BM Travel Group team will assist you shortly.",
			'model_groq'           => 'llama-3.3-70b-versatile',
			'model_openrouter'     => 'openai/gpt-4o-mini',
			'knowledge'            => array(),
			'retention_days'       => 90,
			'require_consent'      => true,
			'business_name'        => 'BM Travel Group',
			'business_address'     => '',
			'logo_url'             => '',
			'contact_email'        => '',
			'lead_notify_email'    => '',
			'contact_phone'        => '',
			'contact_page_url'     => home_url( '/contact' ),
			'quick_questions'      => array(
				'What services do you offer?',
				'Plan a journey to India, Nepal, Bhutan, or Sri Lanka',
				'Tell me about your destinations',
				'Help me create an itinerary',
				'How can I contact your team?',
			),
			'ui_header_bg'         => '#075e54',
			'ui_header_accent'     => '#128c7e',
			'ui_chat_bg'           => '#ece5dd',
			'ui_incoming_bg'       => '#ffffff',
			'ui_outgoing_bg'       => '#ffffff',
			'ui_accent'            => '#25d366',
			'ui_text_color'        => '#111b21',
			'ui_muted_color'       => '#667781',
			'ui_tick_color'        => '#53bdeb',
			'ui_surface_bg'        => '#f0f2f5',
			'ui_header_title'      => 'BM Travel Group Chat',
			'ui_header_tagline'    => '',
			'ui_launcher_label'    => 'Chat with us',
			'ui_launcher_bottom'   => '90',
			'ui_icon_url'          => '',
			'ui_font_family'       => 'inherit',
			'ui_font_size'         => '14.5',
			'ui_headline_size'     => '15',
			'ui_tagline_size'      => '12',
			'ui_timestamp_size'    => '11',
			'ui_button_bg'         => '#128c7e',
			'ui_button_text'       => '#ffffff',
			'ui_button_font_size'  => '13',
			'ui_button_radius'     => '18',
			'canva_itinerary_enabled'      => false,
			'canva_itinerary_template_id'  => '',
			'canva_itinerary_design_type'  => 'doc',
		);
	}

	public function settings(): array {
		$opts = get_option( self::OPTION_KEY, array() );
		return is_array( $opts ) ? array_merge( $this->defaults(), $opts ) : $this->defaults();
	}

	/* ------------------------------------------------------------------ */
	/* Helpers: Research + Security                                       */
	/* ------------------------------------------------------------------ */

	private function research(): Research_Assistant {
		if ( $this->research === null ) {
			$this->research = new Research_Assistant();
		}
		return $this->research;
	}

	private function security(): Security_Guard {
		if ( $this->security === null ) {
			$this->security = new Security_Guard();
		}
		return $this->security;
	}

	/* ------------------------------------------------------------------ */
	/* Assets / Shortcode                                                 */
	/* ------------------------------------------------------------------ */

	public function register_assets(): void {
		wp_register_style( 'bmtg-chatbot-widget', BMTG_PLUGIN_URL . 'admin/integrations/css/chatbot-widget.css', array(), BMTG_VERSION );
		wp_register_script( 'bmtg-chatbot-widget', BMTG_PLUGIN_URL . 'admin/integrations/js/chatbot-widget.js', array(), BMTG_VERSION, true );
	}

	private function should_render(): bool {
		if ( is_admin() ) return false;
		$s = $this->settings();
		if ( empty( $s['enabled'] ) ) return false;
		if ( is_singular() ) {
			$id = (string) get_queried_object_id();
			if ( in_array( $id, array_map( 'strval', (array) $s['excluded_pages'] ), true ) ) return false;
		}
		return true;
	}

	public function enqueue_widget(): void {
		if ( ! $this->should_render() ) return;
		wp_enqueue_style( 'bmtg-chatbot-widget' );
		wp_enqueue_script( 'bmtg-chatbot-widget' );
		$s = $this->settings();
		$ui = $this->ui_settings( $s );
		$inline = $this->ui_inline_css( $ui );
		if ( $inline ) {
			wp_add_inline_style( 'bmtg-chatbot-widget', $inline );
		}
		$quick = array_values( array_filter( array_map( 'strval', (array) ( $s['quick_questions'] ?? array() ) ) ) );
		wp_localize_script( 'bmtg-chatbot-widget', 'BMTGChatbot', array(
			'restUrl'          => esc_url_raw( rest_url( 'bmtg/v1/chatbot' ) ),
			'nonce'            => wp_create_nonce( 'wp_rest' ),
			'greeting'         => $s['greeting'],
			'operatingHours'   => '',
			'handoverMessage'  => $s['handover_message'],
			'requireConsent'   => ! empty( $s['require_consent'] ),
			'contactPageUrl'   => esc_url( $s['contact_page_url'] ?? home_url( '/contact' ) ),
			'contactEmail'     => sanitize_email( $s['contact_email'] ?? '' ),
			'ui'               => $ui,
			'quickQuestions'   => $quick,
			'canvaItinerary'   => ! empty( $s['canva_itinerary_enabled'] ),
		) );
	}

	public function ui_settings( array $s ): array {
		return array(
			'headerBg'       => $s['ui_header_bg'] ?? '#075e54',
			'headerAccent'   => $s['ui_header_accent'] ?? '#128c7e',
			'chatBg'         => $s['ui_chat_bg'] ?? '#ece5dd',
			'incomingBg'     => $s['ui_incoming_bg'] ?? '#ffffff',
			'outgoingBg'     => $s['ui_outgoing_bg'] ?? '#ffffff',
			'accent'         => $s['ui_accent'] ?? '#25d366',
			'textColor'      => $s['ui_text_color'] ?? '#111b21',
			'mutedColor'     => $s['ui_muted_color'] ?? '#667781',
			'tickColor'      => $s['ui_tick_color'] ?? '#53bdeb',
			'surfaceBg'      => $s['ui_surface_bg'] ?? '#f0f2f5',
			'headerTitle'    => $s['ui_header_title'] ?? 'BM Travel Group',
			'headerTagline'  => $s['ui_header_tagline'] ?? 'Concierge · bmtravelgroup.com',
			'launcherLabel'  => $s['ui_launcher_label'] ?? 'Chat with us',
			'launcherBottom' => $s['ui_launcher_bottom'] ?? '90',
			'iconUrl'        => $s['ui_icon_url'] ?? '',
			'fontFamily'     => $s['ui_font_family'] ?? 'inherit',
			'fontSize'       => $s['ui_font_size'] ?? '14.5',
			'headlineSize'   => $s['ui_headline_size'] ?? '15',
			'taglineSize'    => $s['ui_tagline_size'] ?? '12',
			'timestampSize'  => $s['ui_timestamp_size'] ?? '11',
			'buttonBg'       => $s['ui_button_bg'] ?? '#128c7e',
			'buttonText'     => $s['ui_button_text'] ?? '#ffffff',
			'buttonFontSize' => $s['ui_button_font_size'] ?? '13',
			'buttonRadius'   => $s['ui_button_radius'] ?? '18',
		);
	}

	private function ui_inline_css( array $ui ): string {
		$font = ( $ui['fontFamily'] === 'inherit' || $ui['fontFamily'] === '' ) ? 'inherit' : $ui['fontFamily'];
		$vars = array(
			'--bmtg-header'         => $ui['headerBg'],
			'--bmtg-header-accent'  => $ui['headerAccent'],
			'--bmtg-chat-bg'        => $ui['chatBg'],
			'--bmtg-in'             => $ui['incomingBg'],
			'--bmtg-out'            => $ui['outgoingBg'],
			'--bmtg-accent'         => $ui['accent'],
			'--bmtg-text'           => $ui['textColor'],
			'--bmtg-muted'          => $ui['mutedColor'],
			'--bmtg-tick'           => $ui['tickColor'],
			'--bmtg-surface'        => $ui['surfaceBg'],
			'--bmtg-font-family'    => $font,
			'--bmtg-font-size'      => $ui['fontSize'] . 'px',
			'--bmtg-headline-size'  => $ui['headlineSize'] . 'px',
			'--bmtg-tagline-size'   => $ui['taglineSize'] . 'px',
			'--bmtg-timestamp-size' => $ui['timestamp_size'] ?? $ui['timestampSize'] . 'px',
			'--bmtg-button-bg'      => $ui['buttonBg'],
			'--bmtg-button-text'    => $ui['buttonText'],
			'--bmtg-button-font-size'=> $ui['buttonFontSize'] . 'px',
			'--bmtg-button-radius'  => $ui['buttonRadius'] . 'px',
		);
		$decl = '';
		foreach ( $vars as $k => $v ) {
			$decl .= $k . ':' . $v . ';';
		}
		$css = '.bmtg-chat-launcher,.bmtg-chat-panel{' . $decl . '}';
		$css .= '.bmtg-chat-panel{font-family:var(--bmtg-font-family,inherit);font-size:var(--bmtg-font-size,14.5px);}';
		$css .= '.bmtg-chat-launcher{font-family:var(--bmtg-font-family,inherit);}';
		$css .= '.bmtg-chat-header .bmtg-title{font-size:var(--bmtg-headline-size,15px);}';
		if ( empty( $ui['headerTagline'] ) ) {
			$css .= '.bmtg-chat-header .bmtg-sub{display:none !important;}';
		} else {
			$css .= '.bmtg-chat-header .bmtg-sub{font-size:var(--bmtg-tagline-size,12px);}';
		}
		$css .= '.bmtg-msg .bmtg-meta{font-size:var(--bmtg-timestamp-size,11px);}';
		$css .= '.bmtg-icon-btn,.bmtg-lead-form .bmtg-submit,.bmtg-quick{background:var(--bmtg-button-bg,#128c7e);color:var(--bmtg-button-text,#fff);font-size:var(--bmtg-button-font-size,13px);}';
		$css .= '.bmtg-icon-btn{border-radius:50%;}';
		$css .= '.bmtg-lead-form .bmtg-submit,.bmtg-quick{border-radius:var(--bmtg-button-radius,18px);}';
		$css .= '.bmtg-chat-header{background:var(--bmtg-header,#075e54);}';
		$css .= '.bmtg-chat-messages{background-color:var(--bmtg-chat-bg,#ece5dd);}';
		$css .= '.bmtg-msg.assistant,.bmtg-msg.user{background:var(--bmtg-in,#fff);color:var(--bmtg-text,#111b21);}';
		$css .= '.bmtg-msg .bmtg-ticks{color:var(--bmtg-tick,#53bdeb);}';
		$css .= '.bmtg-chat-input,.bmtg-quick-wrap{background:var(--bmtg-surface,#f0f2f5);}';
		$lb = isset( $ui['launcherBottom'] ) ? (int) $ui['launcherBottom'] : 90;
		if ( $lb < 0 ) $lb = 0; if ( $lb > 400 ) $lb = 400;
		$panel_bottom = $lb + 68;
		$panel_height = max( 300, 1000 - $panel_bottom - 22 );
		$css .= '.bmtg-chat-launcher{bottom:' . $lb . 'px !important;}';
		$css .= '.bmtg-chat-panel{bottom:' . $panel_bottom . 'px !important;height:min(620px,calc(100vh - ' . ($panel_bottom + 22) . 'px)) !important;}';
		$css .= '@media (max-width:480px){.bmtg-chat-launcher{bottom:' . $lb . 'px !important;}.bmtg-chat-panel{bottom:0 !important;height:100dvh !important;}}';
		if ( ! empty( $ui['iconUrl'] ) ) {
			$icon = esc_url_raw( (string) $ui['iconUrl'] );
			$css .= '.bmtg-chat-messages{--bmtg-watermark:url("' . $icon . '");}';
		}
		return $css;
	}

	public function shortcode( $atts = array() ): string {
		if ( ! $this->should_render() ) return '';
		$this->enqueue_widget();
		return '<div id="bmtg-chatbot-mount" data-bmtg-chatbot="1"></div>';
	}

	public function maybe_auto_inject(): void {
		$s = $this->settings();
		if ( empty( $s['enabled'] ) || empty( $s['auto_inject'] ) ) return;
		if ( ! $this->should_render() ) return;
		$this->enqueue_widget();
		echo '<div id="bmtg-chatbot-mount" data-bmtg-chatbot="1" data-auto="1"></div>';
	}

	/* ------------------------------------------------------------------ */
	/* REST Routes                                                        */
	/* ------------------------------------------------------------------ */

	public function register_routes(): void {
		$ns = 'bmtg/v1/chatbot';
		register_rest_route( $ns, '/session', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_session' ), 'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/message', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_message' ), 'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/lead', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_lead' ), 'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/handover', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_handover' ), 'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/itinerary-pdf', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_itinerary_pdf' ), 'permission_callback' => '__return_true',
		) );
		// Staff/admin inbox actions.
		register_rest_route( $ns, '/inbox/(?P<id>\d+)/reply', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_staff_reply' ), 'permission_callback' => array( $this, 'can_staff' ),
		) );
		register_rest_route( $ns, '/inbox/(?P<id>\d+)/assign', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_staff_assign' ), 'permission_callback' => array( $this, 'can_staff' ),
		) );
		register_rest_route( $ns, '/inbox/(?P<id>\d+)/return-ai', array(
			'methods' => 'POST', 'callback' => array( $this, 'rest_return_ai' ), 'permission_callback' => array( $this, 'can_staff' ),
		) );
	}

	public function can_staff(): bool { return current_user_can( 'edit_posts' ) || current_user_can( Activator::CAPABILITY ); }

	private function private_response( $data, int $status = 200 ): \WP_REST_Response {
		$res = new \WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $res;
	}

	private function rate_limit_ok( string $key, int $limit = 20, int $window = 60 ): bool {
		$k = 'bmtg_chat_rl_' . md5( $key );
		$v = (int) get_transient( $k );
		if ( $v >= $limit ) return false;
		set_transient( $k, $v + 1, $window );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Session                                                            */
	/* ------------------------------------------------------------------ */

	public function rest_session( \WP_REST_Request $req ): \WP_REST_Response {
		$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
		if ( ! $this->rate_limit_ok( 'session_' . $ip, 30, 300 ) ) {
			return $this->private_response( array( 'error' => 'Too many requests.' ), 429 );
		}
		$token = wp_generate_password( 32, false, false );
		$post_id = wp_insert_post( array(
			'post_type' => self::CONVERSATION_CPT, 'post_status' => 'private', 'post_title' => 'Chat ' . gmdate( 'c' ),
		), true );
		if ( is_wp_error( $post_id ) ) return $this->private_response( array( 'error' => 'Unable to start session.' ), 500 );
		update_post_meta( $post_id, '_bmtg_token_hash', wp_hash_password( $token ) );
		update_post_meta( $post_id, '_bmtg_messages', wp_json_encode( array() ) );
		update_post_meta( $post_id, '_bmtg_status', 'ai' );
		update_post_meta( $post_id, '_bmtg_context', 'public_website' );
		update_post_meta( $post_id, '_bmtg_consent', false );
		update_post_meta( $post_id, '_bmtg_created_at', gmdate( 'c' ) );
		update_post_meta( $post_id, '_bmtg_stage', self::STAGE_GREETING );
		update_post_meta( $post_id, '_bmtg_contact', wp_json_encode( array() ) );
		$this->dispatch_inbox_event( $post_id, 'conversation_started', array() );
		return $this->private_response( array( 'session_id' => $post_id, 'session_token' => $token ) );
	}

	private function get_conversation( \WP_REST_Request $req ) {
		$id = (int) $req->get_param( 'session_id' );
		$token = (string) $req->get_param( 'session_token' );
		if ( $id <= 0 || $token === '' ) return null;
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== self::CONVERSATION_CPT ) return null;
		$hash = (string) get_post_meta( $id, '_bmtg_token_hash', true );
		if ( ! $hash || ! wp_check_password( $token, $hash ) ) return null;
		if ( (string) get_post_meta( $id, '_bmtg_context', true ) !== 'public_website' ) return null;
		return $post;
	}

	/* ------------------------------------------------------------------ */
	/* Message Handler — Core Progressive Disclosure                      */
	/* ------------------------------------------------------------------ */

	public function rest_message( \WP_REST_Request $req ): \WP_REST_Response {
		$post = $this->get_conversation( $req );
		if ( ! $post ) return $this->private_response( array( 'error' => 'Invalid session.' ), 403 );

		// Security guard — scan message content for spam/attacks (REST-safe: no redirect).
		$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
		$guard = $this->security();
		$scan = $guard->scan_message( $text, $ip );
		if ( ! $scan['ok'] ) {
			$guard->maybe_auto_block_ip( $ip, $scan['reason'] ?? 'spam_message' );
			return $this->private_response( array( 'error' => 'Message not accepted.' ), 400 );
		}

		// REST-level rate limit (guard() handles page-level rate limiting on init).
		if ( ! $this->rate_limit_ok( 'msg_' . $ip . '_' . $post->ID, 20, 60 ) ) {
			return $this->private_response( array( 'error' => 'Too many messages. Please wait.' ), 429 );
		}

		$text = trim( wp_strip_all_tags( (string) $req->get_param( 'message' ) ) );
		if ( $text === '' || mb_strlen( $text ) > 2000 ) return $this->private_response( array( 'error' => 'Invalid message.' ), 400 );

		if ( preg_match('/https?:\/\//i', $text) && substr_count($text, 'http') > 2 ) {
			return $this->private_response( array( 'error' => 'Message rejected.' ), 400 );
		}

		$messages = json_decode( (string) get_post_meta( $post->ID, '_bmtg_messages', true ), true );
		if ( ! is_array( $messages ) ) $messages = array();
		$messages[] = array( 'role' => 'user', 'content' => $text, 'at' => gmdate( 'c' ) );
		update_post_meta( $post->ID, '_bmtg_messages', wp_json_encode( $messages ) );
		$this->dispatch_inbox_event( $post->ID, 'message', array( 'role' => 'user', 'content' => $text ) );

		// Background data collection.
		$this->extract_and_store_requirements( $post->ID, $text );

		$status = (string) get_post_meta( $post->ID, '_bmtg_status', true );
		if ( $status === 'staff' ) {
			return $this->private_response( array( 'reply' => null, 'status' => 'staff', 'notice' => 'A team member will reply here.' ) );
		}

		$stage = (string) get_post_meta( $post->ID, '_bmtg_stage', true );
		if ( $stage === '' ) { $stage = self::STAGE_GREETING; update_post_meta( $post->ID, '_bmtg_stage', $stage ); }

		// Generate AI reply with progressive disclosure logic.
		$reply = $this->generate_reply( $messages, $post->ID, $stage, $text );

		// Attach Unsplash image if requested.
		$image = $this->maybe_attach_unsplash_image( $text, $messages );
		if ( ! $image && $this->user_wants_image( $text ) ) {
			$note = 'I am unable to display a photo right now. If you would like, I can share travel details or help plan a visit.';
			if ( $reply === '' || stripos( $reply, 'unable to display' ) === false ) {
				$reply = trim( $reply . "\n\n" . $note );
			}
		}

		// Canva itinerary (optional).
		$extra = array();
		$canva = $this->maybe_create_canva_itinerary( $text, $reply, $messages );
		if ( $canva ) {
			if ( ! empty( $canva['url'] ) ) {
				$reply = trim( $reply . "\n\n**Itinerary design (Canva):** " . $canva['url'] . "\nWould you like me to adjust the destinations or duration?" );
			} elseif ( ! empty( $canva['notice'] ) ) {
				$reply = trim( $reply . "\n\n" . $canva['notice'] );
			}
			$extra['canva'] = $canva;
		}

		// PDF itinerary generation.
		$pdf = $this->maybe_create_itinerary_pdf( $text, $messages, $post->ID, $stage );
		$pdf_url = is_array($pdf) ? (string)($pdf['pdf_url'] ?? '') : '';
		if ( $pdf_url ) {
			if ( stripos( $reply, $pdf_url ) === false && stripos( $reply, 'Download itinerary' ) === false ) {
				$reply = trim( $reply . "\n\n**Itinerary PDF (download/preview):** " . $pdf_url );
			}
		}

		// Safety filter — truthful about PDF delivery.
		$reply = $this->sanitize_email_claims( $reply, $pdf_url ?: null );

		$messages[] = array( 'role' => 'assistant', 'content' => $reply, 'at' => gmdate( 'c' ) );
		if ( $image ) {
			$messages[] = array( 'role' => 'assistant', 'content' => '[image]', 'at' => gmdate( 'c' ), 'image' => $image );
			$this->dispatch_inbox_event( $post->ID, 'inspiration_image', array( 'image' => $image, 'query' => $text ) );
		}
		update_post_meta( $post->ID, '_bmtg_messages', wp_json_encode( $messages ) );
		$this->dispatch_inbox_event( $post->ID, 'message', array( 'role' => 'assistant', 'content' => $reply ) );

		$out = array( 'reply' => $reply, 'status' => 'ai', 'image' => $image, 'stage' => $stage );
		if ( $canva ) $out['canva'] = $canva;
		if ( $pdf_url ) $out['pdf_url'] = $pdf_url;
		return $this->private_response( $out );
	}

	/* ------------------------------------------------------------------ */
	• Progressive Disclosure: determine what to ask next                  */
	/* ------------------------------------------------------------------ */

	private function generate_reply( array $messages, int $conversation_id, string $stage, string $latest_user_text ): string {
		$s = $this->settings();

		// Safety check.
		if ( $this->is_disallowed_request( $latest_user_text ) ) {
			$refusal = 'I can only assist with respectful travel planning for BM Travel Group destinations and services. If you wish, I can help you plan a journey in India, Nepal, Bhutan, or Sri Lanka.';
			$this->dispatch_inbox_event( $conversation_id, 'safety_refusal', array( 'reason' => 'policy' ) );
			return $refusal;
		}

		$contact_raw = get_post_meta( $conversation_id, '_bmtg_contact', true );
		$contact = is_array( json_decode( $contact_raw, true ) ) ? json_decode( $contact_raw, true ) : array();

		$has_dest = ! empty( $contact['destination'] );
		$has_dates = ! empty( $contact['dates'] ) || ! empty( $contact['days'] );
		$has_travellers = ! empty( $contact['travellers'] );
		$has_interests = ! empty( $contact['interests'] );

		// STAGE MACHINE — ask one question at a time.
		switch ( $stage ) {
			case self::STAGE_GREETING:
				update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_DESTINATION );
				return $this->greeting_reply( $s );

			case self::STAGE_DESTINATION:
				if ( $has_dest ) {
					update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_DURATION );
					return $this->ask_duration( $s, $contact );
				}
				// Extract destination if mentioned.
				if ( ! empty( $contact['destination'] ) ) {
					update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_DURATION );
					return $this->ack_destination_and_ask_duration( $s, $contact );
				}
				return $this->ask_destination( $s );

			case self::STAGE_DURATION:
				if ( $has_dates ) {
					update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_TRAVELLERS );
					return $this->ask_travellers( $s, $contact );
				}
				return $this->ask_duration_again( $s, $contact );

			case self::STAGE_TRAVELLERS:
				if ( $has_travellers ) {
					update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_INTERESTS );
					return $this->ask_interests( $s, $contact );
				}
				return $this->ask_travellers_again( $s, $contact );

			case self::STAGE_INTERESTS:
				if ( $has_interests ) {
					update_post_meta( $conversation_id, '_bmtg_stage', self::STAGE_OFFER_PDF );
					return $this->offer_pdf_or_form( $s, $contact );
				}
				return $this->ask_interests_again( $s, $contact );

			case self::STAGE_OFFER_PDF:
				// User already has enough context; respond helpfully and re-offer.
				return $this->offer_pdf_or_form( $s, $contact );

			case self::STAGE_COMPLETE:
			default:
				return $this->fallback_helpful( $s, $contact );
		}
	}

	private function greeting_reply( array $s ): string {
		return (string) ( $s['greeting'] ?? 'Welcome to BM Travel Group. How may I assist with your journey through India, Nepal, Bhutan, or Sri Lanka?' );
	}

	private function ask_destination( array $s ): string {
		$dests = implode( ', ', array_slice( $this->research()->supported_destinations(), 0, 4 ) );
		return "I’d be happy to help you plan a journey. Which destination are you considering — $dests?";
	}

	private function ack_destination_and_ask_duration( array $s, array $contact ): string {
		$dest = $contact['destination'];
		return "A journey to $dest sounds wonderful. For how many days or nights would you like to travel?";
	}

	private function ask_duration( array $s, array $contact ): string {
		$dest = ! empty( $contact['destination'] ) ? ' ' . $contact['destination'] : '';
		return "How many days or nights would you like to spend$dest?";
	}

	private function ask_duration_again( array $s, array $contact ): string {
		return "Could you please share how many days or nights you plan to travel?";
	}

	private function ask_travellers( array $s, array $contact ): string {
		$dest = ! empty( $contact['destination'] ) ? $contact['destination'] . ' ' : '';
		$dates = ! empty( $contact['dates'] ) ? 'around ' . $contact['dates'] . ' ' : '';
		return "Thank you. How many travellers will be joining the$dest$datesjourney?";
	}

	private function ask_travellers_again( array $s, array $contact ): string {
		return "How many travellers will be joining?";
	}

	private function ask_interests( array $s, array $contact ): string {
		$dest = ! empty( $contact['destination'] ) ? $contact['destination'] : 'your journey';
		return "What interests you most about $dest — heritage, culture, shopping, wildlife, wellness, or something else?";
	}

	private function ask_interests_again( array $s, array $contact ): string {
		return "Could you tell me your interests so I can tailor the suggestions?";
	}

	private function offer_pdf_or_form( array $s, array $contact ): string {
		$dest = ! empty( $contact['destination'] ) ? $contact['destination'] : 'your journey';
		$days = ! empty( $contact['days'] ) ? $contact['days'] . '-day' : '';
		$travellers = ! empty( $contact['travellers'] ) ? ' for ' . $contact['travellers'] . ' travellers' : '';

		$msg = "I can prepare a personalised itinerary for the$dest$days$travellers journey. Would you like me to create a downloadable PDF itinerary for you?";

		// Always offer form/contact as the next step for sales team.
		$contact_page = esc_url( $s['contact_page_url'] ?? home_url( '/contact' ) );
		$contact_email = sanitize_email( $s['contact_email'] ?? '' );

		$msg .= "\n\nIf you’d like our team to prepare a tailored quote, please fill in the details form or connect with us at " . $contact_page;
		if ( $contact_email !== '' ) {
			$msg .= " or email " . $contact_email;
		}
		$msg .= ".";

		return $msg;
	}

	private function fallback_helpful( array $s, array $contact ): string {
		return "Is there anything else I can help you with regarding your journey to India, Nepal, Bhutan, or Sri Lanka?";
	}

	/* ------------------------------------------------------------------ */
	/* Background Data Collection                                         */
	/* ------------------------------------------------------------------ */

	private function extract_and_store_requirements( int $conversation_id, string $text ): void {
		$existing = (string) get_post_meta( $conversation_id, '_bmtg_contact', true );
		$contact = is_array( json_decode( $existing, true ) ) ? json_decode( $existing, true ) : array();

		$t = mb_strtolower( trim( $text ) );
		$changed = false;

		// Destination.
		$known_dests = array( 'India','Nepal','Bhutan','Sri Lanka','Rajasthan','Kerala','Goa','Himalaya','Ladakh','Kashmir','Varanasi','Delhi','Jaipur','Mumbai','Kolkata','Kathmandu','Pokhara','Colombo','Kandy','Galle','Sigiriya','Thimphu','Paro','Punakha','Ranthambore','Taj Mahal','Agra','Chitwan','Lumbini','Phobjikha','Dochula' );
		if ( empty( $contact['destination'] ) ) {
			foreach ( $known_dests as $d ) {
				if ( stripos( $text, $d ) !== false ) { $contact['destination'] = $d; $changed = true; break; }
			}
		}

		// Days / duration.
		if ( empty( $contact['days'] ) && preg_match( '/\b(\d{1,2})\s*(day|days|night|nights)\b/i', $text, $m ) ) {
			$contact['days'] = (int) $m[1];
			$changed = true;
		}

		// Month / dates.
		if ( empty( $contact['dates'] ) ) {
			$months = array( 'january','february','march','april','may','june','july','august','september','october','november','december' );
			foreach ( $months as $mo ) {
				if ( stripos( $t, $mo ) !== false ) { $contact['dates'] = ucfirst( $mo ); $changed = true; break; }
			}
			if ( empty( $contact['dates'] ) && preg_match( '/\b\d{1,2}[/\-]\d{1,2}[/\-]\d{2,4}\b/', $text, $dm ) ) {
				$contact['dates'] = $dm[0];
				$changed = true;
			}
		}

		// Travellers.
		if ( empty( $contact['travellers'] ) && preg_match( '/\b(\d{1,2})\s*(pax|person|people|traveller|traveler|guest|guests)\b/i', $text, $p ) ) {
			$contact['travellers'] = (int) $p[1];
			$changed = true;
		}

		// Interests.
		$interest_keywords = array( 'heritage','culture','shopping','wildlife','wellness','luxury','safari','trekking','beach','temple','fort','palace','market','food','spa','adventure','romantic','honeymoon','family' );
		$found_interests = array();
		foreach ( $interest_keywords as $kw ) {
			if ( stripos( $t, $kw ) !== false ) $found_interests[] = $kw;
		}
		if ( ! empty( $found_interests ) ) {
			$prev = ! empty( $contact['interests'] ) ? (string) $contact['interests'] : '';
			$merged = array_unique( array_merge( $prev ? array( $prev ) : array(), $found_interests ) );
			$contact['interests'] = implode( ', ', $merged );
			$changed = true;
		}

		// Accumulate raw requirements.
		$reqs = ! empty( $contact['requirements'] ) ? (string) $contact['requirements'] : '';
		if ( $reqs !== '' ) $reqs .= '. ';
		$reqs .= trim( $text );
		$contact['requirements'] = mb_substr( $reqs, 0, 2000 );
		$changed = true;

		if ( $changed ) {
			$contact['updated_at'] = gmdate( 'c' );
			update_post_meta( $conversation_id, '_bmtg_contact', wp_json_encode( $contact ) );
			$this->dispatch_inbox_event( $conversation_id, 'requirements_updated', array( 'contact' => $contact ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* PDF Generation                                                     */
	/* ------------------------------------------------------------------ */

	private function maybe_create_itinerary_pdf( string $user_text, array $messages, int $conversation_id, string $stage ): ?array {
		$t = mb_strtolower( (string) $user_text );
		$wants_pdf = $this->user_wants_pdf( $user_text ) && preg_match('/\b(itinerary|plan|trip|journey|tour)\b/u', $t);
		$wants_create = (bool) preg_match('/\b(create|make|generate|draft|prepare|build|share|give|send)\b.{0,40}\b(itinerary|plan|day\s*by\s*day|trip\s*plan|travel\s*plan)\b|\b(itinerary|plan|day\s*by\s*day|trip\s*plan|travel\s*plan)\b/u', $t);
		if ( ! $wants_pdf && ! $wants_create ) return null;

		// Require at least destination + one more detail.
		$contact_raw = get_post_meta( $conversation_id, '_bmtg_contact', true );
		$contact = is_array( json_decode( $contact_raw, true ) ) ? json_decode( $contact_raw, true ) : array();
		if ( empty( $contact['destination'] ) ) return null;
		if ( empty( $contact['days'] ) && empty( $contact['dates'] ) && empty( $contact['travellers'] ) ) return null;

		try {
			if ( class_exists( '\\BMTG\\Integrations\\Itinerary' ) ) {
				$pdf = \BMTG\Integrations\Itinerary::generate_chat_pdf( $user_text, $conversation_id );
				if ( is_array($pdf) && ! empty($pdf['pdf_url']) ) return $pdf;
			}
		} catch ( \Throwable $e ) { return null; }
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Canva                                                              */
	/* ------------------------------------------------------------------ */

	private function maybe_create_canva_itinerary( string $user_text, string $reply, array $messages ): ?array {
		$s = $this->settings();
		if ( empty( $s['canva_itinerary_enabled'] ) ) return null;
		$text = trim( (string) $user_text );
		$t = mb_strtolower( $text );
		$explicit = (bool) preg_match('/\b(canva|create|make|generate|design|draft|prepare|build)\b.{0,40}\b(itinerary|plan|day\s*by\s*day|trip\s*plan|travel\s*plan|design)\b|\b(itinerary|plan|day\s*by\s*day|trip\s*plan|travel\s*plan)\b.{0,40}\b(in|on|with)\s+canva\b/u', $t);
		if ( ! $explicit ) return null;
		if ( mb_strlen( $text ) < 10 ) return null;
		$has_dest = (bool) preg_match('/\b(india|nepal|bhutan|sri lanka|taj|rajasthan|kerala|goa|himalaya|ladakh|kashmir|varanasi|delhi|jaipur|mumbai|kolkata|kathmandu|pokhara|colombo|kandy|galle|sigiriya|thimphu|paro|punakha)\b/i', $t);
		$has_days = (bool) preg_match('/\b\d+\s*(day|days|night|nights)\b/i', $t);
		if ( ! $has_dest && ! $has_days ) return null;
		try {
			if ( class_exists( '\\BMTG\\Integrations\\Itinerary' ) ) {
				$title = 'BM Travel Group Journey';
				if ( preg_match('/\b(india|nepal|bhutan|sri lanka|taj|rajasthan|kerala|himalaya|kathmandu|colombo)\b/i', $text, $m) ) {
					$title = 'BM Travel Group - ' . ucwords(strtolower($m[1])) . ' Journey';
				}
				$result = \BMTG\Integrations\Itinerary::create_canva_itinerary( $title, $text, $s['canva_itinerary_template_id'] ?? '' );
				if ( is_array($result) && empty($result['ok']) && empty($result['notice']) ) {
					$result['notice'] = 'I can prepare the itinerary details here. The Canva design link is not available right now, but I can share an itinerary PDF if you would like.';
				}
				return $result;
			}
		} catch ( \Throwable $e ) { return array( 'ok' => false, 'notice' => 'I can prepare the itinerary details here. The Canva design link is not available right now, but I can share an itinerary PDF if you would like.' ); }
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function user_wants_pdf( string $text ): bool {
		$t = mb_strtolower( $text );
		return (bool) preg_match('/\b(pdf|download|print|printable|save.*itinerary|itinerary.*(pdf|download|print))\b/u', $t);
	}

	private function user_wants_image( string $text ): bool {
		$t = mb_strtolower( $text );
		return (bool) preg_match('/\b(photo|photos|picture|pictures|image|images|show|see|look)\b/u', $t);
	}

	private function is_disallowed_request( string $text ): bool {
		$t = mb_strtolower( $text );
		$patterns = array( 'sex', 'sexual', 'nude', 'porn', 'escort', 'prostitut', 'rape', 'child abuse', 'minor', 'illegal', 'drugs', 'cocaine', 'heroin', 'weapon', 'bomb', 'kill', 'suicide', 'terror', 'hack', 'fraud', 'smuggl' );
		foreach ( $patterns as $p ) { if ( strpos( $t, $p ) !== false ) return true; }
		return false;
	}

	private function maybe_attach_unsplash_image( string $text, array $messages = array() ): ?array {
		if ( ! $this->user_wants_image( $text ) ) return null;
		$query = $this->extract_image_query( $text );
		if ( $query === '' ) {
			$query = $this->extract_recent_image_query( $messages );
		}
		if ( $query === '' ) return null;
		try {
			$client = Manager::client( 'unsplash', 'live' );
			$res = $client->search_photos( $query, 1, 1 );
			if ( ! empty( $res['body']['results'][0] ) && is_array( $res['body']['results'][0] ) ) {
				$p = $res['body']['results'][0];
				$url = $p['urls']['small'] ?? ($p['urls']['regular'] ?? null);
				if ( ! $url ) return null;
				$photographer = $p['user']['name'] ?? 'Unsplash';
				$link = $p['links']['html'] ?? 'https://unsplash.com';
				return array(
					'url' => $url,
					'alt' => $p['alt_description'] ?? $query,
					'credit' => 'Photo: ' . $photographer . ' / Unsplash',
					'source' => $link,
					'query' => $query,
				);
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		return null;
	}

	private function extract_recent_image_query( array $messages ): string {
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			$m = $messages[$i];
			if ( ( $m['role'] ?? '' ) !== 'user' ) continue;
			$q = $this->extract_image_query( (string) ( $m['content'] ?? '' ) );
			if ( $q !== '' ) return $q;
		}
		return '';
	}

	private function extract_image_query( string $text ): string {
		$t = trim( $text );
		if ( preg_match('/taj\s*mahal/i', $t) ) return 'Taj Mahal Agra';
		$clean = preg_replace('/\b(show|me|a|an|the|photo|photos|picture|pictures|image|images|of|please|can|you|see|look|i|want|to|did|didnot|didn\'t|not)\b/i', ' ', $t);
		$clean = trim(preg_replace('/\s+/', ' ', (string)$clean));
		if ($clean === '' || mb_strlen($clean) < 3) return '';
		return mb_substr($clean, 0, 80);
	}

	/* ------------------------------------------------------------------ */
	/* Lead / Handover / Staff                                            */
	/* ------------------------------------------------------------------ */

	public function rest_lead( \WP_REST_Request $req ): \WP_REST_Response {
		$post = $this->get_conversation( $req );
		if ( ! $post ) return $this->private_response( array( 'error' => 'Invalid session.' ), 403 );
		$consent = (bool) $req->get_param( 'consent' );
		if ( ! $consent ) return $this->private_response( array( 'error' => 'Explicit consent is required.' ), 400 );
		update_post_meta( $post->ID, '_bmtg_consent', true );
		$contact = array(
			'name'        => sanitize_text_field( (string) $req->get_param( 'name' ) ),
			'email'       => sanitize_email( (string) $req->get_param( 'email' ) ),
			'phone'       => sanitize_text_field( (string) $req->get_param( 'phone' ) ),
			'requirements' => sanitize_textarea_field( (string) $req->get_param( 'requirements' ) ),
			'submitted_at'=> gmdate( 'c' ),
		);
		if ( empty( $contact['email'] ) && empty( $contact['phone'] ) ) {
			return $this->private_response( array( 'error' => 'Contact details required.' ), 400 );
		}
		// Merge with already-collected requirements.
		$existing = (string) get_post_meta( $post->ID, '_bmtg_contact', true );
		$existing_contact = is_array( json_decode( $existing, true ) ) ? json_decode( $existing, true ) : array();
		if ( ! empty( $existing_contact['requirements'] ) && empty( $contact['requirements'] ) ) {
			$contact['requirements'] = $existing_contact['requirements'];
		}
		update_post_meta( $post->ID, '_bmtg_contact', wp_json_encode( $contact ) );
		$lead_id = apply_filters( 'bmtg_create_or_link_crm_lead', null, $contact, $post->ID );
		if ( $lead_id ) update_post_meta( $post->ID, '_bmtg_lead_id', $lead_id );
		$this->dispatch_inbox_event( $post->ID, 'lead_submitted', $contact );
		do_action( 'bmtg_chatbot_lead_submitted', $contact, $post->ID, $lead_id );
		$this->send_lead_notification( $contact, $post->ID, $lead_id );
		$this->send_internal_review_notification( $contact, $post->ID, $lead_id );
		return $this->private_response( array( 'ok' => true, 'lead_id' => $lead_id ) );
	}

	private function send_lead_notification( array $contact, int $conversation_id, $lead_id ): void {
		$s = $this->settings();
		$to = trim( (string) ( $s['lead_notify_email'] ?? '' ) );
		if ( $to === '' ) $to = trim( (string) ( $s['contact_email'] ?? '' ) );
		if ( $to === '' ) $to = (string) get_option( 'admin_email' );
		if ( $to === '' || ! is_email( $to ) ) return;
		$name = trim( (string) ( $contact['name'] ?? '' ) );
		$email = trim( (string) ( $contact['email'] ?? '' ) );
		$phone = trim( (string) ( $contact['phone'] ?? '' ) );
		$reqs = trim( (string) ( $contact['requirements'] ?? '' ) );
		$lines = array();
		$lines[] = 'New BMTG chat lead received.';
		$lines[] = '';
		if ( $name !== '' ) $lines[] = 'Name: ' . $name;
		if ( $email !== '' ) $lines[] = 'Email: ' . $email;
		if ( $phone !== '' ) $lines[] = 'Phone: ' . $phone;
		if ( $lead_id ) $lines[] = 'CRM Lead ID: ' . $lead_id;
		$lines[] = 'Conversation ID: ' . $conversation_id;
		if ( $reqs !== '' ) { $lines[] = ''; $lines[] = 'Requirements:'; $lines[] = $reqs; }
		$lines[] = '';
		$lines[] = 'Submitted at: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$subject = 'New BMTG Chat Lead' . ( $name !== '' ? ': ' . $name : '' );
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( $email !== '' && is_email( $email ) ) $headers[] = 'Reply-To: ' . $name . ' <' . $email . '>';
		wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}

	private function send_internal_review_notification( array $contact, int $conversation_id, $lead_id ): void {
		$s = $this->settings();
		$to = 'travelintoindia@gmail.com';
		if ( ! is_email( $to ) ) return;
		$this->ensure_conversation_itinerary( $conversation_id );
		$name = trim( (string) ( $contact['name'] ?? '' ) );
		$email = trim( (string) ( $contact['email'] ?? '' ) );
		$phone = trim( (string) ( $contact['phone'] ?? '' ) );
		$reqs = trim( (string) ( $contact['requirements'] ?? '' ) );
		$messages = json_decode( (string) get_post_meta( $conversation_id, '_bmtg_messages', true ), true );
		if ( ! is_array($messages) ) $messages = array();
		$chat_lines = array();
		foreach ( array_slice($messages, -60) as $m ) {
			$role = strtoupper((string)($m['role'] ?? 'user'));
			$content = trim( preg_replace('/\s+/', ' ', (string)($m['content'] ?? '')) );
			if ($content === '' || $content === '[image]') continue;
			$chat_lines[] = $role . ': ' . mb_substr($content, 0, 600);
		}
		$token = (string) get_post_meta( $conversation_id, '_bmtg_itinerary_token', true );
		$urls = $token && class_exists('\\BMTG\\Integrations\\Itinerary') ? \BMTG\Integrations\Itinerary::admin_urls_for_token($token) : array();
		$lines = array();
		$lines[] = 'New BMTG chat lead — review & send itinerary.';
		$lines[] = '';
		if ( $name !== '' ) $lines[] = 'Client name: ' . $name;
		if ( $email !== '' ) $lines[] = 'Client email: ' . $email;
		if ( $phone !== '' ) $lines[] = 'Client phone: ' . $phone;
		if ( $lead_id ) $lines[] = 'CRM Lead ID: ' . $lead_id;
		$lines[] = 'Conversation ID: ' . $conversation_id;
		if ( $reqs !== '' ) { $lines[] = ''; $lines[] = 'Requirements:'; $lines[] = $reqs; }
		$lines[] = '';
		if ( ! empty($urls['edit']) ) $lines[] = 'Review/edit itinerary: ' . $urls['edit'];
		if ( ! empty($urls['doc']) ) $lines[] = 'Download itinerary (Word): ' . wp_nonce_url($urls['doc'], 'bmtg_itinerary_doc_' . $token);
		if ( ! empty($urls['view']) ) $lines[] = 'View/print itinerary: ' . $urls['view'];
		$lines[] = 'All chatbot conversations (admin): ' . admin_url('admin.php?page=bmtg-chatbot');
		if ( $chat_lines ) {
			$lines[] = '';
			$lines[] = 'Chat transcript:';
			$lines[] = implode("\n", $chat_lines);
		}
		$lines[] = '';
		$lines[] = 'Submitted at: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$subject = 'BMTG Lead & Itinerary for Review' . ( $name !== '' ? ': ' . $name : '' );
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( $email !== '' && is_email( $email ) ) $headers[] = 'Reply-To: ' . $name . ' <' . $email . '>';
		wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}

	private function ensure_conversation_itinerary( int $conversation_id ): void {
		$token = (string) get_post_meta( $conversation_id, '_bmtg_itinerary_token', true );
		if ( $token && class_exists('\\BMTG\\Integrations\\Itinerary') && \BMTG\Integrations\Itinerary::get_doc_data($token) ) return;
		$messages = json_decode( (string) get_post_meta( $conversation_id, '_bmtg_messages', true ), true );
		if ( ! is_array($messages) ) $messages = array();
		$parts = array();
		$contact_raw = get_post_meta( $conversation_id, '_bmtg_contact', true );
		$contact = json_decode((string)$contact_raw, true);
		if ( is_array($contact) && ! empty($contact['requirements']) ) $parts[] = (string)$contact['requirements'];
		foreach ( $messages as $m ) {
			if ( ($m['role'] ?? '') === 'user' ) $parts[] = (string)($m['content'] ?? '');
		}
		$text = trim(implode(". ", array_slice($parts, -12)));
		if ($text === '') $text = 'Bespoke journey in India, Nepal, Bhutan, Sri Lanka';
		if ( ! preg_match('/\b(india|nepal|bhutan|sri lanka|taj|rajasthan|kerala|goa|himalaya|ladakh|kashmir|varanasi|delhi|jaipur|mumbai|kolkata|kathmandu|pokhara|colombo|kandy|galle|sigiriya|thimphu|paro|punakha)\b/i', $text) ) {
			$text = 'Bespoke journey in India, Nepal, Bhutan, Sri Lanka. ' . $text;
		}
		if ( ! preg_match('/\b\d+\s*(day|days|night|nights)\b/i', $text) ) {
			$text = '7 day bespoke journey. ' . $text;
		}
		try {
			if ( class_exists('\\BMTG\\Integrations\\Itinerary') ) {
				\BMTG\Integrations\Itinerary::generate_chat_pdf( $text, $conversation_id );
			}
		} catch ( \Throwable $e ) { /* best-effort */ }
	}

	public function rest_handover( \WP_REST_Request $req ): \WP_REST_Response {
		$post = $this->get_conversation( $req );
		if ( ! $post ) return $this->private_response( array( 'error' => 'Invalid session.' ), 403 );
		update_post_meta( $post->ID, '_bmtg_status', 'handover' );
		$this->dispatch_inbox_event( $post->ID, 'handover_requested', array() );
		do_action( 'bmtg_chatbot_handover_requested', $post->ID );
		return $this->private_response( array( 'ok' => true, 'message' => $this->settings()['handover_message'] ) );
	}

	public function rest_staff_reply( \WP_REST_Request $req ): \WP_REST_Response {
		$id = (int) $req['id'];
		$text = sanitize_textarea_field( (string) $req->get_param( 'message' ) );
		if ( $text === '' ) return $this->private_response( array( 'error' => 'Message required.' ), 400 );
		$messages = json_decode( (string) get_post_meta( $id, '_bmtg_messages', true ), true ) ?: array();
		$messages[] = array( 'role' => 'staff', 'content' => $text, 'at' => gmdate( 'c' ), 'user_id' => get_current_user_id() );
		update_post_meta( $id, '_bmtg_messages', wp_json_encode( $messages ) );
		update_post_meta( $id, '_bmtg_status', 'staff' );
		$this->dispatch_inbox_event( $id, 'staff_reply', array( 'content' => $text ) );
		return $this->private_response( array( 'ok' => true ) );
	}

	public function rest_staff_assign( \WP_REST_Request $req ): \WP_REST_Response {
		$id = (int) $req['id'];
		$assignee = (int) $req->get_param( 'assignee' );
		update_post_meta( $id, '_bmtg_assignee', $assignee );
		$this->dispatch_inbox_event( $id, 'assigned', array( 'assignee' => $assignee ) );
		return $this->private_response( array( 'ok' => true ) );
	}

	public function rest_return_ai( \WP_REST_Request $req ): \WP_REST_Response {
		$id = (int) $req['id'];
		update_post_meta( $id, '_bmtg_status', 'ai' );
		$this->dispatch_inbox_event( $id, 'returned_to_ai', array() );
		return $this->private_response( array( 'ok' => true ) );
	}

	public function rest_itinerary_pdf( \WP_REST_Request $req ): \WP_REST_Response {
		$post = $this->get_conversation( $req );
		if ( ! $post ) return $this->private_response( array( 'error' => 'Invalid session.' ), 403 );
		$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
		if ( ! $this->rate_limit_ok( 'pdf_' . $ip . '_' . $post->ID, 6, 300 ) ) {
			return $this->private_response( array( 'error' => 'Please wait before requesting another itinerary.' ), 429 );
		}
		$text = trim( wp_strip_all_tags( (string) $req->get_param( 'message' ) ) );
		if ( $text === '' ) $text = 'BM Travel Group itinerary';
		try {
			if ( ! class_exists( '\\BMTG\\Integrations\\Itinerary' ) ) return $this->private_response( array( 'error' => 'Itinerary module unavailable.' ), 500 );
			$pdf = \BMTG\Integrations\Itinerary::generate_chat_pdf( $text, $post->ID );
			if ( is_array($pdf) && ! empty($pdf['pdf_url']) ) {
				return $this->private_response( array( 'ok' => true, 'pdf_url' => $pdf['pdf_url'], 'title' => $pdf['title'] ?? '' ) );
			}
		} catch ( \Throwable $e ) {
			return $this->private_response( array( 'error' => 'Unable to create itinerary right now.' ), 500 );
		}
		return $this->private_response( array( 'error' => 'Unable to create itinerary right now.' ), 500 );
	}

	public function dispatch_inbox_event( int $conversation_id, string $event, array $payload ): void {
		$messages = json_decode( (string) get_post_meta( $conversation_id, '_bmtg_messages', true ), true ) ?: array();
		$record = array(
			'conversation_id' => $conversation_id,
			'event'           => $event,
			'payload'         => $payload,
			'messages'        => $messages,
			'context'         => 'public_website',
			'at'              => gmdate( 'c' ),
		);
		do_action( 'bmtg_unified_inbox_event', $record );
	}

	public function run_retention_cleanup(): void {
		$days = max( 1, (int) $this->settings()['retention_days'] );
		$before = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		$q = new \WP_Query( array(
			'post_type' => self::CONVERSATION_CPT,
			'post_status' => 'any',
			'date_query' => array( array( 'before' => $before ) ),
			'fields' => 'ids',
			'posts_per_page' => 100,
		) );
		foreach ( $q->posts as $id ) { wp_delete_post( (int) $id, true ); }
	}

	/* ------------------------------------------------------------------ */
	/* Safety filter                                                      */
	/* ------------------------------------------------------------------ */

	private function sanitize_email_claims( string $reply, ?string $pdf_url ): string {
		$has_link = is_string( $pdf_url ) && $pdf_url !== '';
		if ( preg_match('/\b(i (will|can|have)|i\'ll|we (will|can|have)|we\'ll).{0,40}(email|send).{0,40}(pdf|itinerary)\b/i', $reply) || preg_match('/\b(sent|emailed).{0,40}(pdf|itinerary)\b/i', $reply) ) {
			if ( $has_link ) {
				$reply = preg_replace('/\bI (will|can|have) (prepare and )?(send|email) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', '', $reply);
				$reply = preg_replace('/\bWe (will|can|have) (send|email) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', '', $reply);
				$reply = preg_replace('/\b(sent|emailed) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', '', $reply);
				if ( stripos($reply, $pdf_url) === false && stripos($reply, 'download') === false ) {
					$reply .= "\n\nYou can view and download your itinerary here: " . $pdf_url;
				}
			} else {
				$reply = preg_replace('/\bI (will|can|have) (prepare and )?(send|email) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', 'I can share a downloadable itinerary link here in chat. ', $reply);
				$reply = preg_replace('/\bWe (will|can|have) (send|email) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', 'I can share a downloadable itinerary link here in chat. ', $reply);
				$reply = preg_replace('/\b(sent|emailed) (the |this )?(pdf|itinerary)[^.!\n]*[.!\n]?/i', 'I can share a downloadable itinerary link here in chat. ', $reply);
			}
			$reply = preg_replace('/\n{3,}/', "\n\n", (string)$reply);
			return trim($reply);
		}
		return trim( $reply );
	}
}
