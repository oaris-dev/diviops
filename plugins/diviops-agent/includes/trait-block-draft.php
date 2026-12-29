<?php
/** Free, unpublished core pages on sites without an active Divi builder. */
defined( 'ABSPATH' ) || exit;

trait DiviOps_Agent_Block_Draft {
	public static function can_create_block_draft(): bool {
		global $wp_version;
		if ( function_exists( 'et_get_option' ) || ! self::check_read_permission()
			|| ! preg_match( '/^(?:6\.[5-9]|7\.[0-2])(?:\.\d+)?$/D', $wp_version )
			|| defined( 'GUTENBERG_VERSION' ) || ! current_user_can( get_post_type_object( 'page' )->cap->create_posts )
			|| ! use_block_editor_for_post_type( 'page' ) ) {
			return false;
		}
		$page = new WP_Post( (object) [ 'ID' => 0, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => get_current_user_id() ] );
		$allowed = get_allowed_block_types( new WP_Block_Editor_Context( [ 'post' => $page ] ) );
		foreach ( [ 'core/paragraph', 'core/heading', 'core/list', 'core/list-item' ] as $name ) {
			if ( ! WP_Block_Type_Registry::get_instance()->is_registered( $name )
				|| ( true !== $allowed && ( ! is_array( $allowed ) || ! in_array( $name, $allowed, true ) ) ) ) {
				return false;
			}
		}
		return apply_filters( 'use_block_editor_for_post', true, $page ) === true;
	}

	private static function draft_text_ok( $text, int $limit ): bool {
		return is_string( $text ) && '' !== trim( $text ) && trim( $text ) === $text
			&& strlen( $text ) <= $limit && 0 === preg_match( '/[<>\[\]\x00-\x1f]|&(?:#|[a-z]+\;)/iu', $text );
	}

