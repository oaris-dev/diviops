<?php
/** Free, unpublished core pages on sites without an active Divi builder. */
defined( 'ABSPATH' ) || exit;

trait DiviOps_Agent_Block_Draft {
	public static function can_create_block_draft(): bool {
		return self::draft_blocks_available( false );
	}

	private static function draft_blocks_available( bool $layout, bool $image = false ): bool {
		global $wp_version;
		if ( function_exists( 'et_get_option' ) || ! self::check_read_permission()
			|| ! preg_match( '/^(?:6\.[5-9]|7\.[0-2])(?:\.\d+)?$/D', $wp_version )
			|| defined( 'GUTENBERG_VERSION' ) || ! current_user_can( get_post_type_object( 'page' )->cap->create_posts )
			|| ! use_block_editor_for_post_type( 'page' ) ) {
			return false;
		}
		$page = new WP_Post( (object) [ 'ID' => 0, 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => get_current_user_id() ] );
		$allowed = get_allowed_block_types( new WP_Block_Editor_Context( [ 'post' => $page ] ) );
		$needed = [ 'core/paragraph', 'core/heading', 'core/list', 'core/list-item' ];
		if ( $layout ) {
			$needed = array_merge( $needed, [ 'core/group', 'core/columns', 'core/column', 'core/buttons', 'core/button' ] );
		}
		if ( $image ) {
			if ( ! current_user_can( 'upload_files' ) ) {
				return false;
			}
			$needed[] = 'core/image';
		}
		foreach ( $needed as $name ) {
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

	/** Use only explicit pixel widths and native theme spacing. Leave normal gaps intact. */
	private static function draft_theme_layout(): array {
		if ( ! wp_theme_has_theme_json() ) {
			return [];
		}
		$settings = wp_get_global_settings();
		$layout = $settings['layout'] ?? [];
		$options = [];
		$px = '/^([1-9][0-9]{0,5})px$/D';
		if ( preg_match( $px, (string) ( $layout['wideSize'] ?? '' ), $wide )
			&& preg_match( $px, (string) ( $layout['contentSize'] ?? '' ), $content ) && (int) $wide[1] > (int) $content[1] ) {
			$options['wide_px'] = (int) $wide[1];
		}
		$spacing = $settings['spacing'] ?? [];
		$slugs = [];
		foreach ( $spacing['spacingSizes']['theme'] ?? [] as $step ) {
			$slug = (string) ( $step['slug'] ?? '' );
			if ( preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug ) && ! empty( $step['size'] ) ) {
				$slugs[] = $slug;
			}
		}
		if ( true === ( $settings['blocks']['core/group']['spacing']['padding'] ?? $spacing['padding'] ?? false )
			&& count( $slugs ) >= 2 ) {
			$options['section_spacing'] = $slugs[ max( 1, intdiv( count( $slugs ) - 1, 2 ) ) ];
		}
		return $options;
	}

	/** The parent grammar limits depth. Count plan entries across all containers. */
	private static function draft_markup( array $blocks, ?string &$error = null, array $theme = [], array &$images = [] ): ?string {
		$remaining = 30;
		$content = self::draft_children( $blocks, 'root', $remaining, $error, $theme, $images );
		if ( null === $content || strlen( $content ) > 24000 || serialize_blocks( parse_blocks( $content ) ) !== $content ) {
			return null;
		}
		return $content;
	}

	/** Resolve a local library item again on apply. Never accept a source URL from the client. */
	private static function draft_image( array $block, ?string &$error, int $target, bool $column, array &$images ): ?string {
		$id = $block['attachment_id'] ?? null;
		$alt = $block['alt'] ?? null;
		if ( ! is_int( $id ) || $id < 1 ) {
			$error = 'Provide a positive integer attachment ID.';
			return null;
		}
		$error = "Attachment $id is unavailable or you do not have permission to use it.";
		$item = get_post( $id );
		if ( ! self::draft_blocks_available( true, true ) || ! $item || 'attachment' !== $item->post_type
			|| ! in_array( $item->post_status, [ 'inherit', 'publish' ], true ) || ! current_user_can( 'read_post', $id ) ) {
			return null;
		}
		// Check the actual parent too. Core can resolve a trashed parent's status to its former status.
		$status = get_post_status( $id );
		$parent = $item->post_parent ? get_post( $item->post_parent ) : null;
		if ( $item->post_parent && ( ! $parent || ! current_user_can( 'read_post', $parent->ID )
			|| ! in_array( $parent->post_status, [ 'publish', 'draft', 'pending', 'future' ], true ) ) ) {
			return null;
		}
		if ( 'publish' !== $status && ( ! $parent || 'page' !== $parent->post_type || 'inherit' !== $item->post_status
			|| $status !== $parent->post_status ) ) {
			return null;
		}
		if ( '' !== $alt && ! self::draft_text_ok( $alt, 300 ) ) {
			$error = "Attachment $id needs plain alt text or an empty string for a decorative image.";
			return null;
		}
		$uploads = wp_get_upload_dir();
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		$error = "Attachment $id needs a safe local upload path and a JPEG, PNG, GIF or WebP file.";
		if ( ! empty( $uploads['error'] ) || ! is_string( $relative )
			|| preg_match( '~[\\\\%?#:\x00-\x1f\x7f]~', $relative ) || array_intersect( explode( '/', $relative ), [ '', '.', '..' ] )
			|| ! preg_match( '~[.](?:jpe?g|png|webp|gif)$~iD', $relative )
			|| ! in_array( get_post_mime_type( $id ), [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ], true ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $id );
		$root = realpath( $uploads['basedir'] );
		$file = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		$error = "Attachment $id needs a readable local image matching its file type.";
		if ( ! $root || realpath( $file ) !== $file || ! is_file( $file ) || ! is_readable( $file )
			|| wp_get_image_mime( $file ) !== get_post_mime_type( $id ) ) {
			return null;
		}
		if ( $url !== $uploads['baseurl'] . '/' . $relative || 0 !== strpos( $url, get_site_url() . '/' )
			|| esc_url_raw( $url, [ 'https', 'http' ] ) !== $url ) {
			$error = "Attachment $id needs a same-site URL matching its local file.";
			return null;
		}
		$error = null;
		$size = $target && ! $column ? wp_getimagesize( $file ) : false;
		$wide = false;
		if ( $column ) {
			$reason = 'Inside a column.';
		} elseif ( ! $target ) {
			$reason = 'No reliable theme wide width in pixels was requested or available.';
		} elseif ( empty( $size[0] ) || empty( $size[1] ) ) {
			$reason = 'Image dimensions could not be verified.';
		} elseif ( $size[0] <= $size[1] ) {
			$reason = 'Not a landscape image.';
		} elseif ( $size[0] < $target ) {
			$reason = "Image width is below the theme width of $target px.";
		} else {
			$wide = true;
			$reason = "Landscape image meets the theme width of $target px.";
		}
		$images[] = [ 'attachment_id' => $id, 'alignment' => $wide ? 'wide' : 'plain', 'reason' => $reason ];
		$align = $wide ? ' alignwide' : '';
		$html = '<figure class="wp-block-image' . $align . ' size-full"><img src="' . esc_attr( $url ) . '" alt="' . esc_attr( $alt ) . '" class="wp-image-' . $id . '"/></figure>';
		$attrs = [ 'id' => $id, 'sizeSlug' => 'full', 'linkDestination' => 'none' ];
		if ( $wide ) {
			$attrs['align'] = 'wide';
		}
		return get_comment_delimited_block_content( 'core/image', $attrs, "\n$html\n" );
	}

	private static function draft_children( array $blocks, string $parent, int &$remaining, ?string &$error, array $theme, array &$images, bool &$has_wide = false ): ?string {
		global $wp_version;
		if ( ! $blocks || count( $blocks ) > $remaining || array_values( $blocks ) !== $blocks ) {
			return null;
		}
		$remaining -= count( $blocks );
		$parts = [];
		$previous = '';
		foreach ( $blocks as $block ) {
			$type = $block['type'] ?? '';
			if ( ! is_array( $block ) || ! is_string( $type ) || count( $block ) !== ( in_array( $type, [ 'button', 'image' ], true ) ? 3 : 2 ) ) {
				return null;
			}
			if ( ( 'columns' === $parent ) !== ( 'column' === $type )
				|| ( 'buttons' === $parent ) !== ( 'button' === $type ) ) {
				return null;
			}
			$section = isset( $theme['section_spacing'] ) && in_array( $parent, [ 'root', 'group' ], true )
				&& $previous && ( 'image' === $previous || in_array( $type, [ 'image', 'columns', 'buttons' ], true ) );
			$previous = $type;
			$attrs = [];
			$wide = false;
			if ( 'image' === $type ) {
				$image = self::draft_image( $block, $error, $theme['wide_px'] ?? 0, 'column' === $parent, $images );
				if ( null === $image ) {
					return null;
				}
				$wide = 'wide' === end( $images )['alignment'];
				$has_wide = $has_wide || $wide;
			} elseif ( in_array( $type, [ 'group', 'columns', 'column', 'buttons' ], true ) ) {
				$children = $block['children'] ?? null;
				if ( ! is_array( $children ) || ( 'root' === $parent && ! self::draft_blocks_available( true ) )
					|| ( 'group' === $type && 'root' !== $parent )
					|| ( 'columns' === $type && ( 'column' === $parent || count( $children ) > 3 ) )
					|| ( 'buttons' === $type && count( $children ) > 3 ) ) {
					return null;
				}
				$child_wide = false;
				$inner = self::draft_children( $children, $type, $remaining, $error, $theme, $images, $child_wide );
				if ( null === $inner ) {
					return null;
				}
				$align = '';
				if ( 'group' === $type && $child_wide ) {
					$wide = true;
					$attrs['align'] = 'wide';
					$attrs['layout'] = [ 'type' => 'constrained' ];
					$align = ' alignwide';
				}
				$html = '<div class="wp-block-' . $type . $align . '">' . $inner . '</div>';
			} elseif ( 'button' === $type ) {
				$url = $block['url'] ?? '';
				if ( ! self::draft_text_ok( $block['text'] ?? null, 100 ) || ! is_string( $url ) || strlen( $url ) > 512
					|| ! preg_match( '~^(?:https://[a-z0-9.-]+(?::[0-9]+)?(?:/|$)|/(?!/))[a-zA-Z0-9._/?=&%#-]*$~D', $url )
					|| ( '/' !== $url[0] && ! filter_var( $url, FILTER_VALIDATE_URL ) )
					|| esc_url_raw( $url, [ 'https' ] ) !== $url ) {
					return null;
				}
				$html = '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_attr( $url ) . '">' . esc_html( $block['text'] ) . '</a></div>';
			} elseif ( 'list' === $type ) {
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
			$part = 'image' === $type ? $image : get_comment_delimited_block_content( 'core/' . $type, $attrs, "\n$html\n" );
			// Add native padding at a section boundary instead of replacing inherited sibling margins.
			if ( $section ) {
				$step = $theme['section_spacing'];
				$wrap = [ 'style' => [ 'spacing' => [ 'padding' => [ 'top' => 'var:preset|spacing|' . $step ] ] ] ];
				$class = 'wp-block-group';
				if ( $wide ) {
					$wrap['align'] = 'wide';
					$class .= ' alignwide';
				}
				$wrapper = '<div class="' . $class . '" style="padding-top:var(--wp--preset--spacing--' . $step . ')">' . $part . '</div>';
				$part = get_comment_delimited_block_content( 'core/group', $wrap, "\n$wrapper\n" );
			}
			$parts[] = $part;
		}
		return implode( "\n\n", $parts );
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
		if ( ! is_array( $args ) || array_diff( array_keys( $args ), [ 'title', 'request_id', 'blocks', 'dry_run', 'site_url', 'confirmation', 'theme_layout' ] )
			|| ( array_key_exists( 'theme_layout', $args ) && ! is_bool( $args['theme_layout'] ) )
			|| ! self::draft_text_ok( $title, 160 ) || ! is_bool( $preview ) || ! is_string( $key )
			|| ! preg_match( '/^[a-zA-Z0-9_-]{16,80}$/D', $key ) || ! is_array( $args['blocks'] ?? null ) ) {
			return self::envelope_error( 'invalid_input', 'Provide a plain title, request ID, preview flag and supported blocks only.' );
		}
		$error = null;
		$theme = ! empty( $args['theme_layout'] ) ? self::draft_theme_layout() : [];
		$images = [];
		$content = self::draft_markup( $args['blocks'], $error, $theme, $images );
		if ( null === $content ) {
			return self::envelope_error( 'invalid_input', $error ?? 'Use supported blocks, nesting and safe links. Images need readable local Media Library IDs and explicit alt text. Limit the plan to 30 entries without HTML or shortcodes.' );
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
				'theme_layout' => $theme, 'images' => $images,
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
