<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * REST API for Content & Social Automation (bmtg/v1/content, /scheduler, /publish-jobs, /topics).
 * All routes: capability-checked, nonce-verified on writes, sanitized input, escaped output.
 */
class Content_Rest {
	private Registry $registry;
	private Config $config;
	private Credential_Store $credential_store;
	private Token_Store $token_store;
	private Http_Client $http;
	private Audit $audit;

	/** Allowed channels. */
	public const CHANNELS = array( 'wordpress', 'facebook', 'instagram', 'google_business' );

	/** Valid content statuses. */
	public const STATUSES = array( 'draft', 'pending_approval', 'approved', 'scheduled', 'publishing', 'published', 'failed', 'rejected', 'cancelled' );

	/** Valid sources. */
	public const SOURCES = array( 'manual', 'auto' );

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

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$ns = 'bmtg/v1';

		// Content CRUD + lifecycle.
		register_rest_route( $ns, '/content', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'list_content' ),
			'permission_callback' => array( $this, 'can_create' ),
			'args'                => array(
				'status' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				'source' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
				'page'   => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			),
		) );
		register_rest_route( $ns, '/content', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'create_content' ),
			'permission_callback' => array( $this, 'can_create' ),
			'args'                => $this->content_args(),
		) );

		register_rest_route( $ns, '/content/(?P<id>\d+)', array(
			'methods'             => 'PATCH',
			'callback'            => array( $this, 'update_content' ),
			'permission_callback' => array( $this, 'can_approve' ),
			'args'                => $this->content_patch_args(),
		) );

		register_rest_route( $ns, '/content/(?P<id>\d+)/generate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'generate_content' ),
			'permission_callback' => array( $this, 'can_create' ),
		) );
		register_rest_route( $ns, '/content/(?P<id>\d+)/approve', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'approve_content' ),
			'permission_callback' => array( $this, 'can_approve' ),
		) );
		register_rest_route( $ns, '/content/(?P<id>\d+)/reject', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'reject_content' ),
			'permission_callback' => array( $this, 'can_approve' ),
		) );
		register_rest_route( $ns, '/content/(?P<id>\d+)/regenerate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'regenerate_content' ),
			'permission_callback' => array( $this, 'can_create' ),
		) );

		// Scheduler kill switch.
		register_rest_route( $ns, '/scheduler/pause', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_scheduler_pause' ),
			'permission_callback' => array( $this, 'can_control_scheduler' ),
		) );
		register_rest_route( $ns, '/scheduler/pause', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'set_scheduler_pause' ),
			'permission_callback' => array( $this, 'can_control_scheduler' ),
			'args'                => array(
				'paused' => array( 'required' => true, 'type' => 'boolean', 'sanitize_callback' => 'wp_validate_boolean' ),
			),
		) );

		// Publish jobs.
		register_rest_route( $ns, '/publish-jobs', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'list_publish_jobs' ),
			'permission_callback' => array( $this, 'can_create' ),
			'args'                => array(
				'content_id' => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
				'channel'    => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				'status'     => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				'per_page'   => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
				'page'       => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			),
		) );

		// Auto topic suggestions.
		register_rest_route( $ns, '/topics/suggest', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'suggest_topics' ),
			'permission_callback' => array( $this, 'can_create' ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Capability checks                                                  */
	/* ------------------------------------------------------------------ */

	public function can_create( \WP_REST_Request $request = null ): bool {
		return current_user_can( 'bmtg_content_create' );
	}

	public function can_approve( \WP_REST_Request $request = null ): bool {
		return current_user_can( 'bmtg_content_approve' );
	}

	public function can_publish( \WP_REST_Request $request = null ): bool {
		return current_user_can( 'bmtg_content_publish' );
	}

	public function can_control_scheduler( \WP_REST_Request $request = null ): bool {
		return current_user_can( 'bmtg_scheduler_control' );
	}

	/* ------------------------------------------------------------------ */
	/* Nonce verification helper                                          */
	/* ------------------------------------------------------------------ */

	private function verify_nonce( \WP_REST_Request $request ): bool {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( $nonce === '' ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}
		if ( $nonce === '' ) {
			return false;
		}
		return wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/* ------------------------------------------------------------------ */
	/* Response helpers                                                   */
	/* ------------------------------------------------------------------ */

	private function response( $data, int $status = 200 ): \WP_REST_Response {
		$res = new \WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $res;
	}

	private function error( string $message, int $status = 400 ): \WP_REST_Response {
		return $this->response( array( 'error' => $message ), $status );
	}

	/* ------------------------------------------------------------------ */
	/* Content: list                                                      */
	/* ------------------------------------------------------------------ */

	public function list_content( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$table = Content_Migrations::table_content();
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$source = sanitize_key( (string) $request->get_param( 'source' ) );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$page = max( 1, (int) $request->get_param( 'page' ) );
		$offset = ( $page - 1 ) * $per_page;

		$where = array();
		$args  = array();
		if ( $status !== '' && in_array( $status, self::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( $source !== '' && in_array( $source, self::SOURCES, true ) ) {
			$where[] = 'source = %s';
			$args[]  = $source;
		}
		$where_sql = $where !== '' ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$args_sql  = array_values( $args );

		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(id) FROM {$table} {$where_sql}",
			$args_sql
		) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, type, topic, source, status, version, wp_post_id, created_by, approved_by, approved_at, created_at, updated_at
			 FROM {$table} {$where_sql}
			 ORDER BY updated_at DESC
			 LIMIT %d OFFSET %d",
			array_merge( $args_sql, array( $per_page, $offset ) )
		), ARRAY_A );

		return $this->response( array(
			'content'   => is_array( $rows ) ? $rows : array(),
			'total'     => $total,
			'per_page'  => $per_page,
			'page'      => $page,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Content: create (manual topic)                                     */
	/* ------------------------------------------------------------------ */

	public function create_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}
		global $wpdb;

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$topic    = sanitize_text_field( (string) ( $params['topic'] ?? '' ) );
		$type     = sanitize_key( (string) ( $params['type'] ?? 'blog' ) );
		$source   = sanitize_key( (string) ( $params['source'] ?? 'manual' ) );
		$payload  = isset( $params['payload'] ) && is_array( $params['payload'] ) ? $params['payload'] : array();

		if ( $topic === '' ) {
			return $this->error( 'Topic is required.', 400 );
		}
		if ( ! in_array( $type, array( 'blog', 'social' ), true ) ) {
			return $this->error( 'Invalid type.', 400 );
		}
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			return $this->error( 'Invalid source.', 400 );
		}

		$now = current_time( 'mysql', true );
		$user_id = get_current_user_id() ?: null;

		$wpdb->insert(
			Content_Migrations::table_content(),
			array(
				'type'        => $type,
				'topic'       => $topic,
				'source'      => $source,
				'status'      => 'draft',
				'payload_json'=> wp_json_encode( $payload ),
				'version'     => 1,
				'created_by'  => $user_id,
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);

		$id = (int) $wpdb->insert_id;

		$this->audit->log( 'content', 'create', (string) $id, 'ok', 'manual_topic' );

		return $this->response( array(
			'id'      => $id,
			'topic'   => $topic,
			'status'  => 'draft',
			'version' => 1,
		), 201 );
	}

	/* ------------------------------------------------------------------ */
	/* Content: update (PATCH)                                            */
	/* ------------------------------------------------------------------ */

	public function update_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}
		global $wpdb;

		$id = (int) $request['id'];
		$table = Content_Migrations::table_content();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, version FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return $this->error( 'Content not found.', 404 );
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$updates   = array();
		$formats   = array();
		$where_fmt = array( '%d' );
		$where     = array( $id );

		$allowed_fields = array( 'topic', 'type', 'source', 'payload_json', 'status' );
		$data   = array();
		$formats = array();
		foreach ( $allowed_fields as $field ) {
			if ( ! isset( $params[ $field ] ) ) continue;
			$value = $params[ $field ];
			if ( $field === 'payload_json' && is_array( $value ) ) {
				$value = wp_json_encode( $value );
			}
			if ( $field === 'status' && ! in_array( $value, self::STATUSES, true ) ) {
				return $this->error( 'Invalid status.', 400 );
			}
			$data[ $field ] = $value;
			$formats[ $field ] = '%s';
		}

		if ( empty( $data ) ) {
			return $this->error( 'No fields to update.', 400 );
		}

		$data['updated_at'] = current_time( 'mysql', true );
		$formats['updated_at'] = '%s';

		$fields_sql = array();
		$values = array();
		$fmts   = array();
		foreach ( $data as $k => $v ) {
			$fields_sql[] = $wpdb->prepare( "%s = %s", $k, $v );
			$values[] = $v;
			$fmts[] = $formats[ $k ];
		}

		$sql = "UPDATE {$table} SET " . implode( ', ', $fields_sql ) . " WHERE id = %d";
		$all_values = array_merge( $values, array( $id ) );
		$all_formats = array_merge( $fmts, array( '%d' ) );
		$wpdb->query( $wpdb->prepare( $sql, $all_formats, $all_values ) );

		// Bump content version on save (cache invalidation).
		$this->bump_content_version();

		$this->audit->log( 'content', 'update', (string) $id, 'ok', 'patched_fields' );

		return $this->response( array( 'id' => $id, 'updated' => true ) );
	}

	/* ------------------------------------------------------------------ */
	/* Content: generate (run pipeline)                                   */
	/* ------------------------------------------------------------------ */

	public function generate_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}

		$id = (int) $request['id'];
		global $wpdb;
		$table = Content_Migrations::table_content();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, topic, type, source, payload_json, version FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return $this->error( 'Content not found.', 404 );
		}

		$payload = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$pipeline = new Content_Pipeline( $this->registry, $this->config, $this->credential_store, $this->token_store, $this->http, $this->audit );
		$result   = $pipeline->run( (int) $row['id'], (string) $row['topic'], (string) $row['type'], $payload );

		if ( ! empty( $result['error'] ) ) {
			return $this->error( $result['error'], 500 );
		}

		return $this->response( array(
			'id'      => (int) $row['id'],
			'status'  => 'pending_approval',
			'version' => (int) $result['version'],
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Content: approve                                                   */
	/* ------------------------------------------------------------------ */

	public function approve_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}

		$id = (int) $request['id'];
		global $wpdb;
		$table = Content_Migrations::table_content();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, version FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return $this->error( 'Content not found.', 404 );
		}
		if ( $row['status'] !== 'pending_approval' ) {
			return $this->error( 'Content is not pending approval.', 400 );
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$channels = isset( $params['channels'] ) && is_array( $params['channels'] ) ? $params['channels'] : self::CHANNELS;
		$channels = array_values( array_filter( array_map( 'sanitize_key', $channels ), function( $c ) {
			return in_array( $c, self::CHANNELS, true );
		} ) );
		if ( empty( $channels ) ) {
			$channels = self::CHANNELS;
		}

		$schedule = null;
		if ( isset( $params['scheduled_for'] ) && $params['scheduled_for'] !== '' ) {
			$schedule = sanitize_text_field( (string) $params['scheduled_for'] );
			$ts = strtotime( $schedule );
			if ( $ts === false ) {
				return $this->error( 'Invalid scheduled datetime.', 400 );
			}
		}

		$now = current_time( 'mysql', true );
		$user_id = get_current_user_id() ?: null;

		// Mark approved.
		$wpdb->update(
			$table,
			array( 'status' => 'approved', 'approved_by' => $user_id, 'approved_at' => $now, 'updated_at' => $now ),
			array( 'id' => $id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		// Create publish jobs (one per selected channel).
		$publisher = new Content_Publisher( $this->registry, $this->config, $this->credential_store, $this->token_store, $this->http, $this->audit );
		$jobs = $publisher->create_jobs( (int) $id, (int) $row['version'], $channels, $schedule );

		$this->audit->log( 'content', 'approve', (string) $id, 'ok', 'channels:' . implode( ',', $channels ) );

		$this->bump_content_version();

		return $this->response( array(
			'id'      => $id,
			'status'  => 'approved',
			'jobs'    => $jobs,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Content: reject                                                    */
	/* ------------------------------------------------------------------ */

	public function reject_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}

		$id = (int) $request['id'];
		global $wpdb;
		$table = Content_Migrations::table_content();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return $this->error( 'Content not found.', 404 );
		}
		if ( $row['status'] !== 'pending_approval' ) {
			return $this->error( 'Content is not pending approval.', 400 );
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}
		$reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );

		$wpdb->update(
			$table,
			array( 'status' => 'rejected', 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$this->audit->log( 'content', 'reject', (string) $id, 'ok', $reason );

		$this->bump_content_version();

		return $this->response( array( 'id' => $id, 'status' => 'rejected', 'reason' => $reason ) );
	}

	/* ------------------------------------------------------------------ */
	/* Content: regenerate                                                */
	/* ------------------------------------------------------------------ */

	public function regenerate_content( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}

		$id = (int) $request['id'];
		return $this->generate_content( $request );
	}

	/* ------------------------------------------------------------------ */
	/* Scheduler: pause                                                   */
	/* ------------------------------------------------------------------ */

	public function get_scheduler_pause( \WP_REST_Request $request ): \WP_REST_Response {
		$paused = (bool) get_option( 'bmtg_scheduler_paused', false );
		return $this->response( array( 'paused' => $paused ) );
	}

	public function set_scheduler_pause( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}
		$paused = (bool) $request->get_param( 'paused' );
		update_option( 'bmtg_scheduler_paused', $paused, false );
		$this->audit->log( 'scheduler', $paused ? 'pause' : 'resume', null, 'ok', 'admin_toggle' );
		return $this->response( array( 'paused' => $paused ) );
	}

	/* ------------------------------------------------------------------ */
	/* Publish jobs: list                                                 */
	/* ------------------------------------------------------------------ */

	public function list_publish_jobs( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$table = Content_Migrations::table_publish_jobs();

		$content_id = (int) $request->get_param( 'content_id' );
		$channel    = sanitize_key( (string) $request->get_param( 'channel' ) );
		$status     = sanitize_key( (string) $request->get_param( 'status' ) );
		$per_page   = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$page       = max( 1, (int) $request->get_param( 'page' ) );
		$offset     = ( $page - 1 ) * $per_page;

		$where = array();
		$args  = array();
		if ( $content_id > 0 ) {
			$where[] = 'content_id = %d';
			$args[]  = $content_id;
		}
		if ( $channel !== '' ) {
			$where[] = 'channel = %s';
			$args[]  = $channel;
		}
		if ( $status !== '' ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		$where_sql = $where !== '' ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(id) FROM {$table} {$where_sql}",
			$args
		) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, content_id, channel, version, status, scheduled_for, external_id, attempts, last_error, idempotency_key, created_at, updated_at
			 FROM {$table} {$where_sql}
			 ORDER BY created_at DESC
			 LIMIT %d OFFSET %d",
			array_merge( $args, array( $per_page, $offset ) )
		), ARRAY_A );

		return $this->response( array(
			'jobs'     => is_array( $rows ) ? $rows : array(),
			'total'    => $total,
			'per_page' => $per_page,
			'page'     => $page,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Topics: suggest (auto engine)                                      */
	/* ------------------------------------------------------------------ */

	public function suggest_topics( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->verify_nonce( $request ) ) {
			return $this->error( 'Invalid nonce.', 403 );
		}

		$engine = new Content_Topic_Engine( $this->registry, $this->config, $this->audit );
		$result = $engine->suggest();

		return $this->response( $result );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function content_args(): array {
		return array(
			'topic'  => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			'type'   => array( 'type' => 'string', 'default' => 'blog', 'sanitize_callback' => 'sanitize_key' ),
			'source' => array( 'type' => 'string', 'default' => 'manual', 'sanitize_callback' => 'sanitize_key' ),
			'payload'=> array( 'type' => 'array', 'default' => array() ),
		);
	}

	private function content_patch_args(): array {
		return array(
			'topic'      => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			'type'       => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
			'source'     => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
			'payload_json'=> array( 'type' => 'array' ),
			'status'     => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
		);
	}

	private function bump_content_version(): void {
		$v = (int) get_option( 'bmtg_content_version', 0 );
		update_option( 'bmtg_content_version', $v + 1, false );
	}
}
