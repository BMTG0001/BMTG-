<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BMTG\Integrations\Content_Migrations;

/**
 * Content generation pipeline (Phase 3).
 * Steps: outline -> draft -> link validation -> price validation -> SEO -> image -> social variants.
 * All LLM calls go through Manager::client() (Groq primary, OpenRouter fallback).
 * Server computes prices; LLM only receives placeholders.
 */
class Content_Pipeline {
	private Registry $registry;
	private Config $config;
	private Credential_Store $credential_store;
	private Token_Store $token_store;
	private Http_Client $http;
	private Audit $audit;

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

	/**
	 * Run the full pipeline for a content item.
	 * @return array{ok:bool,version:int,error?:string,data?:array}
	 */
	public function run( int $content_id, string $topic, string $type, array $payload ): array {
		global $wpdb;
		$table = Content_Migrations::table_content();

		// Load existing row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, topic, type, payload_json, version FROM {$table} WHERE id = %d", $content_id ), ARRAY_A );
		if ( ! $row ) {
			return array( 'ok' => false, 'version' => 1, 'error' => 'Content not found.' );
		}

		$existing = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		$payload = array_merge( $existing, $payload );

		$version = (int) ( $row['version'] ?? 1 ) + 1;

		$site_url = home_url( '/' );
		$knowledge = $this->get_site_knowledge();

		// Step 1: Outline.
		$outline = $this->generate_outline( $topic, $type, $knowledge );
		if ( $outline === null ) {
			return array( 'ok' => false, 'version' => $version, 'error' => 'Outline generation failed.' );
		}
		$payload['outline'] = $outline;

		// Step 2: Draft article.
		$draft = $this->generate_draft( $topic, $type, $outline, $knowledge );
		if ( $draft === null ) {
			return array( 'ok' => false, 'version' => $version, 'error' => 'Draft generation failed.' );
		}
		$payload['draft'] = $draft;

		// Step 3: Link validation.
		$link_valid = $this->validate_links( $draft, $site_url );
		$payload['links_valid'] = $link_valid['ok'];
		$payload['links_removed'] = $link_valid['removed'] ?? 0;

		// Step 4: Price validation.
		$price_valid = $this->validate_prices( $draft );
		$payload['prices_valid'] = $price_valid['ok'];
		if ( ! $price_valid['ok'] ) {
			$payload['price_errors'] = $price_valid['errors'] ?? array();
		}

		// Step 5: SEO metadata.
		$seo = $this->generate_seo( $topic, $draft, $outline );
		$payload['seo'] = $seo;

		// Step 6: Image selection.
		$image = $this->select_image( $topic, $content_id );
		$payload['image'] = $image;

		// Step 7: Social variants.
		$social = $this->generate_social_variants( $topic, $draft, $seo, $image, $site_url );
		$payload['social'] = $social;

		// Save.
		$now = current_time( 'mysql', true );
		$user_id = get_current_user_id() ?: null;
		$wpdb->update(
			$table,
			array(
				'status'     => 'pending_approval',
				'payload_json'=> wp_json_encode( $payload ),
				'version'    => $version,
				'updated_by' => $user_id,
				'updated_at' => $now,
			),
			array( 'id' => $content_id ),
			array( '%s', '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);

		$this->audit->log( 'content', 'generate', (string) $content_id, 'ok', 'version_' . $version );

		// Bump content version for cache invalidation.
		$this->bump_content_version();

		return array( 'ok' => true, 'version' => $version, 'data' => $payload );
	}

	/* ------------------------------------------------------------------ */
	/* LLM helpers                                                        */
	/* ------------------------------------------------------------------ */

	private function llm_chat( array $messages, string $model_hint = 'groq' ): ?string {
		$reply = null;
		try {
			$client = Manager::client( 'groq', 'live' );
			$res = $client->chat_completion( array(
				'model'    => $model_hint === 'groq' ? 'llama-3.3-70b-versatile' : 'llama-3.3-70b-versatile',
				'messages' => $messages,
				'temperature' => 0.4,
			) );
			if ( ! empty( $res['body']['choices'][0]['message']['content'] ) ) {
				$reply = (string) $res['body']['choices'][0]['message']['content'];
			}
		} catch ( \Throwable $e ) {
			$reply = null;
		}
		if ( $reply === null ) {
			try {
				$client = Manager::client( 'openrouter', 'live' );
				$res = $client->openrouter_chat_completion( array(
					'model'    => 'openai/gpt-4o-mini',
					'messages' => $messages,
					'temperature' => 0.4,
				) );
				if ( ! empty( $res['body']['choices'][0]['message']['content'] ) ) {
					$reply = (string) $res['body']['choices'][0]['message']['content'];
				}
			} catch ( \Throwable $e ) {
				$reply = null;
			}
		}
		return $reply;
	}

	private function extract_json( string $text ): ?array {
		$text = trim( $text );
		// Strip markdown fences if present.
		$text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
		$text = preg_replace( '/\s*```\s*$/i', '', $text );
		$decoded = json_decode( $text, true );
		if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
			return $decoded;
		}
		// Try to find a JSON block within the text.
		if ( preg_match( '/\{.*\}/s', $text, $m ) ) {
			$decoded = json_decode( $m[0], true );
			if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Step 1: Outline                                                    */
	/* ------------------------------------------------------------------ */

	private function generate_outline( string $topic, string $type, array $knowledge ): ?array {
		$knowledge_text = $knowledge !== '' ? "\nApproved knowledge:\n- " . implode( "\n- ", $knowledge ) : '';
		$system = "You are a travel content strategist for BM Travel Group (bmtravelgroup.com). Create a structured content outline as JSON only. " .
			"Fields: title (string), sections (array of {heading, key_points[]}), tone (string), word_count_target (int), cta (string). " .
			"Destination scope: India, Nepal, Bhutan, Sri Lanka only. No prices, no competitor mentions. No invented facts.";
		$user = "Topic: {$topic}\nType: {$type}\nAudience: travellers planning journeys in India, Nepal, Bhutan, Sri Lanka." . $knowledge_text;
		$reply = $this->llm_chat( array(
			array( 'role' => 'system', 'content' => $system ),
			array( 'role' => 'user', 'content' => $user ),
		) );
		if ( $reply === null ) {
			return null;
		}
		$data = $this->extract_json( $reply );
		if ( $data === null || ! isset( $data['title'] ) || ! isset( $data['sections'] ) ) {
			return null;
		}
		return $data;
	}

	/* ------------------------------------------------------------------ */
	/* Step 2: Draft                                                      */
	/* ------------------------------------------------------------------ */

	private function generate_draft( string $topic, string $type, array $outline, array $knowledge ): ?string {
		$knowledge_text = $knowledge !== '' ? "\nApproved knowledge (use ONLY this for facts):\n- " . implode( "\n- ", $knowledge ) : '' ;
		$sections_text = '';
		if ( ! empty( $outline['sections'] ) && is_array( $outline['sections'] ) ) {
			foreach ( $outline['sections'] as $sec ) {
				$sections_text .= "- " . ( $sec['heading'] ?? '' ) . ": " . implode( ', ', (array) ( $sec['key_points'] ?? array() ) ) . "\n";
			}
		}
		$system = "You are a senior travel writer for BM Travel Group. Write a draft article in English. " .
			"Use ONLY the approved knowledge below for facts. Do not invent prices, dates, or supplier details. " .
			"Include placeholder [PRICE] where a cost would appear — the server fills real prices server-side. " .
			"Include a clear CTA with the WhatsApp click-to-chat link and Instagram profile link placeholders. " .
			"Tone: warm, professional, helpful, never pushy. 1-3 short sentences per paragraph when possible.";
		$user = "Topic: {$topic}\nType: {$type}\nOutline sections:\n{$sections_text}\nRequired CTA elements: WhatsApp link placeholder [WHATSAPP_LINK], Instagram profile placeholder [INSTAGRAM_LINK]." . $knowledge_text;
		return $this->llm_chat( array(
			array( 'role' => 'system', 'content' => $system ),
			array( 'role' => 'user', 'content' => $user ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Step 3: Link validation                                            */
	/* ------------------------------------------------------------------ */

	private function validate_links( string $draft, string $site_url ): array {
		$removed = 0;
		// Find all URLs in the draft.
		preg_match_all( '/https?:\/\/[^\s\)]+/', $draft, $matches );
		$urls = $matches[0] ?? array();

		$host = (string) wp_parse_url( $site_url, PHP_URL_HOST );
		$internal_ok = array();

		foreach ( $urls as $url ) {
			$url_host = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( $url_host !== '' && $url_host !== $host ) {
				// External link - allow (Instagram, WhatsApp, Unsplash, etc.)
				continue;
			}
			// Internal link: must resolve to a published post/page.
			$path = wp_parse_url( $url, PHP_URL_PATH );
			if ( $path === '' ) continue;
			$post = get_page_by_path( trim( $path, '/' ) );
			if ( ! $post ) {
				$post = get_page_by_path( trim( $path, '/' ), OBJECT, 'post' );
			}
			if ( $post && $post->post_status === 'publish' ) {
				$internal_ok[] = $url;
			} else {
				// Remove/replace broken internal link.
				$draft = str_replace( $url, '[LINK_REMOVED]', $draft );
				$removed++;
			}
		}

		// Verify WhatsApp and Instagram CTA links are present.
		$has_whatsapp = stripos( $draft, 'wa.me' ) !== false || stripos( $draft, '[WHATSAPP_LINK]' ) !== false;
		$has_instagram = stripos( $draft, 'instagram.com' ) !== false || stripos( $draft, '[INSTAGRAM_LINK]' ) !== false;

		return array(
			'ok'      => $has_whatsapp && $has_instagram,
			'removed' => $removed,
			'has_whatsapp' => $has_whatsapp,
			'has_instagram' => $has_instagram,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Step 4: Price validation                                           */
	/* ------------------------------------------------------------------ */

	private function validate_prices( string $draft ): array {
		$errors = array();
		// Find any currency amounts in the draft.
		preg_match_all( '/(?:USD|EUR|GBP|INR|NPR|BTN|LKR|Rs\.?|₹|\$|€|£)\s?\d[\d,]*(?:\.\d+)?/i', $draft, $matches );
		$found = $matches[0] ?? array();
		if ( ! empty( $found ) ) {
			// All prices must be placeholders [PRICE] set by server. Reject any real price.
			foreach ( $found as $price ) {
				if ( $price !== '[PRICE]' ) {
					$errors[] = 'Unrecognized price token: ' . $price;
				}
			}
		}
		return array( 'ok' => empty( $errors ), 'errors' => $errors );
	}

	/* ------------------------------------------------------------------ */
	/* Step 5: SEO metadata                                               */
	/* ------------------------------------------------------------------ */

	private function generate_seo( string $topic, string $draft, array $outline ): array {
		$title = $outline['title'] ?? $topic;
		$title = mb_substr( sanitize_text_field( $title ), 0, 60 );
		$meta_desc = mb_substr( sanitize_text_field( $topic ), 0, 160 );
		if ( $meta_desc === '' ) {
			$meta_desc = 'Bespoke travel planning by BM Travel Group.';
		}
		$slug = sanitize_title( $title );
		$focus_keyword = sanitize_key( $topic );
		return array(
			'title'          => $title,
			'meta_description'=> $meta_desc,
			'slug'           => $slug,
			'focus_keyword'  => $focus_keyword,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Step 6: Image selection                                            */
	/* ------------------------------------------------------------------ */

	private function select_image( string $topic, int $content_id ): ?array {
		$pool = $this->get_image_pool( $topic );
		if ( empty( $pool ) ) {
			return null;
		}
		$picked = Content_Image::pick_image( $pool, 60 );
		if ( $picked === null ) {
			return null;
		}
		// Record usage.
		global $wpdb;
		$hash = $picked['media_hash'] ?? '';
		$phash = $picked['phash'] ?? '';
		$wpdb->insert(
			Content_Migrations::table_media_usage(),
			array(
				'media_hash' => $hash,
				'phash'      => $phash,
				'source'     => $picked['source'] ?? 'unsplash',
				'source_id'  => $picked['source_id'] ?? '',
				'credit'     => $picked['credit'] ?? '',
				'content_id' => $content_id,
				'channel'    => '',
				'used_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		return $picked;
	}

	private function get_image_pool( string $topic ): array {
		$pool = array();
		// Try Unsplash.
		try {
			if ( class_exists( '\\BMTG\\Integrations\\Manager' ) ) {
				$client = Manager::client( 'unsplash', 'live' );
				$res = $client->search_photos( $topic . ' travel', 1, 10 );
				if ( ! empty( $res['body']['results'] ) && is_array( $res['body']['results'] ) ) {
					foreach ( $res['body']['results'] as $photo ) {
						$pool[] = array(
							'source'     => 'unsplash',
							'source_id'  => $photo['id'] ?? '',
							'url'        => $photo['urls']['regular'] ?? $photo['urls']['small'] ?? '',
							'credit'     => 'Photo: ' . ( $photo['user']['name'] ?? 'Unsplash' ) . ' / Unsplash',
							'source_link'=> $photo['links']['html'] ?? 'https://unsplash.com',
							'media_hash' => sha1( $photo['id'] ?? '' ),
							'phash'      => '',
						);
					}
				}
			}
		} catch ( \Throwable $e ) {
			// best-effort
		}
		return $pool;
	}

	/* ------------------------------------------------------------------ */
	/* Step 7: Social variants                                            */
	/* ------------------------------------------------------------------ */

	private function generate_social_variants( string $topic, string $draft, array $seo, ?array $image, string $site_url ): array {
		$permalink = $site_url;
		$fb_caption = "Discover {$topic} with BM Travel Group. Bespoke journeys in India, Nepal, Bhutan and Sri Lanka. {$seo['meta_description']} {$permalink}";
		$ig_caption = "{$topic} — bespoke journeys crafted with care. #BMTravelGroup #TravelIndia #Nepal #Bhutan #SriLanka #BespokeTravel {$permalink}";
		$ig_caption = mb_substr( $ig_caption, 0, 2200 );
		$gbp_text = "Discover {$topic} with BM Travel Group. {$seo['meta_description']} Book your journey: {$permalink}";

		return array(
			'facebook' => array( 'text' => $fb_caption, 'image' => $image ),
			'instagram' => array( 'text' => $ig_caption, 'image' => $image ),
			'google_business' => array( 'text' => $gbp_text, 'image' => $image ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Site knowledge                                                     */
	/* ------------------------------------------------------------------ */

	private function get_site_knowledge(): array {
		$knowledge = array();
		$cs = get_option( 'bmtg_chatbot_settings', array() );
		if ( is_array( $cs ) && ! empty( $cs['knowledge'] ) && is_array( $cs['knowledge'] ) ) {
			foreach ( $cs['knowledge'] as $item ) {
				$knowledge[] = sanitize_text_field( (string) $item );
			}
		}
		return $knowledge;
	}

	private function bump_content_version(): void {
		$v = (int) get_option( 'bmtg_content_version', 0 );
		update_option( 'bmtg_content_version', $v + 1, false );
	}
}
