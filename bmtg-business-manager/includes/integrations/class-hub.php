<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Hub {
	private static ?Hub $instance = null;
	private ?Registry $registry = null;
	private ?Config $config = null;
	private ?Credential_Store $credential_store = null;
	private ?Token_Store $token_store = null;
	private ?OAuth_Flow $oauth_flow = null;
	private ?Http_Client $http_client = null;
	private ?Health $health = null;
	private ?Audit $audit = null;
	private ?Manager $manager = null;
	private ?Rest $rest = null;
	private ?Key_Rotation $key_rotation = null;
	private ?Content_Rest $content_rest = null;
	private ?Security_Guard $security_guard = null;

	public static function instance(): Hub {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		// Security Guard — runs on init with high priority to protect every page.
		$this->security_guard = new Security_Guard();
		add_action( 'init', array( $this->security_guard, 'guard' ), 1 );

		Activator::add_capability();
		$migrations = new Migrations();
		$migrations->maybe_migrate();

		$this->audit            = new Audit();
		$this->config           = new Config();
		$this->credential_store = new Credential_Store( $this->config, $this->audit );
		$this->token_store      = new Token_Store( $this->config, $this->audit );
		$this->http_client      = new Http_Client();
		$this->registry         = new Registry();
		$this->oauth_flow       = new OAuth_Flow( $this->config, $this->credential_store, $this->token_store, $this->http_client, $this->audit );
		$this->manager          = new Manager( $this->registry, $this->config, $this->credential_store, $this->token_store, $this->http_client, $this->audit, $this->oauth_flow );
		$this->health           = new Health( $this->registry, $this->manager, $this->audit );
		$this->rest             = new Rest( $this->registry, $this->config, $this->credential_store, $this->token_store, $this->oauth_flow, $this->manager, $this->health, $this->audit );
		$this->key_rotation     = new Key_Rotation( $this->config, $this->credential_store, $this->token_store, $this->audit );

		// Content & Social Automation migration (Phase 3).
		$content_migrations = new Content_Migrations();
		$content_migrations->maybe_migrate();
		if ( ! get_option( 'bmtg_content_version', false ) ) {
			update_option( 'bmtg_content_version', 0, false );
		}
		// Content capabilities.
		if ( class_exists( '\\BMTG\\CRM\\Capabilities' ) ) {
			\BMTG\CRM\Capabilities::add_caps();
		}
		$this->add_content_capabilities();

		$this->registry->register_defaults();
		$this->rest->register_hooks();
		$this->health->register_hooks();
		$this->key_rotation->register_hooks();

		// Content & Social REST routes.
		$this->content_rest = new Content_Rest( $this->registry, $this->config, $this->credential_store, $this->token_store, $this->http_client, $this->audit );
		$this->content_rest->register_hooks();

		// Content scheduler (tick every 5 min).
		Content_Scheduler::register_hooks();

		// Cache release hooks (Section 3.9).
		add_action( 'save_post', array( $this, 'bump_content_version_on_save' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'bump_content_version_on_save' ) );
		add_action( 'updated_option', array( $this, 'bump_content_version_on_option_change' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'maybe_clear_caches_action' ) );

		// CRM foundation (Phase 2).
		if ( class_exists( '\\BMTG\\CRM\\Module' ) ) {
			\BMTG\CRM\Module::boot();
		}

		if ( class_exists( '\\BMTG\\Shortcodes\\Shortcodes' ) ) {
			\BMTG\Shortcodes\Shortcodes::register();
		}
		if ( class_exists( '\\BMTG\\Integrations\\Itinerary' ) ) {
			\BMTG\Integrations\Itinerary::register_hooks();
		}

		// Public website chatbot (does not replace existing bmtg-chat plugin; integrates via hooks).
		if ( ! defined( 'BMTG_CHATBOT_DISABLE' ) ) {
			$chatbot = new Chatbot( $this );
			$chatbot->register_hooks();
			if ( is_admin() ) {
				( new Chatbot_Admin( $chatbot ) )->register_hooks();
			}
		}

		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	public function register_admin_menu(): void {
		$cap = class_exists( '\\BMTG\\CRM\\Capabilities' ) ? \BMTG\CRM\Capabilities::VIEW_LEADS : Activator::CAPABILITY;
		if ( ! current_user_can( $cap ) && ! current_user_can( Activator::CAPABILITY ) ) {
			return;
		}
		// Consolidated under the BMTG CRM top-level menu when available.
		if ( class_exists( '\\BMTG\\CRM\\Capabilities' ) ) {
			add_submenu_page(
				'bmtg-crm',
				__( 'Integrations', 'bmtg-business-manager' ),
				__( 'Integrations', 'bmtg-business-manager' ),
				Activator::CAPABILITY,
				'bmtg-integrations',
				array( $this, 'render_admin_page' )
			);
		} else {
			add_options_page(
				__( 'BMTG Integrations', 'bmtg-business-manager' ),
				__( 'BMTG Integrations', 'bmtg-business-manager' ),
				Activator::CAPABILITY,
				'bmtg-integrations',
				array( $this, 'render_admin_page' )
			);
		}
	}

	public function enqueue_admin_assets( string $hook ): void {
		if ( strpos( $hook, 'bmtg-integrations' ) === false ) {
			return;
		}
		wp_enqueue_style( 'bmtg-integrations-admin', BMTG_PLUGIN_URL . 'admin/integrations/css/admin.css', array(), BMTG_VERSION );
		wp_enqueue_script( 'bmtg-integrations-admin', BMTG_PLUGIN_URL . 'admin/integrations/js/admin.js', array(), BMTG_VERSION, true );
		wp_localize_script( 'bmtg-integrations-admin', 'BMTGIntegrations', array(
			'restUrl'   => esc_url_raw( rest_url( 'bmtg/v1/integrations' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'canManage' => current_user_can( Activator::CAPABILITY ),
		) );
	}

	public function render_admin_page(): void {
		if ( ! current_user_can( Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bmtg-business-manager' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'BMTG Integrations', 'bmtg-business-manager' ) . '</h1>';
		echo '<div id="bmtg-integrations-root" aria-live="polite"></div></div>';
	}

	public function admin_notices(): void {
		if ( ! current_user_can( Activator::CAPABILITY ) ) {
			return;
		}
		if ( ! $this->config || ! $this->config->is_key_configured() ) {
			$message = $this->config ? $this->config->key_error_message() : __( 'Encryption key is not configured.', 'bmtg-business-manager' );
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'BMTG Integrations:', 'bmtg-business-manager' ) . '</strong> ' . esc_html( $message ) . '</p></div>';
		}
	}

	public function registry(): Registry { return $this->registry; }
	public function config(): Config { return $this->config; }
	public function credential_store(): Credential_Store { return $this->credential_store; }
	public function token_store(): Token_Store { return $this->token_store; }
	public function manager(): Manager { return $this->manager; }
	public function http(): Http_Client { return $this->http_client; }
	public function health(): Health { return $this->health; }
	public function audit(): Audit { return $this->audit; }
	public function key_rotation(): Key_Rotation { return $this->key_rotation; }
	public function content_rest(): Content_Rest { return $this->content_rest; }

	public function security_guard(): Security_Guard { return $this->security_guard; }

	/* ------------------------------------------------------------------ */
	/* Cache release (Section 3.9)                                        */
	/* ------------------------------------------------------------------ */

	public function bump_content_version_on_save( $post_id, $post = null, $update = false ): void {
		if ( $post === null ) {
			$post = get_post( $post_id );
		}
		if ( ! $post ) return;
		// Skip revisions and autosaves.
		if ( $post->post_type === 'revision' ) return;
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
		$this->bump_content_version();
	}

	public function bump_content_version_on_option_change( $option, $old_value, $new_value ): void {
		$tracked = array( 'bmtg_chatbot_settings', 'bmtg_integrations_db_version' );
		if ( in_array( $option, $tracked, true ) ) {
			$this->bump_content_version();
		}
	}

	public function maybe_clear_caches_action(): void {
		if ( is_admin() && current_user_can( 'bmtg_scheduler_control' ) && isset( $_GET['bmtg_clear_caches'] ) ) {
			check_admin_referer( 'bmtg_clear_caches' );
			$this->bump_content_version();
			add_action( 'admin_notices', function() {
				echo '<div class="notice notice-success"><p>' . esc_html__( 'BMTG caches cleared (version bumped).', 'bmtg-business-manager' ) . '</p></div>';
			} );
		}
	}

	private function bump_content_version(): void {
		$v = (int) get_option( 'bmtg_content_version', 0 );
		update_option( 'bmtg_content_version', $v + 1, false );
	}

	private function add_content_capabilities(): void {
		$caps = array(
			'bmtg_content_create',
			'bmtg_content_approve',
			'bmtg_content_publish',
			'bmtg_scheduler_control',
		);
		$role = get_role( 'administrator' );
		if ( $role ) {
			foreach ( $caps as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
	}
}