	/** Serialize a flat, bounded plan. No raw HTML, client attrs or nested user blocks. */
	private static function draft_markup( array $blocks ): ?string {
		global $wp_version;
		if ( ! $blocks || count( $blocks ) > 30 || array_values( $blocks ) !== $blocks ) {
			return null;
		}
		$parts = [];
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 2 !== count( $block ) ) {
				return null;
			}
			$type = $block['type'] ?? '';
			if ( 'list' === $type ) {
				$items = $block['items'] ?? null;
				if ( ! is_array( $items ) || ! $items || count( $items ) > 12 || array_values( $items ) !== $items ) {
					return null;
				}
				$rows = [];
				foreach ( $items as $item ) {
					if ( ! self::draft_text_ok( $item, 300 ) ) {
						return null;
					}
					$rows[] = get_comment_delimited_block_content( 'core/list-item', [], "\n<li>" . esc_html( $item ) . "</li>\n" );
				}
				$list = version_compare( $wp_version, '6.6', '<' ) ? '<ul>' : '<ul class="wp-block-list">';
				$html = $list . implode( "\n\n", $rows ) . '</ul>';
			} elseif ( in_array( $type, [ 'heading', 'paragraph' ], true ) && self::draft_text_ok( $block['text'] ?? null, 1500 ) ) {
				$text = esc_html( $block['text'] );
				$html = 'heading' === $type ? '<h2 class="wp-block-heading">' . $text . '</h2>' : '<p>' . $text . '</p>';
			} else {
				return null;
			}
			$parts[] = get_comment_delimited_block_content( 'core/' . $type, [], "\n$html\n" );
		}
		$content = implode( "\n\n", $parts );
		return strlen( $content ) <= 24000 && serialize_blocks( parse_blocks( $content ) ) === $content ? $content : null;
	}

	/** Core title_save_pre KSES encodes bare ampersands for restricted authors. */
	private static function draft_title_matches( string $expected, string $stored ): bool {
		return $expected === $stored || str_replace( '&', '&amp;', $expected ) === $stored;
	}

	public static function block_page_create_draft( $request ) {
		if ( ! self::can_create_block_draft() || '1' !== $request->get_header( 'X-DiviOps-Block-Drafts' ) ) {
			return self::envelope_error( 'not_ready', 'Reconnect and check page creation and editor access.', null, 403 );
		}
		$args = $request->get_json_params();
		$title = $args['title'] ?? null;
		$key = $args['request_id'] ?? null;
		$preview = $args['dry_run'] ?? null;
		if ( ! is_array( $args ) || array_diff( array_keys( $args ), [ 'title', 'request_id', 'blocks', 'dry_run', 'site_url', 'confirmation' ] )
			|| ! self::draft_text_ok( $title, 160 ) || ! is_bool( $preview ) || ! is_string( $key )
			|| ! preg_match( '/^[a-zA-Z0-9_-]{16,80}$/D', $key ) || ! is_array( $args['blocks'] ?? null ) ) {
			return self::envelope_error( 'invalid_input', 'Provide a plain title, request ID, preview flag and supported blocks only.' );
		}
		$content = self::draft_markup( $args['blocks'] );
		if ( null === $content ) {
			return self::envelope_error( 'invalid_input', 'Use short plain headings, paragraphs and lists without HTML or shortcodes.' );
		}
		$user = get_current_user_id();
		$site = get_site_url();
		$url = wp_parse_url( $site );
		if ( ! is_array( $url ) || empty( $url['host'] ) || array_intersect( [ 'user', 'pass', 'query', 'fragment' ], array_keys( $url ) ) ) {
			return self::envelope_error( 'invalid_target', 'Verify the WordPress site address before previewing.', null, 409 );
		}
		$checksum = 'sha256:' . hash( 'sha256', $content );
		$payload = wp_json_encode( [ $site, $user, $key, $title, $checksum ] );
		$token = hash_hmac( 'sha256', $payload, wp_salt( 'nonce' ) );
		if ( $preview ) {
			return self::envelope_success( [
				'dry_run' => true, 'site_url' => $site, 'title' => $title, 'blocks' => $args['blocks'],
				'content_checksum' => $checksum, 'confirmation' => $token, 'request_id' => $key,
			] );
		}
		if ( ( $args['site_url'] ?? null ) !== $site || ! is_string( $args['confirmation'] ?? null )
			|| ! hash_equals( $token, $args['confirmation'] ) ) {
			return self::envelope_error( 'confirmation_required', 'Preview again and confirm the exact site and content.', null, 409 );
		}

		// The unique option name is the claim. Never expire or steal a pending
		// claim. Reconcile a lost response by the protected marker on the page.
		global $wpdb;
		$claim = '_diviops_draft_' . hash( 'sha256', $user . ':' . $key );
		$hash = hash( 'sha256', $payload );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert-only claim, never an upsert.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $claim, $hash ) );
		if ( false === $inserted ) {
			return self::envelope_error( 'claim_failed', 'Could not reserve this request.', null, 500 );
		}
		if ( $inserted ) {
			wp_cache_delete( 'notoptions', 'options' );
			$id = wp_insert_post( wp_slash( [
				'post_type' => 'page', 'post_status' => 'draft', 'post_author' => $user,
				'post_title' => $title, 'post_content' => $content, 'meta_input' => [ '_diviops_draft_claim' => $hash ],
			] ), true );
			if ( is_wp_error( $id ) || ! $id ) {
				return self::envelope_error( 'insert_failed', 'Inspect drafts before attempting another request.', null, 500 );
			}
		} else {
			if ( get_option( $claim ) !== $hash ) {
				return self::envelope_error( 'request_conflict', 'This request ID belongs to another preview.', null, 409 );
			}
			$ids = get_posts( [
				'post_type' => 'page', 'post_status' => 'draft', 'author' => $user, 'fields' => 'ids',
				'posts_per_page' => 2, 'meta_key' => '_diviops_draft_claim', 'meta_value' => $hash,
			] );
			if ( 1 !== count( $ids ) ) {
				return self::envelope_error( 'pending_review', 'Check the original request and drafts. No second page was created.', null, 409 );
			}
			$id = $ids[0];
		}
		clean_post_cache( $id );
		$page = get_post( $id );
		if ( ! $page || 'draft' !== $page->post_status || 'page' !== $page->post_type || (int) $page->post_author !== $user
			|| ! self::draft_title_matches( $title, $page->post_title ) || $page->post_content !== $content || ! current_user_can( 'edit_post', $id )
			|| get_post_meta( $id, '_diviops_draft_claim', true ) !== $hash
			|| 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) || 'on' === get_post_meta( $id, '_et_pb_use_divi_5', true )
			|| ! use_block_editor_for_post( $page ) || serialize_blocks( parse_blocks( $page->post_content ) ) !== $content ) {
			return self::envelope_error( 'draft_changed', 'Inspect the existing page before proceeding. No automatic overwrite.', null, 409, [ 'page_id' => $id ] );
		}
		return self::envelope_success( [
			'page_id' => $id, 'status' => 'draft', 'content_checksum' => $checksum, 'replayed' => ! $inserted,
			'edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
		] );
	}
}
