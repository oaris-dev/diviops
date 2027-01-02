<?php
/**
 * Trait DiviOps_Agent_Page
 *
 * Page CRUD, section ops, module mutation/move/lock/clone, block helpers.
 *
 * Part of the diviops-agent monolith split (#220). Mixed into
 * DiviOps_Agent via `use` in diviops-agent.php — `self::` calls and
 * class constants resolve as if these methods lived directly on the
 * class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait DiviOps_Agent_Page {

	// ── Callbacks ────────────────────────────────────────────────────

	/**
	 * List all pages/posts that use the Divi Builder.
	 */
	public static function page_list( $request ) {
		$post_type = sanitize_key( (string) ( $request->get_param( 'post_type' ) ?? 'page' ) );
		$per_page  = min( absint( $request->get_param( 'per_page' ) ?? 50 ), 100 );
		$page_num  = max( absint( $request->get_param( 'page' ) ?? 1 ), 1 );
		if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
			$post_type = 'page';
		}

		$query_args = [
			'post_type'      => $post_type,
			'post_status'    => [ 'publish', 'draft', 'private' ],
			'posts_per_page' => $per_page,
			'paged'          => $page_num,
			'orderby'        => 'modified',
			'order'          => 'DESC',
		];

		$page    = self::query_inspectable_post_ids( $query_args, $per_page, $page_num );
		$results = [];
		foreach ( $page['ids'] as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$results[] = [
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'status'   => $post->post_status,
				'url'      => get_permalink( $post->ID ),
				'modified' => $post->post_modified,
				'has_divi' => self::post_uses_divi( $post ),
			];
		}

		return self::envelope_success( [
			'results'     => $results,
			'total'       => $page['total'],
			'total_pages' => $page['total_pages'],
			'truncated'   => $page['truncated'],
			'scanned'     => $page['scanned'],
		] );
	}

	/**
	 * Get a single page with its metadata.
	 */
	public static function page_get( $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'page_id' => $post_id ]
			);
		}
		if ( ! self::can_inspect_post_object( $post ) ) {
			return self::envelope_object_read_forbidden( $post_id, 'page' );
		}

		$bounded = rest_sanitize_boolean( $request->get_param( 'bounded' ) ?? false );
		$offset = $request->get_param( 'offset' );
		$expected = $request->get_param( 'expected_checksum' );
		if ( ! $bounded && ( null !== $offset || null !== $expected ) ) {
			return self::envelope_error( 'invalid_input', 'offset and expected_checksum require bounded:true.', '', 400 );
		}
		if ( $bounded ) {
			$offset = $offset ?? 0;
			if ( ( ! is_int( $offset ) && ! ( is_string( $offset ) && preg_match( '/^(0|[1-9][0-9]*)$/D', $offset ) ) )
				|| $offset < 0 || $offset > 9007199254740991
				|| ( null !== $expected && ( ! is_string( $expected ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $expected ) ) )
				|| ( $offset > 0 && null === $expected ) ) {
				return self::envelope_error( 'invalid_input', 'Use a nonnegative byte offset and an exact expected_checksum for every continuation.', '', 400 );
			}
			$content = (string) $post->post_content;
			$checksum = 'sha256:' . hash( 'sha256', $content );
			if ( null !== $expected && ! hash_equals( $checksum, $expected ) ) {
				return self::envelope_error( 'page.content_drift', 'Page content changed; restart the bounded read at offset zero.', '', 409 );
			}
			$total = strlen( $content );
			$offset = (int) $offset;
			if ( $offset > $total ) {
				return self::envelope_error( 'invalid_input', 'Byte offset exceeds total_bytes.', '', 400 );
			}
			if ( 1 !== preg_match( '//u', $content ) ) {
				return self::envelope_error( 'page.invalid_encoding', 'Bounded UTF-8 reads require valid UTF-8 content; no bytes were returned.', '', 422 );
			}
			if ( $offset < $total && ( ord( $content[ $offset ] ) & 0xc0 ) === 0x80 ) {
				return self::envelope_error( 'invalid_input', 'Byte offset must be a UTF-8 character boundary.', '', 400 );
			}
			// 4096 raw bytes leave room for worst-case JSON escaping and MCP metadata.
			$end = min( $offset + 4096, $total );
			while ( $end < $total && ( ord( $content[ $end ] ) & 0xc0 ) === 0x80 ) {
				--$end;
			}
			return self::envelope_success( [
				'id' => (int) $post->ID,
				'encoding' => 'utf-8',
				'content_raw' => substr( $content, $offset, $end - $offset ),
				'content_checksum' => $checksum,
				'total_bytes' => $total,
				'offset' => $offset,
				'chunk_bytes' => $end - $offset,
				'next_offset' => $end === $total ? null : $end,
				'complete' => $end === $total,
			] );
		}

		return self::envelope_success( [
			'id'           => $post->ID,
			'title'        => $post->post_title,
			'status'       => $post->post_status,
			'url'          => get_permalink( $post->ID ),
			'modified'     => $post->post_modified,
			'post_type'    => $post->post_type,
			'has_divi'     => self::post_uses_divi( $post ),
			'content_raw'  => $post->post_content,
			'content_checksum' => 'sha256:' . hash( 'sha256', (string) $post->post_content ),
		] );
	}

	/**
	 * Read post_content directly from the posts table for integrity checks.
	 *
	 * get_post() may return a request-local cached object after another request
	 * has committed an edit, so mutation-boundary and final-readback checks must
	 * bypass the object cache.
	 */
	public static function page_content_read_uncached( int $post_id ): ?string {
		global $wpdb;

		if ( ! isset( $wpdb->posts ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return null;
		}
		// get_var() collapses valid empty content to null; keep row absence distinct.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d LIMIT 1", $post_id )
		);
		$content = $row->post_content ?? null;
		return is_string( $content ) ? $content : null;
	}

	/**
	 * Get the parsed block tree for a page — the core layout structure.
	 */
	public static function page_get_layout( $request ) {
		$post_id = absint( $request['id'] );
		$full    = rest_sanitize_boolean( $request->get_param( 'full' ) ?? false );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'page_id' => $post_id ]
			);
		}
		if ( ! self::can_inspect_post_object( $post ) ) {
			return self::envelope_object_read_forbidden( $post_id, 'page' );
		}

		$content = $post->post_content;

		// Parse WordPress blocks (Divi 5 uses the block format).
		$blocks   = self::stored_page_blocks( $content );
		$counters = [];

		// Flatten for readability while preserving hierarchy.
		$layout = self::parse_block_tree( $blocks, 0, $counters, $full );

		$response = [
			'page_id'    => $post->ID,
			'page_title' => $post->post_title,
			'layout'     => $layout,
		];

		// Only include raw content in full mode (can be 100KB+).
		if ( $full ) {
			$response['raw'] = $content;
		}

		return self::envelope_success( $response );
	}

	/**
	 * Set page template and other meta.
	 */
	public static function page_set_meta( $request ) {
		$post_id  = (int) $request['id'];
		$post     = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error( 'not_found', 'Page not found', [ 'status' => 404 ] );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'forbidden', 'Cannot edit this post', [ 'status' => 403 ] );
		}

		$template = $request->get_param( 'template' );
		if ( $template ) {
			update_post_meta( $post_id, '_wp_page_template', sanitize_text_field( $template ) );
		}

		return rest_ensure_response( [
			'success'  => true,
			'page_id'  => $post_id,
			'template' => get_post_meta( $post_id, '_wp_page_template', true ),
		] );
	}

	/**
	 * Update page content with Divi block markup.
	 */
	public static function page_update_content( $request ) {
		$post_id = absint( $request['id'] );
		$content = $request->get_param( 'content' );
		$dry_run = (bool) $request->get_param( 'dry_run' );
		if ( ! $dry_run && ( null !== $request->get_param( 'wording_cursor' ) || true === $request->get_param( 'wording_preview' ) ) ) {
			return self::envelope_error( 'invalid_input', 'Wording comparison requires dry_run.', null, 400 );
		}
		$backup  = self::rollback_snapshot_requested( $request );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'page_id' => $post_id ]
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$expected_checksum = $request->get_param( 'expected_checksum' );
		if ( null !== $expected_checksum ) {
			if ( ! is_string( $expected_checksum ) || 1 !== preg_match( '/^sha256:[a-f0-9]{64}$/', $expected_checksum ) ) {
				return self::envelope_error(
					'invalid_input',
					'expected_checksum must be a lowercase SHA-256 checksum from diviops_page_get.',
					'Read the page, then pass its exact content_checksum. Omit only for legacy unconditional writes.',
					400,
					[ 'field' => 'expected_checksum', 'mutated' => false ]
				);
			}
			$current_checksum = 'sha256:' . hash( 'sha256', (string) $post->post_content );
			if ( ! hash_equals( $current_checksum, $expected_checksum ) ) {
				return self::envelope_error(
					'page.content_drift',
					"Page #{$post_id} changed before its content could be updated.",
					'Re-read diviops_page_get and review the new content before retrying. There is no force path.',
					409,
					[
						'page_id'           => $post_id,
						'expected_checksum' => $expected_checksum,
						'current_checksum'  => $current_checksum,
						'mutated'           => false,
					]
				);
			}
		}
		if ( ! is_string( $content ) ) {
			return self::envelope_error(
				'invalid_input',
				'content must be a string of Divi block markup.',
				'Pass content as a string. See diviops_page_get_layout for the expected shape.',
				400,
				[ 'field' => 'content', 'received_type' => gettype( $content ) ]
			);
		}
		$normalized = self::normalize_divi_full_content_for_write( $content );
		if ( empty( $normalized['ok'] ) ) {
			$error = $normalized['error'] ?? [];
			return self::envelope_error(
				'invalid_input',
				$error['message'] ?? 'content contains unsafe Divi block attribute JSON.',
				$error['hint'] ?? 'Pass valid WordPress block markup. Raw HTML inside Divi block attributes is allowed, but malformed escapes must be corrected before writing.',
				400,
				array_merge( [ 'field' => 'content' ], $error )
			);
		}
		$content = $normalized['content'];
		$loss = self::divi_save_loss( $content, (string) $post->post_content );
		if ( $loss ) {
			return self::envelope_error( 'invalid_input', $loss, 'Check the indicated attribute before retrying.', 400, [ 'mutated' => false ] );
		}
		$shape = self::authoring_shape_preflight( [ $content ], 'page_update_content', 'page', $request, $post_id );
		if ( is_wp_error( $shape ) ) {
			return self::envelope_from_content_write_error( $shape );
		}

		if ( $dry_run ) {
			$old_len = strlen( (string) $post->post_content );
			$new_len = strlen( $content );
			$extra   = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_page_update_content', [ 'tool_operation' => 'page.update_content' ] ) ] : [];
			if ( true === $request->get_param( 'wording_preview' ) || null !== $request->get_param( 'wording_cursor' ) ) {
				$extra['wording'] = self::wording_preview( $post, $request->get_param( 'content' ), $request->get_param( 'wording_cursor' ) );
				if ( null === $extra['wording'] ) {
					return self::envelope_error( 'invalid_input', 'Preview expired or changed. Start a new preview.', null, 409 );
				}
			}
			return self::dry_run_response(
				"Would replace post_content on page #{$post_id} ('{$post->post_title}') ({$old_len}→{$new_len} bytes).",
				[ [
					'kind'   => 'page.update_content',
					'target' => "page#{$post_id}",
					'before' => [ 'bytes' => $old_len ],
					'after'  => [ 'bytes' => $new_len ],
				] ],
				[],
				$extra
			);
		}

		// Re-read immediately before the write so a hook or concurrent editor
		// cannot pass the initial review binding and then silently overwrite a
		// newer page revision during the same request.
		if ( null !== $expected_checksum ) {
			$fresh_content  = self::page_content_read_uncached( $post_id );
			$fresh_checksum = null !== $fresh_content
				? 'sha256:' . hash( 'sha256', $fresh_content )
				: '';
			if ( null === $fresh_content || ! hash_equals( $expected_checksum, $fresh_checksum ) ) {
				return self::envelope_error(
					'page.content_drift',
					"Page #{$post_id} changed before its content could be updated.",
					'Re-read diviops_page_get and review the new content before retrying. There is no force path.',
					409,
					[
						'page_id'           => $post_id,
						'expected_checksum' => $expected_checksum,
						'current_checksum'  => $fresh_checksum,
						'mutated'           => false,
					]
				);
			}
			$post               = clone $post;
			$post->post_content = $fresh_content;
		}

		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_page_update_content', [ 'tool_operation' => 'page.update_content' ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$result = self::update_post_content_with_integrity_guard(
			$post_id,
			$content,
			'page',
			"page #{$post_id}",
			(string) $post->post_content
		);

		if ( is_wp_error( $result ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $result );
				$result   = self::rollback_snapshot_error_with_summary( $result, $snapshot );
			}
			return self::envelope_from_content_write_error( $result );
		}

		// Mirror Divi's own page creation flow once Divi block content exists.
		if ( self::content_uses_divi( $content ) ) {
			self::initialize_divi_page_meta( $post_id );
		}

		self::invalidate_divi_cache( $post_id );

		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $content );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success' => true,
			'page_id' => $post_id,
			'message' => 'Content updated successfully.',
		], $snapshot ) );
	}

	/**
	 * Update page/post identity metadata without touching post_content.
	 */
	public static function page_update_meta( $request ) {
		$post_id           = absint( $request['id'] );
		$dry_run           = (bool) $request->get_param( 'dry_run' );
		$preserve_old_slug = rest_sanitize_boolean( $request->get_param( 'preserve_old_slug' ) ?? true );
		$post              = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'page_id' => $post_id ]
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$title_input = self::page_meta_request_value( $request, [ 'title', 'post_title' ] );
		if ( ! empty( $title_input['conflict'] ) ) {
			return self::page_meta_alias_conflict_error( 'title', $title_input );
		}
		$slug_input = self::page_meta_request_value( $request, [ 'slug', 'post_name' ] );
		if ( ! empty( $slug_input['conflict'] ) ) {
			return self::page_meta_alias_conflict_error( 'slug', $slug_input );
		}
		$parent_input = self::page_meta_request_value( $request, [ 'parent', 'post_parent' ] );
		if ( ! empty( $parent_input['conflict'] ) ) {
			return self::page_meta_alias_conflict_error( 'parent', $parent_input );
		}
		$menu_order_input = self::page_meta_request_value( $request, [ 'menu_order' ] );

		$requested = [];
		$update    = [ 'ID' => $post_id ];

		if ( ! empty( $title_input['provided'] ) ) {
			if ( ! is_string( $title_input['value'] ) ) {
				return self::envelope_error(
					'invalid_input',
					'title must be a string.',
					'Pass title as a non-empty string.',
					400,
					[ 'field' => $title_input['key'], 'received_type' => gettype( $title_input['value'] ) ]
				);
			}
			$title = trim( (string) $title_input['value'] );
			if ( '' === $title ) {
				return self::envelope_error(
					'invalid_input',
					'title cannot be empty.',
					'Pass a non-empty title or omit the field.',
					400,
					[ 'field' => $title_input['key'] ]
				);
			}
			$requested['title']  = $title;
			$update['post_title'] = $title;
		}

		$sanitized_slug = null;
		if ( ! empty( $slug_input['provided'] ) ) {
			if ( ! is_string( $slug_input['value'] ) ) {
				return self::envelope_error(
					'invalid_input',
					'slug must be a string.',
					'Pass slug as the exact sanitized post_name value you want to store.',
					400,
					[ 'field' => $slug_input['key'], 'received_type' => gettype( $slug_input['value'] ) ]
				);
			}
			$slug           = trim( (string) $slug_input['value'] );
			$sanitized_slug = sanitize_title( $slug );
			if ( '' === $slug || '' === $sanitized_slug ) {
				return self::envelope_error(
					'invalid_input',
					'slug cannot be empty after sanitization.',
					'Pass a non-empty URL slug.',
					400,
					[ 'field' => $slug_input['key'], 'received' => $slug, 'sanitized' => $sanitized_slug ]
				);
			}
			if ( $slug !== $sanitized_slug ) {
				return self::envelope_error(
					'invalid_input',
					'slug must already be in sanitized WordPress slug form.',
					'Pass the sanitized value shown in error.data.sanitized, or omit slug.',
					400,
					[ 'field' => $slug_input['key'], 'received' => $slug, 'sanitized' => $sanitized_slug ]
				);
			}
			$requested['slug'] = $sanitized_slug;
			$update['post_name'] = $sanitized_slug;
		}

		if ( ! empty( $parent_input['provided'] ) ) {
			if ( ! is_numeric( $parent_input['value'] ) ) {
				return self::envelope_error(
					'invalid_input',
					'parent must be an integer post ID.',
					'Pass parent as 0 or an existing same-type parent post ID.',
					400,
					[ 'field' => $parent_input['key'], 'received_type' => gettype( $parent_input['value'] ) ]
				);
			}
			$parent_id = (int) $parent_input['value'];
			if ( $parent_id < 0 || $parent_id === $post_id ) {
				return self::envelope_error(
					'invalid_input',
					'parent must be 0 or a different existing post ID.',
					'Use parent=0 for no parent, or pass an existing same-type parent.',
					400,
					[ 'field' => $parent_input['key'], 'received' => $parent_id ]
				);
			}
			if ( $parent_id > 0 ) {
				if ( ! is_post_type_hierarchical( (string) $post->post_type ) ) {
					return self::envelope_error(
						'invalid_input',
						"Post type '{$post->post_type}' is not hierarchical and cannot have a parent.",
						'Omit parent or pass parent=0 for non-hierarchical post types.',
						400,
						[ 'field' => $parent_input['key'], 'post_type' => (string) $post->post_type ]
					);
				}
				$parent_post = get_post( $parent_id );
				if ( ! $parent_post || (string) $parent_post->post_type !== (string) $post->post_type ) {
					return self::envelope_error(
						'not_found',
						"Parent post #{$parent_id} not found for post type '{$post->post_type}'.",
						'Pass parent=0 or an existing parent with the same post type.',
						404,
						[ 'page_id' => $post_id, 'parent' => $parent_id, 'post_type' => (string) $post->post_type ]
					);
				}
				if (
					function_exists( 'wp_check_post_hierarchy_for_loops' )
					&& $parent_id !== (int) wp_check_post_hierarchy_for_loops( $parent_id, $post_id )
				) {
					return self::envelope_error(
						'invalid_input',
						"Setting parent #{$parent_id} would create a hierarchy loop.",
						'Choose a parent that is not this post or one of its descendants.',
						400,
						[ 'field' => $parent_input['key'], 'parent' => $parent_id, 'page_id' => $post_id ]
					);
				}
			}
			$requested['parent']  = $parent_id;
			$update['post_parent'] = $parent_id;
		}

		if ( ! empty( $menu_order_input['provided'] ) ) {
			if ( ! is_numeric( $menu_order_input['value'] ) ) {
				return self::envelope_error(
					'invalid_input',
					'menu_order must be an integer.',
					'Pass menu_order as a non-negative integer.',
					400,
					[ 'field' => 'menu_order', 'received_type' => gettype( $menu_order_input['value'] ) ]
				);
			}
			$menu_order = (int) $menu_order_input['value'];
			if ( $menu_order < 0 ) {
				return self::envelope_error(
					'invalid_input',
					'menu_order must be non-negative.',
					'Pass menu_order as 0 or a positive integer.',
					400,
					[ 'field' => 'menu_order', 'received' => $menu_order ]
				);
			}
			$requested['menu_order']  = $menu_order;
			$update['menu_order'] = $menu_order;
		}

		if ( empty( $requested ) ) {
			return self::envelope_error(
				'invalid_input',
				'At least one metadata field is required.',
				'Pass title, slug, parent, or menu_order.',
				400,
				[ 'fields' => [ 'title', 'slug', 'parent', 'menu_order' ] ]
			);
		}

		$before = self::page_meta_readback( $post );
		$after  = $before;
		foreach ( $requested as $field => $value ) {
			$after[ $field ] = $value;
		}
		if ( null !== $sanitized_slug ) {
			$after['sanitized_slug'] = $sanitized_slug;
		}

		$changes = [];
		foreach ( $requested as $field => $value ) {
			if ( $before[ $field ] !== $value ) {
				$changes[] = [
					'kind'   => "page.update_meta.{$field}",
					'target' => "page#{$post_id}",
					'before' => $before[ $field ],
					'after'  => $value,
				];
			}
		}

		$slug_changing = array_key_exists( 'slug', $requested ) && (string) $before['slug'] !== (string) $requested['slug'];
		$will_record_old_slug = $slug_changing
			&& $preserve_old_slug
			&& 'publish' === (string) $post->post_status
			&& '' !== (string) $before['slug'];

		if ( $will_record_old_slug ) {
			$changes[] = [
				'kind'   => 'page.update_meta.old_slug_redirect',
				'target' => "page#{$post_id}",
				'before' => null,
				'after'  => (string) $before['slug'],
			];
		}

		$noop    = empty( $changes );
		$summary = $noop
			? "Page #{$post_id} metadata already matches requested values — no-op."
			: "Would update page #{$post_id} metadata fields: " . implode( ', ', array_keys( $requested ) ) . '.';

		if ( $dry_run ) {
			return self::dry_run_response(
				$summary,
				$changes,
				$slug_changing && ! $will_record_old_slug && $preserve_old_slug
					? [ 'Old-slug redirect meta is only recorded for currently published posts with a non-empty previous slug.' ]
					: [],
				[
					'id'                   => $post_id,
					'before'               => $before,
					'after'                => $after,
					'sanitized_slug'       => $sanitized_slug,
					'preserve_old_slug'    => $preserve_old_slug,
					'old_slug_would_record' => $will_record_old_slug,
				]
			);
		}

		if ( $noop ) {
			return self::envelope_success( array_merge(
				$before,
				[
					'noop'                 => true,
					'sanitized_slug'       => $sanitized_slug,
					'preserve_old_slug'    => $preserve_old_slug,
					'old_slug_recorded'    => false,
					'old_slug_removed'     => false,
				]
			) );
		}

		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return self::envelope_from_wp_error( $result );
		}

		$old_slug_recorded = false;
		$old_slug_removed  = false;
		if ( $slug_changing ) {
			$current_old_slugs = (array) get_post_meta( $post_id, '_wp_old_slug', false );
			if ( $will_record_old_slug && ! in_array( (string) $before['slug'], $current_old_slugs, true ) ) {
				add_post_meta( $post_id, '_wp_old_slug', (string) $before['slug'] );
				$current_old_slugs[] = (string) $before['slug'];
			}
			$old_slug_recorded = $will_record_old_slug && in_array( (string) $before['slug'], $current_old_slugs, true );
			if ( ! $preserve_old_slug && in_array( (string) $before['slug'], $current_old_slugs, true ) ) {
				delete_post_meta( $post_id, '_wp_old_slug', (string) $before['slug'] );
				$old_slug_removed = true;
				$current_old_slugs = array_values( array_diff( $current_old_slugs, [ (string) $before['slug'] ] ) );
			}
			if ( in_array( (string) $requested['slug'], $current_old_slugs, true ) ) {
				delete_post_meta( $post_id, '_wp_old_slug', (string) $requested['slug'] );
				$old_slug_removed = true;
			}
		}

		self::invalidate_divi_cache( $post_id );

		$updated = get_post( $post_id );
		if ( ! $updated ) {
			return self::envelope_error(
				'readback_failed',
				"Page #{$post_id} metadata was updated successfully, but reading back the record failed.",
				'The transaction committed; reload the post before retrying.',
				500,
				[
					'id'             => $post_id,
					'status'         => 'committed',
					'changed_fields' => array_keys( $requested ),
				]
			);
		}
		return self::envelope_success( array_merge(
			self::page_meta_readback( $updated ),
			[
				'sanitized_slug'       => $sanitized_slug,
				'preserve_old_slug'    => $preserve_old_slug,
				'old_slug_recorded'    => $old_slug_recorded,
				'old_slug_removed'     => $old_slug_removed,
			]
		) );
	}

	/**
	 * Create a new page.
	 */
	public static function page_create( $request ) {
		$title   = sanitize_text_field( $request->get_param( 'title' ) );
		$content = $request->get_param( 'content' ) ?? '';
		$status  = sanitize_key( (string) ( $request->get_param( 'status' ) ?? 'draft' ) );
		$dry_run = (bool) $request->get_param( 'dry_run' );
		if ( ! is_string( $content ) ) {
			return self::envelope_error(
				'invalid_input',
				'content must be a string of Divi block markup.',
				'Pass content as a string. See diviops_page_get_layout for the expected shape.',
				400,
				[ 'field' => 'content', 'received_type' => gettype( $content ) ]
			);
		}
		$allowed_statuses = self::supported_page_statuses();
		if ( ! in_array( $status, $allowed_statuses, true ) ) {
			return self::envelope_error(
				'invalid_input',
				'status is not supported for DiviOps page creation.',
				'Pass status as one of the allowed values.',
				400,
				[
					'field'    => 'status',
					'allowed'  => array_values( $allowed_statuses ),
					'received' => $status,
				]
			);
		}

		$permission = self::page_create_permission_result( $request );
		if ( is_wp_error( $permission ) ) {
			return self::post_type_permission_refusal( $permission );
		}
		$shape = self::authoring_shape_preflight( [ $content ], 'page_create', 'page', $request );
		if ( is_wp_error( $shape ) ) {
			return self::envelope_from_content_write_error( $shape );
		}

		if ( $dry_run ) {
			return self::dry_run_response(
				"Would create page (post_type=page, status={$status}, title='{$title}', " . strlen( $content ) . " bytes content).",
				[ [
					'kind'   => 'page.create',
					'target' => 'page',
					'after'  => [
						'title'   => $title,
						'status'  => $status,
						'bytes'   => strlen( $content ),
					],
				] ]
			);
		}

		$post_id = wp_insert_post( [
			'post_title'   => $title,
			'post_content' => wp_slash( $content ),
			'post_status'  => $status,
			'post_type'    => 'page',
		], true );

		if ( is_wp_error( $post_id ) ) {
			return self::envelope_from_wp_error( $post_id );
		}

		// New MCP-created pages should behave like Divi-created pages by default.
		self::initialize_divi_page_meta( $post_id );

		return self::envelope_success( [
			'success' => true,
			'page_id' => $post_id,
			'url'     => get_permalink( $post_id ),
			'edit_url' => admin_url( "post.php?post={$post_id}&action=edit" ),
		] );
	}

	/**
	 * Append a section to existing page content.
	 */
	public static function section_append( $request ) {
		$post_id  = absint( $request['id'] );
		$content  = $request->get_param( 'content' );
		$position = sanitize_key( (string) ( $request->get_param( 'position' ) ?? 'end' ) );
		$dry_run  = (bool) $request->get_param( 'dry_run' );
		$backup   = self::rollback_snapshot_requested( $request );
		$post     = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}
		if ( ! is_string( $content ) ) {
			return self::envelope_error(
				'invalid_input',
				'content must be a string of Divi section markup.',
				null,
				400,
				[ 'field' => 'content', 'received_type' => gettype( $content ) ]
			);
		}
		if ( ! in_array( $position, [ 'start', 'end' ], true ) ) {
			return self::envelope_error(
				'invalid_input',
				'position must be "start" or "end".',
				null,
				400,
				[ 'field' => 'position', 'allowed' => [ 'start', 'end' ], 'received' => $position ]
			);
		}

		if ( $dry_run ) {
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_section_append', [ 'tool_operation' => 'section.append', 'position' => $position ] ) ] : [];
			return self::dry_run_response(
				"Would append section to page #{$post_id} ('{$post->post_title}') at position '{$position}' (" . strlen( $content ) . " bytes).",
				[ [
					'kind'   => 'section.append',
					'target' => "page#{$post_id}",
					'after'  => [
						'position' => $position,
						'bytes'    => strlen( $content ),
					],
				] ],
				[],
				$extra
			);
		}

		$existing = $post->post_content;

		// Strip the placeholder wrapper if present, we'll re-add it.
		$inner = $existing;
		$has_placeholder = false !== strpos( $existing, '<!-- wp:divi/placeholder -->' );
		if ( $has_placeholder ) {
			$inner = preg_replace( '/^\s*<!-- wp:divi\/placeholder -->\s*/', '', $inner );
			$inner = preg_replace( '/\s*<!-- \/wp:divi\/placeholder -->\s*$/', '', $inner );
		}

		// Also strip placeholder from incoming content.
		$new_section = preg_replace( '/^\s*<!-- wp:divi\/placeholder -->\s*/', '', $content );
		$new_section = preg_replace( '/\s*<!-- \/wp:divi\/placeholder -->\s*$/', '', $new_section );

		if ( 'start' === $position ) {
			$inner = $new_section . $inner;
		} else {
			$inner = $inner . $new_section;
		}

		// Re-wrap in placeholder.
		$final = '<!-- wp:divi/placeholder -->' . $inner . '<!-- /wp:divi/placeholder -->';

		$normalized = self::normalize_divi_full_content_for_write( $final );
		if ( empty( $normalized['ok'] ) ) {
			$error = $normalized['error'] ?? [];
			return self::envelope_error(
				'invalid_input',
				$error['message'] ?? 'content contains unsafe Divi block attribute JSON.',
				$error['hint'] ?? 'Pass valid WordPress block markup. Raw HTML inside Divi block attributes is allowed, but malformed escapes must be corrected before writing.',
				400,
				array_merge( [ 'field' => 'content' ], $error )
			);
		}
		$final = $normalized['content'];

		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_section_append', [ 'tool_operation' => 'section.append', 'position' => $position ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$result = self::update_post_content_with_integrity_guard(
			$post_id,
			$final,
			'section',
			"page #{$post_id} section append",
			(string) $post->post_content
		);

		if ( is_wp_error( $result ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $result );
				$result   = self::rollback_snapshot_error_with_summary( $result, $snapshot );
			}
			return self::envelope_from_content_write_error( $result );
		}

		self::invalidate_divi_cache( $post_id );

		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $final );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success'  => true,
			'page_id'  => $post_id,
			'position' => $position,
			'message'  => 'Section appended successfully.',
		], $snapshot ) );
	}

	/**
	 * Replace a section identified by admin label or text content.
	 */
	public static function section_replace( $request ) {
		$post_id = absint( $request['id'] );
		$content = $request->get_param( 'content' );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		// Section tools accept only label + match_text (no auto_index). Same
		// missing/ambiguous validation contract as module tools.
		$target = self::resolve_module_target( $request, [ 'allow_auto_index' => false ] );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'section', $post_id );
		}
		$label      = 'label'      === $target['mode'] ? $target['needle'] : '';
		$match_text = 'match_text' === $target['mode'] ? $target['needle'] : '';
		$occurrence = $target['occurrence'];

		if ( ! is_string( $content ) ) {
			return self::envelope_error(
				'invalid_input',
				'content must be a string of Divi section markup.',
				null,
				400,
				[ 'field' => 'content', 'received_type' => gettype( $content ) ]
			);
		}

		$dry_run = (bool) $request->get_param( 'dry_run' );
		$backup  = self::rollback_snapshot_requested( $request );

		$existing = $post->post_content;
		$result   = self::find_and_replace_section( $existing, $label, $content, $match_text, $occurrence );

		if ( is_wp_error( $result ) ) {
			return self::envelope_from_helper_error( $result, 'section', $post_id );
		}

		if ( $dry_run ) {
			$display_target = '' !== $label ? $label : "text:{$match_text}";
			$extra          = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_section_replace', [ 'tool_operation' => 'section.replace', 'target' => $display_target, 'occurrence' => $occurrence ] ) ] : [];
			return self::dry_run_response(
				"Would replace section '{$display_target}' on page #{$post_id} ('{$post->post_title}') (occurrence {$occurrence}, {$result['total_matches']} match(es)).",
				[ [
					'kind'   => 'section.replace',
					'target' => "page#{$post_id}",
					'before' => [
						'matched_by'    => '' !== $label ? 'label' : 'text',
						'target'        => $display_target,
						'occurrence'    => $occurrence,
						'total_matches' => $result['total_matches'],
					],
					'after'  => [ 'bytes' => strlen( $content ) ],
				] ],
				[],
				$extra
			);
		}

		$normalized = self::normalize_divi_full_content_for_write( $result['content'] );
		if ( empty( $normalized['ok'] ) ) {
			$error = $normalized['error'] ?? [];
			return self::envelope_error(
				'invalid_input',
				$error['message'] ?? 'content contains unsafe Divi block attribute JSON.',
				$error['hint'] ?? 'Pass valid WordPress block markup. Raw HTML inside Divi block attributes is allowed, but malformed escapes must be corrected before writing.',
				400,
				array_merge( [ 'field' => 'content' ], $error )
			);
		}

		$target_for_snapshot = '' !== $label ? $label : "text:{$match_text}";
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_section_replace', [ 'tool_operation' => 'section.replace', 'target' => $target_for_snapshot, 'occurrence' => $occurrence ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$update = self::update_post_content_with_integrity_guard(
			$post_id,
			$normalized['content'],
			'section',
			"page #{$post_id} section replace",
			(string) $post->post_content
		);

		if ( is_wp_error( $update ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $update );
				$update   = self::rollback_snapshot_error_with_summary( $update, $snapshot );
			}
			return self::envelope_from_content_write_error( $update );
		}

		self::invalidate_divi_cache( $post_id );
		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $normalized['content'] );
		}

		$target   = '' !== $label ? $label : "text:{$match_text}";
		$response = [
			'success'    => true,
			'page_id'    => $post_id,
			'matched_by' => '' !== $label ? 'label' : 'text',
			'target'     => $target,
			'message'    => "Section '{$target}' replaced successfully.",
		];

		if ( $result['total_matches'] > 1 ) {
			$response['occurrence']    = $occurrence;
			$response['total_matches'] = $result['total_matches'];
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( $response, $snapshot ) );
	}

	/**
	 * Remove a section identified by admin label or text content.
	 */
	public static function section_remove( $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$target = self::resolve_module_target( $request, [ 'allow_auto_index' => false ] );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'section', $post_id );
		}
		$label      = 'label'      === $target['mode'] ? $target['needle'] : '';
		$match_text = 'match_text' === $target['mode'] ? $target['needle'] : '';
		$occurrence = $target['occurrence'];

		$dry_run = (bool) $request->get_param( 'dry_run' );
		$backup  = self::rollback_snapshot_requested( $request );

		$existing = $post->post_content;
		$result   = self::find_and_replace_section( $existing, $label, '', $match_text, $occurrence );

		// section_remove kickoff Q2: targeting modes for sections (label,
		// match_text) cannot reliably distinguish "already removed" from
		// "never existed" because match_text re-resolves and label uniqueness
		// is not guaranteed post-mutation. Emit the canonical not_found so
		// the audit row stays at idempotent: true (the side-effect — section
		// is gone — is the same regardless of how many times we call) without
		// pretending we have identity-preserving repeat-call detection.
		if ( is_wp_error( $result ) ) {
			return self::envelope_from_helper_error( $result, 'section', $post_id );
		}

		if ( $dry_run ) {
			$display_target = '' !== $label ? $label : "text:{$match_text}";
			$extra          = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_section_remove', [ 'tool_operation' => 'section.remove', 'target' => $display_target, 'occurrence' => $occurrence ] ) ] : [];
			return self::dry_run_response(
				"Would remove section '{$display_target}' from page #{$post_id} ('{$post->post_title}') (occurrence {$occurrence}, {$result['total_matches']} match(es)).",
				[ [
					'kind'   => 'section.remove',
					'target' => "page#{$post_id}",
					'before' => [
						'matched_by'    => '' !== $label ? 'label' : 'text',
						'target'        => $display_target,
						'occurrence'    => $occurrence,
						'total_matches' => $result['total_matches'],
					],
				] ],
				[],
				$extra
			);
		}

		$normalized = self::normalize_divi_full_content_for_write( $result['content'] );
		if ( empty( $normalized['ok'] ) ) {
			$error = $normalized['error'] ?? [];
			return self::envelope_error(
				'invalid_input',
				$error['message'] ?? 'content contains unsafe Divi block attribute JSON.',
				$error['hint'] ?? 'Pass valid WordPress block markup. Raw HTML inside Divi block attributes is allowed, but malformed escapes must be corrected before writing.',
				400,
				array_merge( [ 'field' => 'content' ], $error )
			);
		}

		$target_for_snapshot = '' !== $label ? $label : "text:{$match_text}";
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_section_remove', [ 'tool_operation' => 'section.remove', 'target' => $target_for_snapshot, 'occurrence' => $occurrence ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$update = self::update_post_content_with_integrity_guard(
			$post_id,
			$normalized['content'],
			'section',
			"page #{$post_id} section remove",
			(string) $post->post_content
		);

		if ( is_wp_error( $update ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $update );
				$update   = self::rollback_snapshot_error_with_summary( $update, $snapshot );
			}
			return self::envelope_from_content_write_error( $update );
		}

		self::invalidate_divi_cache( $post_id );
		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $normalized['content'] );
		}

		$target   = '' !== $label ? $label : "text:{$match_text}";
		$response = [
			'success'    => true,
			'page_id'    => $post_id,
			'matched_by' => '' !== $label ? 'label' : 'text',
			'target'     => $target,
			'message'    => "Section '{$target}' removed successfully.",
		];

		if ( $result['total_matches'] > 1 ) {
			$response['occurrence']    = $occurrence;
			$response['total_matches'] = $result['total_matches'];
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( $response, $snapshot ) );
	}

	// ── Helpers ──────────────────────────────────────────────────────

	/**
	 * Get a single section's markup by admin label or text content.
	 */
	public static function section_get( $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! self::can_inspect_post_object( $post ) ) {
			return self::envelope_object_read_forbidden( $post_id, 'section' );
		}

		$target = self::resolve_module_target( $request, [ 'allow_auto_index' => false ] );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'section', $post_id );
		}
		$label      = 'label'      === $target['mode'] ? $target['needle'] : '';
		$match_text = 'match_text' === $target['mode'] ? $target['needle'] : '';
		$occurrence = $target['occurrence'];

		$content = $post->post_content;
		$result  = self::extract_section( $content, $label, $match_text, $occurrence );

		if ( is_wp_error( $result ) ) {
			return self::envelope_from_helper_error( $result, 'section', $post_id );
		}

		$target   = '' !== $label ? $label : "text:{$match_text}";
		$response = [
			'page_id'    => $post_id,
			'matched_by' => '' !== $label ? 'label' : 'text',
			'target'     => $target,
			'markup'     => $result['markup'],
		];

		if ( $result['total_matches'] > 1 ) {
			$response['occurrence']    = $occurrence;
			$response['total_matches'] = $result['total_matches'];
			$response['warning']       = "Multiple sections ({$result['total_matches']}) match {$target}. Use 'occurrence' param to target a specific one.";
		}

		return self::envelope_success( $response );
	}

	/**
	 * Split a `module_update` attr path on `.`, treating `\.` as a literal dot in a key segment.
	 *
	 * Backslash-escape lets callers express literal-dot keys that some Divi 5 attribute shapes
	 * require — notably Composable Settings preset slots like `groupPreset["title.decoration.spacing"]`,
	 * where the slot key is itself a dotted string and must not be split into nested segments.
	 *
	 * Examples:
	 *   "content.decoration.background"            → ["content", "decoration", "background"]
	 *   "groupPreset.title\\.decoration\\.spacing" → ["groupPreset", "title.decoration.spacing"]
	 *
	 * @param string $path Dot-separated attr path; segments may use `\.` to embed a literal dot.
	 * @return string[]    The split segments with `\.` collapsed back to `.`.
	 */
	private static function split_dot_path( $path ) {
		// Fast path — no escapes possible without a backslash. Avoids the
		// regex engine entirely on the overwhelmingly common case (every
		// existing caller writes plain dot-paths).
		if ( false === strpos( $path, '\\' ) ) {
			return explode( '.', $path );
		}

		// Negative lookbehind: split on `.` only when not preceded by `\`.
		$segments = preg_split( '/(?<!\\\\)\\./', $path );
		if ( ! is_array( $segments ) ) {
			// preg_split returns false on PCRE failure (e.g. backtrack limits).
			// Treat the whole path as a single segment so the caller's write
			// still lands somewhere visible rather than crashing on null.
			return array( $path );
		}

		return array_map(
			static function ( $segment ) {
				return str_replace( '\\.', '.', $segment );
			},
			$segments
		);
	}

	/**
	 * Catch the narrow high-risk case where a text selector resolves to one
	 * module type but the caller writes a content slot belonging to another.
	 *
	 * This is intentionally not full schema validation: style/decoration paths
	 * may be absent before first write and should remain seedable. Content
	 * roots such as heading `title.innerContent` or button `button.innerContent`
	 * are different because writing them to the wrong module silently stores a
	 * never-rendered attr.
	 *
	 * @param string $module_type Short Divi block type, without `divi/`.
	 * @param array  $attrs       Dot-path attrs passed to module_update.
	 * @return array|null         First mismatch diagnostic, or null.
	 */
	private static function find_module_update_content_slot_mismatch( $module_type, array $attrs ) {
		$content_roots_by_type = [
			'text'          => [ 'content' ],
			'heading'       => [ 'title' ],
			'button'        => [ 'button' ],
			'blurb'         => [ 'title', 'content' ],
			'contact-field' => [ 'fieldItem' ],
		];

		$known_content_roots = [
			'button'    => true,
			'content'   => true,
			'fieldItem' => true,
			'title'     => true,
		];

		if ( ! isset( $content_roots_by_type[ $module_type ] ) ) {
			return null;
		}

		$allowed_roots = array_fill_keys( $content_roots_by_type[ $module_type ], true );
		foreach ( $attrs as $path => $_value ) {
			$segments = self::split_dot_path( (string) $path );
			$root     = $segments[0] ?? '';
			if ( '' === $root || ! isset( $known_content_roots[ $root ] ) ) {
				continue;
			}
			if ( ! in_array( 'innerContent', $segments, true ) ) {
				continue;
			}
			if ( ! isset( $allowed_roots[ $root ] ) ) {
				return [
					'field'         => 'attrs',
					'reason'        => 'module_attr_path_mismatch',
					'path'          => (string) $path,
					'block_type'    => $module_type,
					'allowed_roots' => array_values( $content_roots_by_type[ $module_type ] ),
					'received_root' => $root,
				];
			}
		}

		return null;
	}

	/**
	 * Read one targeted Divi module/block without mutating post_content.
	 */
	public static function module_get( $request ) {
		$post_id = absint( $request['id'] );
		$full    = rest_sanitize_boolean( $request->get_param( 'full' ) ?? false );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list or diviops_tb_template_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! self::can_inspect_post_object( $post ) ) {
			return self::envelope_object_read_forbidden( $post_id, 'module' );
		}

		$target = self::resolve_module_target( $request );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}

		$label      = 'label' === $target['mode'] ? $target['needle'] : '';
		$match_text = 'match_text' === $target['mode'] ? $target['needle'] : '';
		$auto_index = 'auto_index' === $target['mode'] ? $target['needle'] : '';
		$content    = (string) $post->post_content;

		$match = self::find_block( $content, $label, $match_text, $auto_index, $target['occurrence'] );
		if ( is_wp_error( $match ) && 'parse_error' === $match->get_error_code() ) {
			$match = self::find_block_for_read_with_parser( $content, $label, $match_text, $auto_index, $target['occurrence'] );
		}
		if ( is_wp_error( $match ) ) {
			return self::envelope_from_helper_error( $match, 'module', $post_id );
		}

		if ( isset( $match['block'] ) && is_array( $match['block'] ) ) {
			$raw_block = serialize_block( $match['block'] );
			$attrs     = isset( $match['attrs'] ) && is_array( $match['attrs'] ) ? $match['attrs'] : [];
		} else {
			$raw_block = substr( $content, (int) $match['start'], (int) $match['end'] - (int) $match['start'] );
			$attrs     = self::extract_attrs_from_block_markup( $raw_block );
			if ( is_wp_error( $attrs ) ) {
				return self::envelope_from_helper_error( $attrs, 'module', $post_id );
			}
		}
		$raw_len = strlen( $raw_block );

		$response = [
			'id'         => $post->ID,
			'post_id'    => $post->ID,
			'post_type'  => $post->post_type,
			'post_title' => $post->post_title,
			'target'     => [
				'mode'       => $target['mode'],
				'value'      => $target['needle'],
				'occurrence' => $target['occurrence'],
			],
			'module'     => [
				'block_name'    => self::module_block_name( $match['type'] ),
				'block_type'    => $match['type'],
				'admin_label'   => self::module_admin_label_from_attrs( $attrs ),
				'auto_index'    => $match['auto_index'] ?? '',
				'matched_by'    => $match['matched_by'],
				'target_desc'   => $match['target_desc'],
				'text_preview'  => self::module_text_preview_from_attrs( $attrs ),
				'bounds'        => [
					'start'  => (int) $match['start'],
					'end'    => (int) $match['end'],
					'length' => isset( $match['block'] ) ? $raw_len : (int) $match['end'] - (int) $match['start'],
				],
				'attrs_summary' => self::module_attrs_summary( $attrs ),
			],
		];

		if ( array_key_exists( 'total_matches', $match ) ) {
			$response['module']['total_matches'] = $match['total_matches'];
		}

		if ( $full ) {
			$response['module']['attrs'] = (object) $attrs;
			$response['module']['raw']   = $raw_block;
		}

		return self::envelope_success( $response );
	}

	/** Divi expands references on REST GET but not POST. Never target rendered copies. */
	private static function stored_page_blocks( string $content ): array {
		return false === strpos( $content, 'wp:divi/global-layout' )
			? parse_blocks( $content )
			: ( new WP_Block_Parser() )->parse( $content );
	}

	/**
	 * Locate an indexed opener without reserializing siblings. Walk the public
	 * parse tree and the original delimiters together. Core recovers from bad
	 * markup, so require a complete match even after finding the target.
	 */
	private static function stored_module_scan( string $content, string $index = '' ): ?array {
		if ( '' === $index && false === strpos( $content, 'wp:divi/global-layout' ) ) {
			return [ 'search' => $content, 'match' => null ];
		}
		// Mask whole references, including saved child snapshots. Keep byte
		// positions identical so selectors never splice a rendered document.
		$search = '';
		$from   = 0;
		$hidden = null;
		$pending = array_reverse( self::stored_page_blocks( $content ) );
		$parents = [];
		$counts  = [];
		$offset  = 0;
		$match   = null;
		while ( preg_match( '~<!--\s*/?wp:~i', $content, $marker, PREG_OFFSET_CAPTURE, $offset ) ) {
			$pos = $marker[0][1];
			$end = strpos( $content, '-->', $pos );
			if ( false === $end ) {
				return null;
			}
			$offset  = $end + 3;
			$comment = substr( $content, $pos, $offset - $pos );
			if ( ! preg_match( '~\A<!--\s+(/?)wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\s+(?:(\{.*\})\s+)?(/?)-->\z~s', $comment, $parts ) ) {
				return null;
			}
			$name = false === strpos( $parts[2], '/' ) ? 'core/' . $parts[2] : $parts[2];
			$void = '/' === $parts[4];
			if ( '/' === $parts[1] ) {
				if ( $void || '' !== $parts[3] || $pending || ! $parents ) {
					return null;
				}
				list( $parent, $pending ) = array_pop( $parents );
				if ( $parent !== $name ) {
					return null;
				}
				if ( count( $parents ) === $hidden ) {
					$search .= str_repeat( ' ', $offset - $from );
					$from = $offset;
					$hidden = null;
				}
				continue;
			}

			do {
				$block = array_pop( $pending );
			} while ( $block && empty( $block['blockName'] ) );
			$attrs = '' === $parts[3] ? [] : json_decode( $parts[3], true );
			if ( ! is_array( $attrs ) || $name !== ( $block['blockName'] ?? null ) || $attrs !== $block['attrs'] ) {
				return null;
			}
			if ( ! $void ) {
				$parents[] = [ $name, $pending ];
				$pending   = array_reverse( $block['innerBlocks'] );
			} elseif ( $block['innerBlocks'] ) {
				return null;
			}

			if ( null !== $hidden ) {
				continue;
			}
			if ( 'divi/global-layout' === $name ) {
				$search .= substr( $content, $from, $pos - $from );
				if ( $void ) {
					$search .= str_repeat( ' ', $offset - $pos );
					$from = $offset;
				} else {
					$hidden = count( $parents ) - 1;
					$from = $pos;
				}
				continue;
			}
			$type = self::module_target_type( $name );
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
			if ( $index !== $type . ':' . $counts[ $type ] || ! self::is_supported_divi_module( $name ) ) {
				continue;
			}
			// Count noncanonical openers, but retain the narrow bare Text exception.
			$bare = '<!-- wp:divi/text /-->' === $comment;
			if ( $bare || 0 === strpos( $comment, '<!-- wp:' . $name . ' {' ) ) {
				$match = [
					'pos'             => $pos,
					'comment_end'     => $offset,
					'comment'         => $comment,
					'type'            => $type,
					'is_self_closing' => $void,
					'bare_text'       => $bare,
				];
			}
		}
		if ( $parents || array_filter( array_column( $pending, 'blockName' ) ) ) {
			return null;
		}
		return [ 'search' => $search . substr( $content, $from ), 'match' => $match ];
	}

	/**
	 * Update a specific module's attributes by admin label, text content, or auto_index.
	 * Attrs use dot notation: "content.decoration.headingFont.h2.font.desktop.value.color" => "#ff0000"
	 *
	 * For paths whose segments contain literal dots (e.g. Composable Settings preset slots like
	 * `groupPreset["title.decoration.spacing"]`), escape the inner dots with `\.` —
	 * `groupPreset.title\\.decoration\\.spacing.presetId` writes the literal-dot key intact.
	 *
	 * Targeting modes (in priority order):
	 * 1. auto_index — match by type:N counter (e.g. "text:5", "icon:3")
	 * 2. label — match by meta.adminLabel (exact), with optional occurrence
	 * 3. match_text — match by innerContent text (substring, first match)
	 */
	public static function module_update( $request ) {
		$post_id = absint( $request['id'] );
		$attrs   = $request->get_param( 'attrs' );
		$dry_run = (bool) $request->get_param( 'dry_run' );
		$backup  = self::rollback_snapshot_requested( $request );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$expected_checksum = $request->get_param( 'expected_checksum' );
		$checksum_error = self::expected_post_content_checksum_error( $post, $expected_checksum, 'module' );
		if ( is_wp_error( $checksum_error ) ) {
			return self::envelope_from_content_write_error( $checksum_error );
		}

		// Selector validation (missing / ambiguous / malformed auto_index)
		// is centralized in resolve_module_target().
		$target = self::resolve_module_target( $request );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}

		if ( ! is_array( $attrs ) ) {
			return self::envelope_error(
				'invalid_input',
				'attrs must be an object or associative array.',
				null,
				400,
				[ 'field' => 'attrs', 'received_type' => gettype( $attrs ) ]
			);
		}

		// Map helper output back to the local variables the rest of this
		// handler uses. Kept rather than rewriting downstream to minimize
		// risk; the inline parsing block is replaced, not the walk.
		$label      = 'label'      === $target['mode'] ? $target['needle'] : '';
		$match_text = 'match_text' === $target['mode'] ? $target['needle'] : '';
		$auto_index = 'auto_index' === $target['mode'] ? $target['needle'] : '';
		$occurrence = $target['occurrence'];
		// Internal mode tag — preserves the existing `'text'` vs `'match_text'`
		// distinction used by the walk below.
		$mode = 'match_text' === $target['mode'] ? 'text' : $target['mode'];

		$content = $post->post_content;

		// Build the search needle for label mode.
		$needle = 'label' === $mode
			? '"adminLabel":{"desktop":{"value":"' . $label . '"}}'
			: '';

		$all_matches = [];
		$scan = self::stored_module_scan( $content, $auto_index );
		$found_match = $scan['match'] ?? null;
		if ( 'auto_index' === $mode && null === $found_match ) {
			$preflight = self::assert_divi_full_content_safe_for_write( $content );
			if ( is_wp_error( $preflight ) ) {
				return self::envelope_from_content_write_error( $preflight );
			}
		}

		if ( null === $scan && false !== strpos( $content, 'wp:divi/global-layout' ) ) {
			return self::envelope_error( 'invalid_input', 'Cannot safely isolate global layouts. Check the stored block markup.', null, 400 );
		}
		$search = $scan['search'] ?? '';
		$prefix_len = strlen( '<!-- wp:' );
		$offset     = 0;
		while ( 'auto_index' !== $mode && false !== ( $pos = strpos( $search, '<!-- wp:', $offset ) ) ) {
			$search_from = $pos + $prefix_len;
			$comment_close = strpos( $search, '-->', $search_from );
			if ( ! preg_match( '/\G([a-z0-9_-]+\/[a-z0-9_-]+)(?=\s|\/|-->)/i', $search, $name_match, 0, $search_from ) ) {
				$offset = $search_from;
				continue;
			}
			$name = $name_match[1];
			$type_end = $search_from + strlen( $name );
			if ( ! self::is_supported_divi_module( $name ) ) {
				$offset = false === $comment_close ? $type_end : $comment_close + 3;
				continue;
			}
			$type = self::module_target_type( $name );

			$next_char = isset( $search[ $type_end + 1 ] ) ? $search[ $type_end + 1 ] : '';
			$has_json  = ( ' ' === $search[ $type_end ] && '{' === $next_char );
			if ( ! $has_json && ( false === $comment_close
				|| ! preg_match( '/\A\s+\/?-->\z/', substr( $search, $type_end, $comment_close + 3 - $type_end ) ) ) ) {
				$offset = false !== $comment_close ? $comment_close + 3 : $type_end;
				continue;
			}

			if ( ! $has_json ) {
				// Skip to end of comment for non-JSON blocks.
				$skip_end = strpos( $search, '-->', $pos );
				$offset   = $skip_end ? $skip_end + 3 : $type_end;
				continue;
			}

			$container  = strpos( $search, '-->', $pos );

			if ( false === $container ) {
				break;
			}

			$is_self_closing = '/' === substr( rtrim( substr( $search, $pos, $container - $pos ) ), -1 );
			$comment_end     = $container + 3;
			$comment         = substr( $search, $pos, $comment_end - $pos );

			$match_info = [
				'pos'             => $pos,
				'comment_end'     => $comment_end,
				'comment'         => $comment,
				'type'            => $type,
				'is_self_closing' => $is_self_closing,
				'bare_text'       => false,
			];

			if ( 'label' === $mode ) {
				if ( false !== strpos( $comment, $needle ) ) {
					$all_matches[] = $match_info;
				}
			} else {
				// Text matching: first match in document order wins.
				if ( false !== stripos( $comment, $match_text ) ) {
					$found_match = $match_info;
					break;
				}
			}

			$offset = $comment_end;
		}

		// For label mode, apply occurrence.
		$total_matches = 0;
		if ( 'label' === $mode ) {
			$total_matches = count( $all_matches );
			if ( 0 === $total_matches ) {
				return self::envelope_error(
					'not_found',
					"No module found with admin label '{$label}' on page #{$post_id}.",
					'Use diviops_page_get_layout to verify available admin labels.',
					404,
					[ 'target_kind' => 'module', 'target_mode' => 'label', 'target_value' => $label, 'page_id' => $post_id ]
				);
			}
			if ( $occurrence < 1 || $occurrence > $total_matches ) {
				return self::envelope_error(
					'invalid_input',
					"Requested occurrence {$occurrence} but only {$total_matches} module(s) match label '{$label}'.",
					null,
					400,
					[
						'field'         => 'occurrence',
						'reason'        => 'invalid_occurrence',
						'target_kind'   => 'module',
						'target_mode'   => 'label',
						'target_value'  => $label,
						'received'      => $occurrence,
						'total_matches' => $total_matches,
					]
				);
			}
			$found_match = $all_matches[ $occurrence - 1 ];
		}

		if ( ! $found_match ) {
			$target_desc = 'auto_index' === $mode ? $auto_index : "text '{$match_text}'";
			return self::envelope_error(
				'not_found',
				"No module found matching {$target_desc} on page #{$post_id}.",
				'Use diviops_page_get_layout to verify available auto_index targets and module text.',
				404,
				[ 'target_kind' => 'module', 'target_mode' => $mode, 'target_value' => $mode === 'auto_index' ? $auto_index : $match_text, 'page_id' => $post_id ]
			);
		}

		// Extract JSON attrs from the matched block.
		$comment         = $found_match['comment'];
		$is_self_closing = $found_match['is_self_closing'];
		$type            = $found_match['type'];
		$pos             = $found_match['pos'];
		$comment_end     = $found_match['comment_end'];

		$json_start = strpos( $comment, '{' );
		$json_end   = strrpos( $comment, '}', strrpos( $comment, '-->' ) - strlen( $comment ) );

		if ( ! $found_match['bare_text'] && ( false === $json_start || false === $json_end ) ) {
			return self::envelope_error(
				'divi_error',
				'Could not parse block attributes on the matched module.',
				'Re-save the page through the Visual Builder to regenerate canonical block markup.',
				500,
				[ 'page_id' => $post_id, 'block_type' => $type ]
			);
		}

		$json_str    = $found_match['bare_text'] ? '{}' : substr( $comment, $json_start, $json_end - $json_start + 1 );
		$block_attrs = json_decode( $json_str, true );

		// Record which positions held {} before the assoc decode collapsed
		// them to [] — restored after the dot-path mutation so the re-encode
		// keeps the block's untouched empty buckets canonical (#901).
		$empty_object_paths = [];
		$objects_decoded    = json_decode( $json_str );
		if ( is_object( $objects_decoded ) ) {
			$empty_object_paths = self::collect_empty_object_paths( $objects_decoded );
		}

		if ( ! is_array( $block_attrs ) ) {
			return self::envelope_error(
				'divi_error',
				'Could not parse block attributes on the matched module.',
				'Re-save the page through the Visual Builder to regenerate canonical block markup.',
				500,
				[ 'page_id' => $post_id, 'block_type' => $type ]
			);
		}

		$content_slot_mismatch = self::find_module_update_content_slot_mismatch( $type, $attrs );
		if ( null !== $content_slot_mismatch ) {
			$content_slot_mismatch['target_kind']  = 'module';
			$content_slot_mismatch['target_mode']  = $target['mode'];
			$content_slot_mismatch['target_value'] = $target['needle'];
			$content_slot_mismatch['page_id']      = $post_id;

			return self::envelope_error(
				'invalid_input',
				"Attr path '{$content_slot_mismatch['path']}' targets a content slot that does not belong to divi/{$type}.",
				'Use diviops_module_get or diviops_page_get_layout to confirm the matched block type; prefer auto_index for generic text matches.',
				400,
				$content_slot_mismatch
			);
		}

		// Capture before-state per path so dry_run can surface the would-change.
		$before_values = [];
		if ( $dry_run ) {
			foreach ( $attrs as $path => $_unused ) {
				$keys = self::split_dot_path( $path );
				$cur  = $block_attrs;
				foreach ( $keys as $key ) {
					if ( is_array( $cur ) && array_key_exists( $key, $cur ) ) {
						$cur = $cur[ $key ];
					} else {
						$cur = null;
						break;
					}
				}
				$before_values[ $path ] = $cur;
			}
		}

		// Keep decoded values for semantic no-op detection before serialization.
		$original_block_attrs = $block_attrs;
		// Apply dot-notation attrs.
		foreach ( $attrs as $path => $value ) {
			$keys = self::split_dot_path( $path );
			$ref  = &$block_attrs;
			foreach ( $keys as $i => $key ) {
				if ( $i === count( $keys ) - 1 ) {
					$ref[ $key ] = $value;
				} else {
					if ( ! isset( $ref[ $key ] ) || ! is_array( $ref[ $key ] ) ) {
						$ref[ $key ] = [];
					}
					$ref = &$ref[ $key ];
				}
			}
			unset( $ref );
		}

		if ( $found_match['bare_text'] && [] === $attrs ) {
			$preflight = self::assert_divi_full_content_safe_for_write( $content, 'content' );
			if ( is_wp_error( $preflight ) ) {
				return self::envelope_from_content_write_error( $preflight );
			}
		}

		// Bind previews and semantic no-ops as well as writes to fresh stored bytes.
		$checksum_error = self::expected_post_content_checksum_error( $post, $expected_checksum, 'module', true );
		if ( is_wp_error( $checksum_error ) ) {
			return self::envelope_from_content_write_error( $checksum_error );
		}
		if ( $dry_run ) {
			$target_desc = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : "text:{$match_text}" );
			$changes     = [];
			foreach ( $attrs as $path => $value ) {
				$changes[] = [
					'kind'   => 'module.update',
					'target' => "page#{$post_id}/{$type}/{$target_desc}#{$path}",
					'before' => $before_values[ $path ] ?? null,
					'after'  => $value,
				];
			}
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_module_update', [ 'tool_operation' => 'module.update', 'target' => $target_desc, 'updated' => array_keys( $attrs ) ] ) ] : [];
			return self::dry_run_response(
				"Would update " . count( $attrs ) . " attr path(s) on module '{$target_desc}' (page #{$post_id}, type {$type}).",
				$changes,
				[],
				$extra
			);
		}

		// Already-present values must not claim a write or normalize stored bytes.
		// Preserve the existing empty-update behavior outside bare Text repair.
		if ( ( $found_match['bare_text'] && [] === $attrs )
			|| ( [] !== $attrs && $original_block_attrs === $block_attrs ) ) {
			$preflight = self::assert_divi_full_content_safe_for_write( $content, 'content' );
			if ( is_wp_error( $preflight ) ) {
				return self::envelope_from_content_write_error( $preflight );
			}
			$target_desc = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : "text:{$match_text}" );
			$response = [
				'success'    => true,
				'page_id'    => $post_id,
				'matched_by' => $mode,
				'target'     => $target_desc,
				'updated'    => [],
				'noop'       => true,
				'message'    => "Module '{$target_desc}' already has the requested attr values (no-op).",
			];
			if ( 'label' === $mode && $total_matches > 1 ) {
				$response['occurrence']    = $occurrence;
				$response['total_matches'] = $total_matches;
			}
			$snapshot = $backup ? self::rollback_snapshot_noop_for_post_write( $post, 'diviops_module_update', [ 'tool_operation' => 'module.update', 'target' => $target_desc, 'updated' => [] ] ) : null;
			return self::envelope_success( self::rollback_snapshot_add_to_response( $response, $snapshot ) );
		}

		// Re-encode and replace.
		if ( ! empty( $empty_object_paths ) ) {
			$block_attrs = self::restore_empty_objects( $block_attrs, $empty_object_paths );
		}
		// An untouched empty object root must not re-encode as a JSON array.
		if ( [] === $block_attrs && is_object( $objects_decoded ) ) {
			$block_attrs = new stdClass();
		}
		$new_json = self::serialize_block_attrs_canonical( $block_attrs );
		if ( null === $new_json ) {
			return self::envelope_error(
				'divi_error',
				'Could not serialize block attributes on the matched module.',
				'Check the supplied module attribute values for JSON-serializable data.',
				500
			);
		}
		$prefix      = '<!-- wp:' . self::module_block_name( $type ) . ' ';
		$suffix      = $is_self_closing ? ' /-->' : ' -->';
		$new_comment = $prefix . $new_json . $suffix;

		$content = substr_replace( $content, $new_comment, $pos, $comment_end - $pos );

		$target_desc = '';
		$matched_by  = $mode;
		if ( 'auto_index' === $mode ) {
			$target_desc = $auto_index;
		} elseif ( 'label' === $mode ) {
			$target_desc = $label;
		} else {
			$target_desc = "text:{$match_text}";
		}

		// Serialization is complete; refuse drift before creating any backup or writing.
		$checksum_error = self::expected_post_content_checksum_error( $post, $expected_checksum, 'module', true );
		if ( is_wp_error( $checksum_error ) ) {
			return self::envelope_from_content_write_error( $checksum_error );
		}
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_module_update', [ 'tool_operation' => 'module.update', 'target' => $target_desc, 'updated' => array_keys( $attrs ) ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$result = self::update_post_content_with_integrity_guard(
			$post_id,
			$content,
			'module',
			"page #{$post_id} module update",
			(string) $post->post_content
		);

		if ( is_wp_error( $result ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $result );
				$result   = self::rollback_snapshot_error_with_summary( $result, $snapshot );
			}
			return self::envelope_from_content_write_error( $result );
		}

		self::invalidate_divi_cache( $post_id );
		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $content );
		}

		$response = [
			'success'    => true,
			'page_id'    => $post_id,
			'matched_by' => $matched_by,
			'target'     => $target_desc,
			'updated'    => array_keys( $attrs ),
			'message'    => "Module '{$target_desc}' updated successfully.",
		];

		if ( 'label' === $mode && $total_matches > 1 ) {
			$response['occurrence']    = $occurrence;
			$response['total_matches'] = $total_matches;
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( $response, $snapshot ) );
	}

	/**
	 * Read-only fallback for `module_get` when the legacy string scanner sees
	 * malformed closing tags that WordPress's block parser can still parse.
	 */
	private static function find_block_for_read_with_parser( $content, $label, $match_text, $auto_index, $occurrence = 1 ) {
		if ( '' !== $auto_index ) {
			$mode = 'auto_index';
		} elseif ( '' !== $label ) {
			$mode = 'label';
		} elseif ( '' !== $match_text ) {
			$mode = 'text';
		} else {
			return new WP_Error( 'missing_target', 'One of "label", "match_text", or "auto_index" is required', [ 'status' => 400 ] );
		}

		$ai_type   = '';
		$ai_target = 0;
		if ( 'auto_index' === $mode ) {
			$parts = explode( ':', $auto_index );
			if ( 2 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[1] ) || (int) $parts[1] < 1 ) {
				return new WP_Error( 'invalid_auto_index', "auto_index must be 'type:N' format with N >= 1", [ 'status' => 400 ] );
			}
			$ai_type   = $parts[0];
			$ai_target = (int) $parts[1];
		}

		$blocks       = self::stored_page_blocks( $content );
		$type_counts  = [];
		$flat_modules = [];
		self::collect_readable_divi_blocks( $blocks, $flat_modules, $type_counts );

		$all_matches = [];
		$found_match = null;
		foreach ( $flat_modules as $entry ) {
			if ( 'auto_index' === $mode ) {
				if ( $entry['type'] === $ai_type && $entry['auto_index'] === "{$ai_type}:{$ai_target}" ) {
					$found_match = $entry;
					break;
				}
			} elseif ( 'label' === $mode ) {
				if ( $entry['admin_label'] === $label ) {
					$all_matches[] = $entry;
				}
			} elseif ( false !== stripos( $entry['search_markup'], $match_text ) ) {
				$found_match = $entry;
				break;
			}
		}

		if ( 'label' === $mode ) {
			if ( empty( $all_matches ) ) {
				return new WP_Error(
					'block_not_found',
					"No block found with admin label '{$label}'",
					[ 'status' => 404, 'target_mode' => 'label', 'target_value' => $label ]
				);
			}
			if ( $occurrence < 1 || $occurrence > count( $all_matches ) ) {
				return new WP_Error(
					'invalid_occurrence',
					"Requested occurrence {$occurrence} but only " . count( $all_matches ) . " block(s) match label '{$label}'",
					[
						'status'        => 400,
						'target_mode'   => 'label',
						'target_value'  => $label,
						'received'      => $occurrence,
						'total_matches' => count( $all_matches ),
					]
				);
			}
			$found_match = $all_matches[ $occurrence - 1 ];
			$found_match['total_matches'] = count( $all_matches );
		}

		if ( ! $found_match ) {
			$target_desc  = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : "text '{$match_text}'" );
			$target_value = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : $match_text );
			$emit_mode    = 'text' === $mode ? 'match_text' : $mode;
			return new WP_Error(
				'block_not_found',
				"No block found matching {$target_desc}",
				[ 'status' => 404, 'target_mode' => $emit_mode, 'target_value' => $target_value ]
			);
		}

		$target_desc = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : "text:{$match_text}" );

		return array_merge( $found_match, [
			'matched_by'  => $mode,
			'target_desc' => $target_desc,
			'start'       => 0,
			'end'         => strlen( serialize_block( $found_match['block'] ) ),
		] );
	}

	private static function collect_readable_divi_blocks( array $blocks, array &$flat_modules, array &$type_counts ) {
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( 'divi/global-layout' === $name ) {
				continue;
			}
			if ( self::is_supported_divi_module( $name ) ) {
				$type = self::module_target_type( $name );
				if ( ! isset( $type_counts[ $type ] ) ) {
					$type_counts[ $type ] = 0;
				}
				$type_counts[ $type ]++;

				$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
				$shallow = $block;
				$shallow['innerBlocks']  = [];
				$shallow['innerContent'] = [];

				$flat_modules[] = [
					'block'         => $block,
					'attrs'         => $attrs,
					'type'          => $type,
					'auto_index'    => $type . ':' . $type_counts[ $type ],
					'admin_label'   => self::module_admin_label_from_attrs( $attrs ),
					'search_markup' => serialize_block( $shallow ),
				];
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
				self::collect_readable_divi_blocks( $block['innerBlocks'], $flat_modules, $type_counts );
			}
		}
	}

	/**
	 * Collect parser-backed module targets with their tree paths.
	 *
	 * Paths contain the child index at each level, starting from the top-level
	 * parse_blocks() array. The walk is document-order/top-down, matching
	 * collect_readable_divi_blocks() and parse_block_tree().
	 */
	private static function collect_parser_move_blocks( array $blocks, array &$flat_modules, array &$type_counts, array $parent_path = [] ) {
		foreach ( $blocks as $index => $block ) {
			$path = array_merge( $parent_path, [ $index ] );
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( 'divi/global-layout' === $name ) {
				continue;
			}
			if ( self::is_supported_divi_module( $name ) ) {
				$type = self::module_target_type( $name );
				$type_counts[ $type ] = ( $type_counts[ $type ] ?? 0 ) + 1;
				$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
				$shallow = $block;
				$shallow['innerBlocks']  = [];
				$shallow['innerContent'] = [];

				$flat_modules[] = [
					'path'          => $path,
					'type'          => $type,
					'auto_index'    => $type . ':' . $type_counts[ $type ],
					'admin_label'   => self::module_admin_label_from_attrs( $attrs ),
					'search_markup' => serialize_block( $shallow ),
				];
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
				self::collect_parser_move_blocks( $block['innerBlocks'], $flat_modules, $type_counts, $path );
			}
		}
	}

	/** Resolve one already-validated selector against parser-backed entries. */
	private static function resolve_parser_move_target( array $entries, array $target ) {
		$matches = [];
		foreach ( $entries as $entry ) {
			$matched = false;
			if ( 'auto_index' === $target['mode'] ) {
				$matched = $entry['auto_index'] === $target['needle'];
			} elseif ( 'label' === $target['mode'] ) {
				$matched = $entry['admin_label'] === $target['needle'];
			} else {
				$matched = false !== stripos( $entry['search_markup'], $target['needle'] );
			}
			if ( $matched ) {
				$matches[] = $entry;
				if ( 'label' !== $target['mode'] ) {
					break;
				}
			}
		}

		if ( empty( $matches ) ) {
			return new WP_Error(
				'block_not_found',
				"No block found matching {$target['needle']}",
				[ 'status' => 404, 'target_mode' => $target['mode'], 'target_value' => $target['needle'] ]
			);
		}
		if ( 'label' === $target['mode'] && $target['occurrence'] > count( $matches ) ) {
			return new WP_Error(
				'invalid_occurrence',
				"Requested occurrence {$target['occurrence']} but only " . count( $matches ) . " block(s) match label '{$target['needle']}'",
				[
					'status'        => 400,
					'target_mode'   => 'label',
					'target_value'  => $target['needle'],
					'received'      => $target['occurrence'],
					'total_matches' => count( $matches ),
				]
			);
		}

		$match = 'label' === $target['mode'] ? $matches[ $target['occurrence'] - 1 ] : $matches[0];
		$match['target_desc'] = 'match_text' === $target['mode'] ? 'text:' . $target['needle'] : $target['needle'];
		return $match;
	}

	/** Whether $prefix is the same path as, or an ancestor of, $path. */
	private static function parser_path_is_prefix( array $prefix, array $path ): bool {
		return count( $prefix ) <= count( $path ) && $prefix === array_slice( $path, 0, count( $prefix ) );
	}

	/**
	 * Return the sibling array addressed by a parent path.
	 */
	private static function &parser_siblings_at_path( array &$blocks, array $parent_path ) {
		$siblings = &$blocks;
		foreach ( $parent_path as $index ) {
			$siblings = &$siblings[ $index ]['innerBlocks'];
		}
		return $siblings;
	}

	/** Return the parsed block addressed by a non-empty tree path. */
	private static function &parser_block_at_path( array &$blocks, array $path ) {
		$siblings = &$blocks;
		foreach ( $path as $depth => $index ) {
			$block = &$siblings[ $index ];
			if ( $depth < count( $path ) - 1 ) {
				$siblings = &$block['innerBlocks'];
			}
		}
		return $block;
	}

	/** Find the innerContent offset corresponding to a child index. */
	private static function parser_child_placeholder_offset( array $inner_content, int $child_index ) {
		$seen = 0;
		foreach ( $inner_content as $offset => $chunk ) {
			if ( null !== $chunk ) {
				continue;
			}
			if ( $seen === $child_index ) {
				return $offset;
			}
			$seen++;
		}
		return null;
	}

	/** Refuse parsed trees whose child/placeholder mapping is ambiguous. */
	private static function validate_parser_move_placeholders( array $blocks ) {
		foreach ( $blocks as $block ) {
			$children = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : [];
			$chunks   = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : [];
			if ( count( $children ) !== count( array_filter( $chunks, static function ( $chunk ) { return null === $chunk; } ) ) ) {
				return new WP_Error(
					'parse_error',
					"Parser-backed parent '{$block['blockName']}' has an ambiguous innerBlocks/innerContent mapping.",
					[ 'status' => 500, 'reason' => 'malformed_parent', 'block_type' => $block['blockName'] ]
				);
			}
			$error = self::validate_parser_move_placeholders( $children );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
		}
		return null;
	}

	/**
	 * Safely move a parsed block and keep parent placeholder arrays aligned.
	 */
	private static function move_block_with_parser( string $content, array $source_target, array $target_target, string $position ) {
		$blocks       = self::enrich_blocks_with_empty_object_paths( self::stored_page_blocks( $content ), $content );
		$entries      = [];
		$type_counts  = [];
		$mapping_error = self::validate_parser_move_placeholders( $blocks );
		if ( is_wp_error( $mapping_error ) ) {
			return $mapping_error;
		}
		self::collect_parser_move_blocks( $blocks, $entries, $type_counts );

		$source = self::resolve_parser_move_target( $entries, $source_target );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$target = self::resolve_parser_move_target( $entries, $target_target );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		if ( self::parser_path_is_prefix( $source['path'], $target['path'] ) || self::parser_path_is_prefix( $target['path'], $source['path'] ) ) {
			return new WP_Error( 'module.overlap', 'Source and target blocks overlap — cannot move a block inside itself.', [ 'status' => 400 ] );
		}

		$source_parent_path = array_slice( $source['path'], 0, -1 );
		$target_parent_path = array_slice( $target['path'], 0, -1 );
		$source_index       = (int) end( $source['path'] );
		$target_index       = (int) end( $target['path'] );
		$is_noop = $source_parent_path === $target_parent_path
			&& ( ( 'before' === $position && $source_index + 1 === $target_index )
				|| ( 'after' === $position && $target_index + 1 === $source_index ) );

		if ( $is_noop ) {
			return [ 'content' => $content, 'source' => $source, 'target' => $target, 'noop' => true ];
		}

		$source_siblings = &self::parser_siblings_at_path( $blocks, $source_parent_path );
		if ( ! array_key_exists( $source_index, $source_siblings ) ) {
			return new WP_Error( 'parse_error', 'Parser-backed source path no longer resolves.', [ 'status' => 500 ] );
		}
		$moved_block = $source_siblings[ $source_index ];
		if ( ! empty( $source_parent_path ) ) {
			$source_parent = &self::parser_block_at_path( $blocks, $source_parent_path );
			$placeholder = self::parser_child_placeholder_offset( $source_parent['innerContent'] ?? [], $source_index );
			if ( null === $placeholder ) {
				return new WP_Error( 'parse_error', 'Parser-backed source parent has no matching innerContent placeholder.', [ 'status' => 500, 'reason' => 'malformed_parent' ] );
			}
			array_splice( $source_parent['innerContent'], $placeholder, 1 );
		}
		array_splice( $source_siblings, $source_index, 1 );
		unset( $source_siblings, $source_parent );

		// Removing a sibling shifts the first path component below that parent.
		if ( self::parser_path_is_prefix( $source_parent_path, $target['path'] ) ) {
			$depth = count( $source_parent_path );
			if ( $target['path'][ $depth ] > $source_index ) {
				$target['path'][ $depth ]--;
			}
		}

		$target_parent_path = array_slice( $target['path'], 0, -1 );
		$target_index       = (int) end( $target['path'] );
		$insert_index       = $target_index + ( 'after' === $position ? 1 : 0 );
		$target_siblings    = &self::parser_siblings_at_path( $blocks, $target_parent_path );
		if ( ! array_key_exists( $target_index, $target_siblings ) ) {
			return new WP_Error( 'parse_error', 'Parser-backed target path no longer resolves.', [ 'status' => 500 ] );
		}
		if ( ! empty( $target_parent_path ) ) {
			$target_parent = &self::parser_block_at_path( $blocks, $target_parent_path );
			if ( $insert_index < count( $target_siblings ) ) {
				$placeholder = self::parser_child_placeholder_offset( $target_parent['innerContent'] ?? [], $insert_index );
			} else {
				$last_placeholder = self::parser_child_placeholder_offset( $target_parent['innerContent'] ?? [], count( $target_siblings ) - 1 );
				$placeholder = null === $last_placeholder ? null : $last_placeholder + 1;
			}
			if ( null === $placeholder ) {
				return new WP_Error( 'parse_error', 'Parser-backed target parent has no matching innerContent insertion point.', [ 'status' => 500, 'reason' => 'malformed_parent' ] );
			}
			array_splice( $target_parent['innerContent'], $placeholder, 0, [ null ] );
		}
		array_splice( $target_siblings, $insert_index, 0, [ $moved_block ] );

		return [
			'content' => serialize_blocks( self::restore_blocks_empty_objects( $blocks ) ),
			'source'  => $source,
			'target'  => $target,
			'noop'    => false,
		];
	}

	/** Preserve parser-fallback context when adapting a move helper failure. */
	private static function envelope_parser_move_error( $error, int $post_id, array $source_target, array $target_target ) {
		$code = (string) $error->get_error_code();
		$data = array_merge(
			(array) $error->get_error_data(),
			[
				'page_id'             => $post_id,
				'parser_fallbackable' => true,
				'source'              => [ 'mode' => $source_target['mode'], 'value' => $source_target['needle'] ],
				'target'              => [ 'mode' => $target_target['mode'], 'value' => $target_target['needle'] ],
			]
		);
		if ( 'module.overlap' === $code ) {
			return self::envelope_error(
				'module.overlap',
				$error->get_error_message(),
				'Pick distinct source and target modules; verify with diviops_page_get_layout.',
				400,
				$data
			);
		}
		if ( 'parse_error' === $code ) {
			return self::envelope_error(
				'divi_error',
				$error->get_error_message(),
				'Re-save the page through the Visual Builder to regenerate canonical block markup, then retry.',
				500,
				$data
			);
		}
		$error->add_data( $data );
		return self::envelope_from_helper_error( $error, 'module', $post_id );
	}

	/**
	 * Find a block by label, match_text, or auto_index and return its full bounds.
	 *
	 * Returns the block's start/end positions in the content string, including
	 * inner blocks and closing tag for container blocks.
	 *
	 * @param string $content    Page content.
	 * @param string $label      Admin label (exact match). Empty to skip.
	 * @param string $match_text Text search (case-insensitive substring). Empty to skip.
	 * @param string $auto_index Auto-index in "type:N" format. Empty to skip.
	 * @param int    $occurrence Which label match to target (1-based).
	 * @return array|WP_Error    ['start', 'end', 'type', 'matched_by', 'target_desc'] or WP_Error.
	 */
	private static function find_block( $content, $label, $match_text, $auto_index, $occurrence = 1 ) {
		$content = self::stored_module_scan( $content )['search'] ?? '';
		// Determine targeting mode.
		$mode = '';
		if ( '' !== $auto_index ) {
			$mode = 'auto_index';
		} elseif ( '' !== $label ) {
			$mode = 'label';
		} elseif ( '' !== $match_text ) {
			$mode = 'text';
		} else {
			return new WP_Error( 'missing_target', 'One of "label", "match_text", or "auto_index" is required', [ 'status' => 400 ] );
		}

		$needle = 'label' === $mode
			? '"adminLabel":{"desktop":{"value":"' . $label . '"}}'
			: '';

		$ai_type   = '';
		$ai_target = 0;
		if ( 'auto_index' === $mode ) {
			$parts = explode( ':', $auto_index );
			if ( 2 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[1] ) || (int) $parts[1] < 1 ) {
				return new WP_Error( 'invalid_auto_index', "auto_index must be 'type:N' format with N >= 1", [ 'status' => 400 ] );
			}
			$ai_type   = $parts[0];
			$ai_target = (int) $parts[1];
		}

		$prefix_len    = strlen( '<!-- wp:' );
		$offset        = 0;
		$type_counters = [];
		$all_matches   = [];
		$found_match   = null;

		while ( false !== ( $pos = strpos( $content, '<!-- wp:', $offset ) ) ) {
			$search_from = $pos + $prefix_len;
			$comment_close = strpos( $content, '-->', $search_from );
			if ( ! preg_match( '/\G([a-z0-9_-]+\/[a-z0-9_-]+)(?=\s|\/|-->)/i', $content, $name_match, 0, $search_from ) ) {
				$offset = $search_from;
				continue;
			}
			$name = $name_match[1];
			$type_end = $search_from + strlen( $name );
			if ( ! self::is_supported_divi_module( $name ) ) {
				$offset = false === $comment_close ? $type_end : $comment_close + 3;
				continue;
			}
			$type = self::module_target_type( $name );

			if ( ! isset( $type_counters[ $type ] ) ) {
				$type_counters[ $type ] = 0;
			}
			$type_counters[ $type ]++;

			// Determine if self-closing or container.
			$container  = strpos( $content, '-->', $pos );
			if ( false === $container ) {
				break;
			}
			$is_self_closing = '/' === substr( rtrim( substr( $content, $pos, $container - $pos ) ), -1 );
			$comment_end     = $container + 3;
			$comment         = substr( $content, $pos, $comment_end - $pos );

			// Calculate full block end (including inner blocks + closing tag for containers).
			$block_end = $comment_end;
			if ( ! $is_self_closing ) {
				$close_tag     = '<!-- /wp:' . self::module_block_name( $type ) . ' -->';
				$close_tag_len = strlen( $close_tag );
				$open_tag      = '<!-- wp:' . self::module_block_name( $type );
				$open_tag_len  = strlen( $open_tag );
				$depth         = 1;
				$scan          = $comment_end;
				$len           = strlen( $content );

				while ( $depth > 0 && $scan < $len ) {
					$next_open  = strpos( $content, $open_tag, $scan );
					$next_close = strpos( $content, $close_tag, $scan );
					if ( false === $next_close ) {
						break;
					}
					// Validate $next_open is the exact type (not a prefix of a longer name).
					if ( false !== $next_open && $next_open < $next_close ) {
						$char_after = $content[ $next_open + $open_tag_len ] ?? '';
						if ( ' ' === $char_after || '{' === $char_after ) {
							$nested_end = strpos( $content, '-->', $next_open );
							if ( false === $nested_end || '/' !== substr( rtrim( substr( $content, $next_open, $nested_end - $next_open ) ), -1 ) ) $depth++;
						}
						$scan = $next_open + $open_tag_len;
					} else {
						$depth--;
						if ( 0 === $depth ) {
							$block_end = $next_close + $close_tag_len;
						}
						$scan = $next_close + $close_tag_len;
					}
				}

				// If closing tag was never found, the content is malformed.
				if ( $depth > 0 ) {
					return new WP_Error(
						'parse_error',
						"Malformed content: no closing tag found for {$type} block",
						[
							'status'              => 500,
							'reason'              => 'missing_closing_tag',
							'block_type'          => $type,
							'auto_index'          => $type . ':' . $type_counters[ $type ],
							'opening_start'       => $pos,
							'opening_end'         => $comment_end,
							'scan_offset'         => $scan,
							'target_mode'         => 'text' === $mode ? 'match_text' : $mode,
							'target_value'        => 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : $match_text ),
							'parser_fallbackable' => true,
						]
					);
				}
			}

			$match_info = [
				'start'      => $pos,
				'end'        => $block_end,
				'type'       => $type,
				'auto_index' => $type . ':' . $type_counters[ $type ],
			];

			if ( 'auto_index' === $mode ) {
				if ( $type === $ai_type && $type_counters[ $type ] === $ai_target ) {
					$found_match = $match_info;
					break;
				}
			} elseif ( 'label' === $mode ) {
				if ( false !== strpos( $comment, $needle ) ) {
					$all_matches[] = $match_info;
				}
			} else {
				// Search opening comment only (not full block content). This targets
				// leaf modules by their attrs/text, consistent with module_update.
				// Searching full content would match parent containers before children.
				if ( false !== stripos( $comment, $match_text ) ) {
					$found_match = $match_info;
					break;
				}
			}

			$offset = $comment_end;
		}

		// For label mode, apply occurrence.
		if ( 'label' === $mode ) {
			if ( empty( $all_matches ) ) {
				return new WP_Error(
					'block_not_found',
					"No block found with admin label '{$label}'",
					[ 'status' => 404, 'target_mode' => 'label', 'target_value' => $label ]
				);
			}
			if ( $occurrence < 1 || $occurrence > count( $all_matches ) ) {
				return new WP_Error(
					'invalid_occurrence',
					"Requested occurrence {$occurrence} but only " . count( $all_matches ) . " block(s) match label '{$label}'",
					[
						'status'        => 400,
						'target_mode'   => 'label',
						'target_value'  => $label,
						'received'      => $occurrence,
						'total_matches' => count( $all_matches ),
					]
				);
			}
			$found_match = $all_matches[ $occurrence - 1 ] ?? null;
			if ( $found_match ) {
				$found_match['total_matches'] = count( $all_matches );
			}
		}

		if ( ! $found_match ) {
			$target_desc  = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : "text '{$match_text}'" );
			$target_value = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : $match_text );
			$emit_mode    = 'text' === $mode ? 'match_text' : $mode;
			return new WP_Error(
				'block_not_found',
				"No block found matching {$target_desc}",
				[ 'status' => 404, 'target_mode' => $emit_mode, 'target_value' => $target_value ]
			);
		}

		// Build target description.
		if ( 'auto_index' === $mode ) {
			$target_desc = $auto_index;
		} elseif ( 'label' === $mode ) {
			$target_desc = $label;
		} else {
			$target_desc = "text:{$match_text}";
		}

		return array_merge( $found_match, [
			'matched_by'  => $mode,
			'target_desc' => $target_desc,
		] );
	}

	private static function extract_attrs_from_block_markup( string $markup ) {
		$comment_end = strpos( $markup, '-->' );
		if ( false === $comment_end ) {
			return new WP_Error( 'parse_error', 'Malformed block markup: no opening comment terminator found.', [ 'status' => 500 ] );
		}

		$comment    = substr( $markup, 0, $comment_end + 3 );
		$json_start = strpos( $comment, '{' );
		if ( false === $json_start ) {
			return [];
		}

		$json_end = strrpos( $comment, '}' );
		if ( false === $json_end || $json_end < $json_start ) {
			return new WP_Error( 'parse_error', 'Malformed block markup: could not locate a complete attribute JSON object.', [ 'status' => 500 ] );
		}

		$json  = substr( $comment, $json_start, $json_end - $json_start + 1 );
		$attrs = json_decode( $json, true );
		if ( ! is_array( $attrs ) || JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error(
				'parse_error',
				'Malformed block markup: block attributes are not valid JSON.',
				[ 'status' => 500, 'json_error' => json_last_error_msg() ]
			);
		}

		return $attrs;
	}

	private static function module_admin_label_from_attrs( array $attrs ): string {
		$admin_label = self::get_nested_array_value( $attrs, [ 'module', 'meta', 'adminLabel', 'desktop', 'value' ], '' );
		if ( '' === $admin_label ) {
			$admin_label = self::get_nested_array_value( $attrs, [ 'meta', 'adminLabel', 'desktop', 'value' ], '' );
		}
		return is_string( $admin_label ) ? $admin_label : '';
	}

	private static function module_text_preview_from_attrs( array $attrs ): string {
		$paths = [
			[ 'content', 'innerContent', 'desktop', 'value' ],
			[ 'title', 'innerContent', 'desktop', 'value' ],
			[ 'button', 'innerContent', 'desktop', 'value', 'text' ],
		];
		foreach ( $paths as $path ) {
			$value = self::get_nested_array_value( $attrs, $path );
			if ( is_string( $value ) && '' !== $value ) {
				$preview = wp_strip_all_tags( html_entity_decode( $value ) );
				return mb_substr( trim( $preview ), 0, 80 );
			}
		}
		return '';
	}

	private static function module_attrs_summary( array $attrs ): array {
		$summary = [
			'top_level_keys' => array_values( array_keys( $attrs ) ),
			'attr_count'     => self::count_attr_leaves( $attrs ),
		];

		$admin_label = self::module_admin_label_from_attrs( $attrs );
		if ( '' !== $admin_label ) {
			$summary['admin_label'] = $admin_label;
		}

		$text_preview = self::module_text_preview_from_attrs( $attrs );
		if ( '' !== $text_preview ) {
			$summary['text_preview'] = $text_preview;
		}

		$module_preset = self::get_nested_array_value( $attrs, [ 'module', 'meta', 'modulePreset', 'desktop', 'value' ] );
		if ( null !== $module_preset ) {
			$summary['module_preset'] = $module_preset;
		}

		$group_preset = self::get_nested_array_value( $attrs, [ 'groupPreset' ] );
		if ( is_array( $group_preset ) && ! empty( $group_preset ) ) {
			$summary['group_preset_keys'] = array_values( array_keys( $group_preset ) );
		}

		$locked = self::get_nested_array_value( $attrs, [ 'locked', 'desktop', 'value' ] );
		if ( null !== $locked ) {
			$summary['locked'] = $locked;
		}

		return $summary;
	}

	private static function count_attr_leaves( $value ): int {
		if ( ! is_array( $value ) ) {
			return 1;
		}
		if ( empty( $value ) ) {
			return 0;
		}
		$count = 0;
		foreach ( $value as $child ) {
			$count += self::count_attr_leaves( $child );
		}
		return $count;
	}

	/**
	 * Move a module to a new position on the page.
	 */
	public static function module_move( $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'target_kind' => 'page', 'page_id' => $post_id ]
			);
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot edit page #{$post_id}.",
				'Authenticate as a user with edit rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$position = sanitize_key( (string) $request->get_param( 'position' ) );
		if ( ! in_array( $position, [ 'before', 'after' ], true ) ) {
			return self::envelope_error(
				'invalid_input',
				'position must be "before" or "after".',
				null,
				400,
				[ 'field' => 'position', 'allowed' => [ 'before', 'after' ], 'received' => $position ]
			);
		}

		// Source + target selectors share the same validation contract as
		// single-target tools: missing/ambiguous/malformed auto_index all
		// rejected with 400 + context tag so the caller knows which side
		// failed (matters when both sides are passed and only one is bad).
		$source_target = self::resolve_module_target( $request, [
			'label_param'      => 'source_label',
			'match_text_param' => 'source_match_text',
			'auto_index_param' => 'source_auto_index',
			'occurrence_param' => 'source_occurrence',
			'context'          => 'source',
		] );
		if ( is_wp_error( $source_target ) ) {
			return self::envelope_from_helper_error( $source_target, 'module', $post_id );
		}

		$target_target = self::resolve_module_target( $request, [
			'label_param'      => 'target_label',
			'match_text_param' => 'target_match_text',
			'auto_index_param' => 'target_auto_index',
			'occurrence_param' => 'target_occurrence',
			'context'          => 'target',
		] );
		if ( is_wp_error( $target_target ) ) {
			return self::envelope_from_helper_error( $target_target, 'module', $post_id );
		}

		// Map helper output back to the local variables find_block() takes.
		$src_label      = 'label'      === $source_target['mode'] ? $source_target['needle'] : '';
		$src_match_text = 'match_text' === $source_target['mode'] ? $source_target['needle'] : '';
		$src_auto_index = 'auto_index' === $source_target['mode'] ? $source_target['needle'] : '';
		$src_occurrence = $source_target['occurrence'];

		$tgt_label      = 'label'      === $target_target['mode'] ? $target_target['needle'] : '';
		$tgt_match_text = 'match_text' === $target_target['mode'] ? $target_target['needle'] : '';
		$tgt_auto_index = 'auto_index' === $target_target['mode'] ? $target_target['needle'] : '';
		$tgt_occurrence = $target_target['occurrence'];

		$content = $post->post_content;

		// Find both blocks in the original content.
		// Context tag must merge into existing data — `WP_Error::add_data` overwrites
		// `error_data[$code]` rather than merging, so a bare `add_data([ 'context' => ... ])`
		// would drop the helper's structured fields (received, total_matches, target_mode,
		// target_value) onto `additional_data` where envelope_from_helper_error doesn't read.
		$parser_move = null;
		$source      = self::find_block( $content, $src_label, $src_match_text, $src_auto_index, $src_occurrence );
		if ( is_wp_error( $source ) && 'parse_error' === $source->get_error_code() && true === ( $source->get_error_data()['parser_fallbackable'] ?? false ) ) {
			$parser_move = self::move_block_with_parser( $content, $source_target, $target_target, $position );
			if ( is_wp_error( $parser_move ) ) {
				return self::envelope_parser_move_error( $parser_move, $post_id, $source_target, $target_target );
			}
			$source = $parser_move['source'];
			$target = $parser_move['target'];
		} elseif ( is_wp_error( $source ) ) {
			$source->add_data( array_merge( (array) $source->get_error_data(), [ 'context' => 'source' ] ) );
			return self::envelope_from_helper_error( $source, 'module', $post_id );
		}

		if ( null === $parser_move ) {
			$target = self::find_block( $content, $tgt_label, $tgt_match_text, $tgt_auto_index, $tgt_occurrence );
		}
		if ( is_wp_error( $target ) && 'parse_error' === $target->get_error_code() && true === ( $target->get_error_data()['parser_fallbackable'] ?? false ) ) {
			$parser_move = self::move_block_with_parser( $content, $source_target, $target_target, $position );
			if ( is_wp_error( $parser_move ) ) {
				return self::envelope_parser_move_error( $parser_move, $post_id, $source_target, $target_target );
			}
			$source = $parser_move['source'];
			$target = $parser_move['target'];
		} elseif ( is_wp_error( $target ) ) {
			$target->add_data( array_merge( (array) $target->get_error_data(), [ 'context' => 'target' ] ) );
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}

		// Validate: source and target must not overlap.
		if ( null === $parser_move && $source['start'] < $target['end'] && $target['start'] < $source['end'] ) {
			return self::envelope_error(
				'module.overlap',
				'Source and target blocks overlap — cannot move a block inside itself.',
				'Pick distinct source and target modules; verify with diviops_page_get_layout.',
				400,
				[ 'page_id' => $post_id ]
			);
		}

		$dry_run = (bool) $request->get_param( 'dry_run' );
		$backup  = self::rollback_snapshot_requested( $request );
		$operation = [
			'tool_operation' => 'module.move',
			'position'       => $position,
			'source'         => $source['target_desc'],
			'target'         => $target['target_desc'],
		];

		// No-op detection. When source is already in the requested position,
		// the apply path returns the legacy `{success, page_id, message, ...}`
		// shape kept for caller compatibility. Under dry_run we route the
		// no-op through the standard plan envelope instead — callers expect
		// uniform `{ ok, data: { dry_run, plan } }` regardless of whether the
		// move would actually rewrite content.
		$is_noop = null !== $parser_move
			? $parser_move['noop']
			: ( ( 'before' === $position && $source['end'] === $target['start'] )
				|| ( 'after' === $position && $target['end'] === $source['start'] ) );

		if ( $dry_run ) {
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $post, 'diviops_module_move', $operation ) ] : [];
			if ( $is_noop ) {
				return self::dry_run_response(
					"Module '{$source['target_desc']}' ({$source['type']}) is already {$position} '{$target['target_desc']}' on page #{$post_id} — would be a no-op.",
					[ [
						'kind'   => 'module.move',
						'target' => "page#{$post_id}",
						'before' => [
							'source'      => $source['target_desc'],
							'source_type' => $source['type'],
							'position'    => $position,
							'target'      => $target['target_desc'],
						],
						'after'  => [ 'noop' => true ],
					] ],
					[],
					$extra
				);
			}
			return self::dry_run_response(
				"Would move '{$source['target_desc']}' ({$source['type']}) {$position} '{$target['target_desc']}' ({$target['type']}) on page #{$post_id}.",
				[ [
					'kind'   => 'module.move',
					'target' => "page#{$post_id}",
					'before' => [
						'source'      => $source['target_desc'],
						'source_type' => $source['type'],
					],
					'after'  => [
						'position'    => $position,
						'target'      => $target['target_desc'],
						'target_type' => $target['type'],
					],
				] ],
				[],
				$extra
			);
		}

		if ( $is_noop ) {
			$snapshot = $backup ? self::rollback_snapshot_noop_for_post_write( $post, 'diviops_module_move', $operation ) : null;
			return self::envelope_success( self::rollback_snapshot_add_to_response( [
				'success' => true,
				'page_id' => $post_id,
				'message' => 'Module is already in the requested position (no change).',
				'source'  => $source['target_desc'],
				'target'  => $target['target_desc'],
				'noop'    => true,
			], $snapshot ) );
		}

		if ( null !== $parser_move ) {
			$content = $parser_move['content'];
		} else {
			// Extract source markup.
			$source_markup = substr( $content, $source['start'], $source['end'] - $source['start'] );
			$source_len    = $source['end'] - $source['start'];

			// Determine raw insertion point.
			$insert_pos = 'before' === $position ? $target['start'] : $target['end'];

			// Remove source and adjust insertion point if source precedes it.
			$content = substr( $content, 0, $source['start'] ) . substr( $content, $source['end'] );
			if ( $source['start'] < $insert_pos ) {
				$insert_pos -= $source_len;
			}

			// Insert source markup at adjusted position.
			$content = substr( $content, 0, $insert_pos ) . $source_markup . substr( $content, $insert_pos );
		}

		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $post, 'diviops_module_move', $operation );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$result = self::update_post_content_with_integrity_guard(
			$post_id,
			$content,
			'module',
			"page #{$post_id} module move",
			(string) $post->post_content
		);

		if ( is_wp_error( $result ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $result );
				$result   = self::rollback_snapshot_error_with_summary( $result, $snapshot );
			}
			return self::envelope_from_content_write_error( $result );
		}

		self::invalidate_divi_cache( $post_id );
		if ( null !== $snapshot ) {
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $content );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success'    => true,
			'page_id'    => $post_id,
			'source'     => $source['target_desc'],
			'source_type' => $source['type'],
			'target'     => $target['target_desc'],
			'target_type' => $target['type'],
			'position'   => $position,
			'message'    => "Moved '{$source['target_desc']}' ({$source['type']}) {$position} '{$target['target_desc']}' ({$target['type']}).",
		], $snapshot ) );
	}

	/**
	 * Find all sections matching by label or text content.
	 *
	 * @param string $content    Page content.
	 * @param string $label      Admin label to match (exact). Empty to skip.
	 * @param string $match_text Text to search for in section content (case-insensitive substring). Empty to skip.
	 * @return array Array of ['start' => int, 'end' => int] positions.
	 */
	private static function find_all_sections( $content, $label = '', $match_text = '' ) {
		$content = self::stored_module_scan( $content )['search'] ?? '';
		$needle  = '' !== $label ? '"adminLabel":{"desktop":{"value":"' . $label . '"}}' : '';
		$results = [];
		$offset  = 0;

		$open_len  = strlen( self::SECTION_OPEN );
		$close_len = strlen( self::SECTION_CLOSE );

		// Match sections with or without JSON attrs.
		while ( false !== ( $pos = strpos( $content, self::SECTION_OPEN, $offset ) ) ) {
			// Ensure this is 'divi/section', not a longer name like 'divi/section-special'.
			// Valid chars after the tag name: ' ' (bare) or '{' (has JSON attrs).
			if ( isset( $content[ $pos + $open_len ] ) && ' ' !== $content[ $pos + $open_len ] && '{' !== $content[ $pos + $open_len ] ) {
				$offset = $pos + $open_len;
				continue;
			}

			$comment_end = strpos( $content, '-->', $pos );
			if ( false === $comment_end ) {
				break;
			}
			$comment = substr( $content, $pos, $comment_end - $pos + 3 );

			// For label mode, check the opening comment first (short-circuit).
			if ( '' !== $needle && false === strpos( $comment, $needle ) ) {
				$offset = $comment_end + 3;
				continue;
			}

			// Find closing tag by counting nested sections.
			$opening_end = $comment_end + 3;
			$depth       = 1;
			$scan        = $opening_end;
			$len         = strlen( $content );
			$section_end = false;

			while ( $depth > 0 && $scan < $len ) {
				$next_open  = strpos( $content, self::SECTION_OPEN, $scan );
				$next_close = strpos( $content, self::SECTION_CLOSE, $scan );
				if ( false === $next_close ) {
					break;
				}
				if ( false !== $next_open && $next_open < $next_close ) {
					$depth++;
					$scan = $next_open + $open_len;
				} else {
					$depth--;
					if ( 0 === $depth ) {
						$section_end = $next_close + $close_len;
					}
					$scan = $next_close + $close_len;
				}
			}

			if ( false !== $section_end ) {
				// Label mode already matched above. Text mode checks full section.
				$is_match = '' !== $needle; // Label already confirmed.
				if ( ! $is_match && '' !== $match_text ) {
					$section_content = substr( $content, $pos, $section_end - $pos );
					$is_match = false !== stripos( $section_content, $match_text );
				}

				if ( $is_match ) {
					$results[] = [ 'start' => $pos, 'end' => $section_end ];
				}
			}

			$offset = $comment_end + 3;
		}

		return $results;
	}

	/**
	 * Get the Nth matching section (1-based). Returns markup + total_matches or WP_Error.
	 *
	 * @param string $content    Page content.
	 * @param string $label      Admin label (exact match). Empty to skip.
	 * @param string $match_text Text search (case-insensitive substring). Empty to skip.
	 * @param int    $occurrence Which match to return (1-based).
	 */
	private static function extract_section( $content, $label = '', $match_text = '', $occurrence = 1 ) {
		$matches      = self::find_all_sections( $content, $label, $match_text );
		$target       = '' !== $label ? "label '{$label}'" : "text '{$match_text}'";
		$target_mode  = '' !== $label ? 'label' : 'match_text';
		$target_value = '' !== $label ? $label : $match_text;

		if ( empty( $matches ) ) {
			return new WP_Error(
				'section_not_found',
				"No section found matching {$target}",
				[ 'status' => 404, 'target_mode' => $target_mode, 'target_value' => $target_value ]
			);
		}

		if ( $occurrence < 1 || $occurrence > count( $matches ) ) {
			return new WP_Error(
				'invalid_occurrence',
				"Requested occurrence {$occurrence} but only " . count( $matches ) . " section(s) match {$target}",
				[
					'status'        => 400,
					'target_mode'   => $target_mode,
					'target_value'  => $target_value,
					'received'      => $occurrence,
					'total_matches' => count( $matches ),
				]
			);
		}

		$match = $matches[ $occurrence - 1 ];
		$markup = substr( $content, $match['start'], $match['end'] - $match['start'] );

		return [
			'markup'        => $markup,
			'total_matches' => count( $matches ),
		];
	}

	/**
	 * Replace or remove the Nth matching section (1-based).
	 *
	 * @param string $content     Page content.
	 * @param string $label       Admin label (exact). Empty to skip.
	 * @param string $replacement New section markup (empty string to remove).
	 * @param string $match_text  Text search (case-insensitive substring). Empty to skip.
	 * @param int    $occurrence  Which match to target (1-based).
	 * @return array|WP_Error ['content' => string, 'total_matches' => int] or WP_Error.
	 */
	private static function find_and_replace_section( $content, $label, $replacement, $match_text = '', $occurrence = 1 ) {
		$matches      = self::find_all_sections( $content, $label, $match_text );
		$target       = '' !== $label ? "label '{$label}'" : "text '{$match_text}'";
		$target_mode  = '' !== $label ? 'label' : 'match_text';
		$target_value = '' !== $label ? $label : $match_text;

		if ( empty( $matches ) ) {
			return new WP_Error(
				'section_not_found',
				"No section found matching {$target}",
				[ 'status' => 404, 'target_mode' => $target_mode, 'target_value' => $target_value ]
			);
		}

		if ( $occurrence < 1 || $occurrence > count( $matches ) ) {
			return new WP_Error(
				'invalid_occurrence',
				"Requested occurrence {$occurrence} but only " . count( $matches ) . " section(s) match {$target}",
				[
					'status'        => 400,
					'target_mode'   => $target_mode,
					'target_value'  => $target_value,
					'received'      => $occurrence,
					'total_matches' => count( $matches ),
				]
			);
		}

		$match  = $matches[ $occurrence - 1 ];
		$before = substr( $content, 0, $match['start'] );
		$after  = substr( $content, $match['end'] );

		return [
			'content'       => $before . $replacement . $after,
			'total_matches' => count( $matches ),
		];
	}

	/**
	 * Check if a post uses Divi builder (has divi/* blocks).
	 */
	private static function post_uses_divi( $post ) {
		return (bool) preg_match( '/<!-- wp:divi\//', $post->post_content );
	}

	/**
	 * Check if incoming content contains Divi block markup.
	 */
	private static function content_uses_divi( $content ) {
		return is_string( $content ) && false !== strpos( $content, '<!-- wp:divi/' );
	}

	/**
	 * Resolve REST aliases such as {slug, post_name} without accepting conflicts.
	 */
	private static function page_meta_request_value( $request, array $keys ) {
		$found = [];
		foreach ( $keys as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$found[ $key ] = $value;
			}
		}

		if ( empty( $found ) ) {
			return [ 'provided' => false ];
		}

		$first_key   = key( $found );
		$first_value = reset( $found );
		foreach ( $found as $key => $value ) {
			if ( $value !== $first_value ) {
				return [
					'provided' => true,
					'conflict' => true,
					'keys'     => array_keys( $found ),
					'values'   => $found,
				];
			}
		}

		return [
			'provided' => true,
			'key'      => $first_key,
			'value'    => $first_value,
		];
	}

	private static function page_meta_alias_conflict_error( $field, array $input ) {
		return self::envelope_error(
			'invalid_input',
			"Conflicting aliases were provided for {$field}.",
			'Pass only one alias, or pass matching values.',
			400,
			[ 'field' => $field, 'keys' => $input['keys'] ?? [], 'values' => $input['values'] ?? [] ]
		);
	}

	private static function page_meta_readback( $post ) {
		return [
			'id'           => (int) $post->ID,
			'title'        => (string) $post->post_title,
			'slug'         => (string) $post->post_name,
			'parent'       => (int) $post->post_parent,
			'menu_order'   => (int) $post->menu_order,
			'status'       => (string) $post->post_status,
			'post_type'    => (string) $post->post_type,
			'modified_gmt' => (string) $post->post_modified_gmt,
		];
	}

	/**
	 * Seed the minimum metadata Divi expects for builder-backed pages.
	 *
	 * This mirrors Divi's own onboarding and page creation helpers.
	 */
	private static function initialize_divi_page_meta( $post_id ) {
		update_post_meta( $post_id, '_et_pb_use_builder', 'on' );
		update_post_meta( $post_id, '_et_pb_use_divi_5', 'on' );
		update_post_meta( $post_id, '_et_pb_page_layout', 'et_full_width_page' );
		update_post_meta( $post_id, '_et_pb_built_for_post_type', 'page' );
		// Uses default page.php template (with header/footer).
		// et_full_width_page layout removes the sidebar.
		// For blank (no header/footer), set template to 'page-template-blank.php' via page_set_meta.
	}

	/**
	 * Parse block tree into a flat/nested structure with targeting metadata.
	 *
	 * @param array $blocks     Parsed blocks from parse_blocks().
	 * @param int   $depth      Current nesting depth.
	 * @param array $counters   Per-type sequential counters for auto_index.
	 * @param bool  $full       Include full attrs (true) or targeting metadata only (false).
	 */
	private static function parse_block_tree( $blocks, $depth = 0, &$counters = [], $full = false ) {
		$result = [];

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue; // Skip freeform/empty blocks.
			}

			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];

			// Extract admin label if present.
			$admin_label = self::get_nested_array_value( $attrs, [ 'module', 'meta', 'adminLabel', 'desktop', 'value' ], '' );
			if ( '' === $admin_label ) {
				$admin_label = self::get_nested_array_value( $attrs, [ 'meta', 'adminLabel', 'desktop', 'value' ], '' );
			}

			// Extract text content preview for targeting.
			$text_preview = '';
			$inner_content_paths = [
				[ 'content', 'innerContent', 'desktop', 'value' ],
				[ 'title', 'innerContent', 'desktop', 'value' ],
				[ 'button', 'innerContent', 'desktop', 'value', 'text' ],
			];
			foreach ( $inner_content_paths as $path ) {
				$val = self::get_nested_array_value( $attrs, $path );
				if ( is_string( $val ) && '' !== $val ) {
					$text_preview = wp_strip_all_tags( html_entity_decode( $val ) );
					$text_preview = mb_substr( trim( $text_preview ), 0, 50 );
					break;
				}
			}

			// Generate auto-index for this block type.
			$short_name = self::module_target_type( $block['blockName'] );
			if ( ! isset( $counters[ $short_name ] ) ) {
				$counters[ $short_name ] = 0;
			}
			$counters[ $short_name ]++;
			$auto_index = $short_name . ':' . $counters[ $short_name ];

			$item = [
				'block_name'   => $block['blockName'],
				'depth'        => $depth,
				'admin_label'  => $admin_label,
				'text_preview' => $text_preview,
				'auto_index'   => $auto_index,
			];

			if ( 'divi/global-layout' === $block['blockName'] ) {
				$item['global_module_id'] = $attrs['globalModule'] ?? null;
				$item['editable'] = false;
				unset( $item['auto_index'] );
				$result[] = $item;
				continue;
			}

			// Only include full attrs in full mode.
			if ( $full ) {
				$item['attrs'] = $attrs;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$item['inner_blocks'] = self::parse_block_tree( $block['innerBlocks'], $depth + 1, $counters, $full );
			}

			$result[] = $item;
		}

		return $result;
	}

	/**
	 * Count registered Divi modules.
	 */
	private static function get_active_module_count() {
		$registry = WP_Block_Type_Registry::get_instance();
		$count    = 0;
		foreach ( array_keys( $registry->get_all_registered() ) as $name ) {
			if ( 0 === strpos( $name, 'divi/' ) ) {
				$count++;
			}
		}
		return $count;
	}

	// ── Module state: lock / unlock / clone ────────────────────────

	/**
	 * Walk a parsed-blocks tree and apply $mutator to the matched block (or
	 * its parent siblings array / parent block) in place. PHP's foreach-by-
	 * reference + recursion + returning references is fragile, so we use a
	 * callback pattern: the mutator runs INSIDE the recursion, with the
	 * actual `&$block`, `&$siblings`, and `&$parent_block` references live.
	 *
	 * Mutator signature:
	 *   `function (array &$siblings, int $index, array &$block, ?array &$parent_block) : void`
	 *
	 * The optional `$parent_block` parameter is critical for clone-style
	 * operations: WordPress's `serialize_blocks()` only emits as many
	 * innerBlocks as there are `null` placeholders in the parent's
	 * `innerContent` array — so a clone that splices into `siblings`
	 * (= `parent_block.innerBlocks`) MUST also splice a `null` into
	 * `parent_block.innerContent`. For top-level blocks (no parent), the
	 * parameter is null and serialize uses the array directly.
	 *
	 * Modes:
	 *   - 'label':       match attrs.module.meta.adminLabel.desktop.value === $needle
	 *   - 'match_text':  case-insensitive substring search of serialized block
	 *   - 'auto_index':  "type:N" format (e.g. "text:5") — Nth occurrence of
	 *                    block name `divi/{type}` in document order
	 *
	 * Returns true if a match was found and the mutator ran; false otherwise.
	 */
	private static function walk_and_mutate(
		array &$blocks,
		string $mode,
		string $needle,
		int $occurrence,
		array &$counters,
		int &$match_count,
		callable $mutator,
		?array &$parent_block = null
	) {
		$count = count( $blocks );
		// Index by counter — must operate on $blocks[$i] not a foreach reference,
		// because array_splice inside the mutator would shift indices and
		// invalidate the foreach iterator.
		for ( $i = 0; $i < $count; $i++ ) {
			$block = &$blocks[ $i ];
			$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( 'divi/global-layout' === $name ) {
				continue;
			}
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];

			// Auto-index counter: count every block of each type in document order.
			if ( 0 === strpos( $name, 'divi/' ) ) {
				$short = substr( $name, 5 );
				if ( ! isset( $counters[ $short ] ) ) {
					$counters[ $short ] = 0;
				}
				$counters[ $short ]++;
			}

			// For 'match_text' mode, recurse FIRST (bottom-up search) so we
			// match the most specific block containing the text, not the outer
			// container that also contains it via descendants. Other modes use
			// document-order top-down which gives the auto_index counter the
			// same ordering semantics as get_page_layout.
			if ( 'match_text' === $mode && isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
				if ( self::walk_and_mutate(
					$block['innerBlocks'], $mode, $needle, $occurrence, $counters, $match_count, $mutator, $block
				) ) {
					unset( $block );
					return true;
				}
			}

			$matched = false;
			if ( 'label' === $mode ) {
				$label = $attrs['module']['meta']['adminLabel']['desktop']['value'] ?? '';
				if ( $label === $needle ) {
					$match_count++;
					if ( $match_count === $occurrence ) {
						$matched = true;
					}
				}
			} elseif ( 'auto_index' === $mode ) {
				$parts = explode( ':', $needle );
				if ( 2 === count( $parts ) && '' !== $parts[0] && ctype_digit( $parts[1] ) ) {
					$ai_type = $parts[0];
					$ai_n    = (int) $parts[1];
					$short   = 0 === strpos( $name, 'divi/' ) ? substr( $name, 5 ) : '';
					if ( $short === $ai_type && ( $counters[ $short ] ?? 0 ) === $ai_n ) {
						$matched = true;
					}
				}
			} elseif ( 'match_text' === $mode ) {
				// At this point recursion above already returned false for this
				// branch, so no descendant matched. Now check ONLY the current
				// block's own opening-comment markup, NOT its descendants.
				//
				// `serialize_block($block)` walks innerBlocks recursively (per
				// wp-includes/blocks.php:1717), which means a leaf match would
				// also count every ancestor that contains it via descendants —
				// double-counting that breaks the `occurrence` parameter and
				// can let `occurrence:2` mutate the parent container instead of
				// returning no_match.
				//
				// Workaround: temporarily strip innerBlocks/innerContent before
				// serializing, so we get only this block's own opening comment
				// (with attrs encoded). For self-closing leaf blocks this is
				// already the full markup; for containers, it's just the
				// `<!-- wp:divi/section ... -->` comment line, which won't
				// contain descendant text content like "Your content goes here".
				$shallow = $block;
				$shallow['innerBlocks']  = [];
				$shallow['innerContent'] = [];
				if ( false !== stripos( serialize_block( $shallow ), $needle ) ) {
					$match_count++;
					if ( $match_count === $occurrence ) {
						$matched = true;
					}
				}
			}

			if ( $matched ) {
				$mutator( $blocks, $i, $block, $parent_block );
				unset( $block );
				return true;
			}

			// For non-'match_text' modes, recurse AFTER the check (top-down
			// document order). Already done above for match_text.
			if ( 'match_text' !== $mode && isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
				if ( self::walk_and_mutate(
					$block['innerBlocks'], $mode, $needle, $occurrence, $counters, $match_count, $mutator, $block
				) ) {
					unset( $block );
					return true;
				}
			}
			unset( $block );
		}
		return false;
	}

	/**
	 * Resolve the targeting mode + needle for a single-block selector.
	 *
	 * Reads `label` / `match_text` / `auto_index` (and `occurrence`) from the
	 * REST request and returns a `[mode, needle, occurrence]` triple, OR a
	 * `WP_Error` with the appropriate 400.
	 *
	 * Validation rules:
	 *   - At least one selector must be present (`missing_target`)
	 *   - At most one selector may be present (`ambiguous_target`) — silent
	 *     priority is a footgun for callers who set two selectors thinking
	 *     they'll AND, when in fact one wins and the other is ignored.
	 *   - When `auto_index` is used, it must match `type:N` with non-empty
	 *     `type` and `N >= 1` (`invalid_auto_index`). Catches malformed input
	 *     at the targeting layer rather than letting it fall through to a
	 *     misleading `404 no_match`.
	 *
	 * Param-name remapping via $opts lets `module_move` reuse this helper for
	 * its `source_*` / `target_*` selector pairs, and lets section ops opt
	 * out of `auto_index` (which they don't accept):
	 *
	 *   $opts = [
	 *     'label_param'      => 'source_label',       // default 'label'
	 *     'match_text_param' => 'source_match_text',  // default 'match_text'
	 *     'auto_index_param' => 'source_auto_index',  // default 'auto_index'
	 *     'occurrence_param' => 'source_occurrence',  // default 'occurrence'
	 *     'allow_auto_index' => false,                // default true
	 *     'context'          => 'source',             // for error messages — default ''
	 *   ];
	 *
	 * Returns:
	 *   [ 'mode' => 'label'|'match_text'|'auto_index',
	 *     'needle' => string,
	 *     'occurrence' => int >= 1 ]
	 *   OR WP_Error with status 400.
	 */
	private static function resolve_module_target( $request, array $opts = [] ) {
		$label_param      = $opts['label_param']      ?? 'label';
		$match_text_param = $opts['match_text_param'] ?? 'match_text';
		$auto_index_param = $opts['auto_index_param'] ?? 'auto_index';
		$occurrence_param = $opts['occurrence_param'] ?? 'occurrence';
		$allow_auto_index = $opts['allow_auto_index'] ?? true;
		$context          = $opts['context']          ?? '';
		$ctx_suffix       = '' !== $context ? " ({$context})" : '';
		$error_data       = static function ( array $extra = [] ) use ( $context ): array {
			$data = array_merge( [ 'status' => 400 ], $extra );
			if ( '' !== $context ) {
				$data['context'] = $context;
			}
			return $data;
		};

		// Mirror the per-handler sanitize_text_field that the inline parsing
		// did before centralization (strips control chars, tags, extra
		// whitespace). Removing it would be a behavior regression for callers
		// who relied on the normalization — labels are typed as 'string' at
		// the route layer but not auto-sanitized.
		$label      = sanitize_text_field( (string) $request->get_param( $label_param ) );
		$match_text = sanitize_text_field( (string) $request->get_param( $match_text_param ) );
		$auto_index_raw = sanitize_text_field( (string) $request->get_param( $auto_index_param ) );
		$auto_index = $allow_auto_index ? $auto_index_raw : '';
		$occurrence = max( 1, absint( $request->get_param( $occurrence_param ) ?? 1 ) );

		// When auto_index is not allowed (section ops), still check the raw
		// param so a caller passing `{label: "foo", auto_index: "text:1"}`
		// gets an explicit "auto_index not supported here" error instead of
		// silently ignoring the auto_index and proceeding with label.
		// Re-introduces the same silent-priority footgun the helper exists to
		// prevent if we don't catch it here.
		if ( ! $allow_auto_index && '' !== $auto_index_raw ) {
			return new WP_Error(
				'unsupported_selector',
				sprintf(
					"%s is not supported for this tool%s. Pass only \"label\" or \"match_text\".",
					$auto_index_param,
					$ctx_suffix
				),
				$error_data()
			);
		}

		// Count non-empty selectors. Reject both 0 and >1 with distinct codes
		// so callers get a precise diagnostic.
		$selectors_provided = (int) ( '' !== $label ) + (int) ( '' !== $match_text ) + (int) ( '' !== $auto_index );

		if ( 0 === $selectors_provided ) {
			$allowed = $allow_auto_index
				? '"label", "match_text", or "auto_index"'
				: '"label" or "match_text"';
			return new WP_Error(
				'missing_target',
				sprintf( 'One of %s is required%s.', $allowed, $ctx_suffix ),
				$error_data()
			);
		}

		if ( $selectors_provided > 1 ) {
			$provided = [];
			if ( '' !== $label )      { $provided[] = $label_param; }
			if ( '' !== $match_text ) { $provided[] = $match_text_param; }
			if ( '' !== $auto_index ) { $provided[] = $auto_index_param; }
			return new WP_Error(
				'ambiguous_target',
				sprintf(
					"Multiple selectors provided%s: %s. Pass exactly one — silent priority would mask the conflict.",
					$ctx_suffix,
					implode( ', ', $provided )
				),
				$error_data( [ 'fields_provided' => $provided ] )
			);
		}

		// Auto-index format validation: must be `type:N` with non-empty type
		// and integer N >= 1. Without this, malformed input (e.g. "text",
		// "text:abc", ":5") silently reaches the walk and surfaces as a
		// misleading `no_match` 404 instead of the actual input error.
		if ( '' !== $auto_index ) {
			$parts = explode( ':', $auto_index );
			if ( 2 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[1] ) || (int) $parts[1] < 1 ) {
				return new WP_Error(
					'invalid_auto_index',
					sprintf(
						"%s '%s' must be 'type:N' format with non-empty type and N >= 1 (e.g. 'text:5')%s.",
						$auto_index_param,
						$auto_index,
						$ctx_suffix
					),
					$error_data()
				);
			}
		}

		$mode   = '' !== $auto_index ? 'auto_index' : ( '' !== $label ? 'label' : 'match_text' );
		$needle = 'auto_index' === $mode ? $auto_index : ( 'label' === $mode ? $label : $match_text );
		return [ 'mode' => $mode, 'needle' => $needle, 'occurrence' => $occurrence ];
	}

	/**
	 * Load post + permission check shared by lock/unlock/clone. Returns
	 * a [post, blocks] pair or WP_Error.
	 */
	private static function load_post_for_module_op( $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'not_found', 'Page not found', [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'forbidden', 'Cannot edit this post', [ 'status' => 403 ] );
		}
		// Sidecar enrichment records which attr positions held {} in the
		// stored markup, so save_mutated_blocks() can undo core's
		// assoc-decode {} → [] collapse on re-serialization (#901).
		$content = (string) $post->post_content;
		return [
			'post'   => $post,
			'blocks' => self::enrich_blocks_with_empty_object_paths( self::stored_page_blocks( $content ), $content ),
		];
	}

	/**
	 * Save mutated blocks back to the post. Returns true on success or a
	 * WP_Error on failure.
	 */
	private static function save_mutated_blocks( $post, array $blocks ) {
		$new_content = serialize_blocks( self::restore_blocks_empty_objects( $blocks ) );
		return self::update_post_content_with_integrity_guard(
			(int) $post->ID,
			$new_content,
			'module',
			"page #{$post->ID} module mutation",
			(string) $post->post_content
		);
	}

	/**
	 * Lock a module so VB users cannot edit it. Sets `attrs.locked` to
	 * `{desktop: {value: "on"}}` per Divi's per-breakpoint convention
	 * (verified via VB-save probe). Locked modules render normally on
	 * frontend; only VB-side editing is gated.
	 */
	public static function module_lock( $request ) {
		$post_id = absint( $request['id'] );
		$backup  = self::rollback_snapshot_requested( $request );
		$target  = self::resolve_module_target( $request );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}
		$loaded = self::load_post_for_module_op( $request );
		if ( is_wp_error( $loaded ) ) {
			return self::envelope_post_load_error( $loaded, $post_id );
		}

		$blocks            = $loaded['blocks'];
		$counters          = [];
		$match_count = 0;
		$captured          = [ 'block_name' => '', 'admin_label' => '', 'was_locked' => false ];

		$found = self::walk_and_mutate(
			$blocks, $target['mode'], $target['needle'], $target['occurrence'],
			$counters, $match_count,
			function ( array &$siblings, int $i, array &$block, ?array &$parent_block ) use ( &$captured ) {
				if ( ! isset( $block['attrs'] ) || ! is_array( $block['attrs'] ) ) {
					$block['attrs'] = [];
				}
				$captured['was_locked']  = isset( $block['attrs']['locked']['desktop']['value'] )
					&& 'on' === $block['attrs']['locked']['desktop']['value'];
				$captured['block_name']  = $block['blockName'] ?? '';
				$captured['admin_label'] = $block['attrs']['module']['meta']['adminLabel']['desktop']['value'] ?? '';
				$block['attrs']['locked'] = [ 'desktop' => [ 'value' => 'on' ] ];
			}
		);

		if ( ! $found ) {
			return self::envelope_error(
				'not_found',
				sprintf( "No module found matching '%s' (mode=%s) on page #%d.", $target['needle'], $target['mode'], $loaded['post']->ID ),
				'Use diviops_page_get_layout to verify available targets.',
				404,
				[
					'target_kind'  => 'module',
					'target_mode'  => $target['mode'],
					'target_value' => $target['needle'],
					'page_id'      => $loaded['post']->ID,
				]
			);
		}

		if ( (bool) $request->get_param( 'dry_run' ) ) {
			$desc = $captured['admin_label'] ?: $target['needle'];
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $loaded['post'], 'diviops_module_lock', [ 'tool_operation' => 'module.lock', 'target' => $desc ] ) ] : [];
			return self::dry_run_response(
				$captured['was_locked']
					? "Module '{$desc}' ({$captured['block_name']}) is already locked — would be a no-op."
					: "Would lock module '{$desc}' ({$captured['block_name']}).",
				[ [
					'kind'   => 'module.lock',
					'target' => "page#{$loaded['post']->ID}/{$captured['block_name']}/{$desc}",
					'before' => [ 'is_locked' => $captured['was_locked'] ],
					'after'  => [ 'is_locked' => true ],
				] ],
				[],
				$extra
			);
		}

		$desc = $captured['admin_label'] ?: $target['needle'];
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $loaded['post'], 'diviops_module_lock', [ 'tool_operation' => 'module.lock', 'target' => $desc ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$saved = self::save_mutated_blocks( $loaded['post'], $blocks );
		if ( is_wp_error( $saved ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $saved );
				$saved    = self::rollback_snapshot_error_with_summary( $saved, $snapshot );
			}
			return self::envelope_from_content_write_error( $saved );
		}

		if ( null !== $snapshot ) {
			$current  = get_post( (int) $loaded['post']->ID );
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $current ? (string) $current->post_content : '' );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success' => true,
			'module'  => array_merge( $captured, [ 'is_locked' => true ] ),
			'message' => $captured['was_locked'] ? 'Module was already locked (re-confirmed).' : 'Module locked.',
		], $snapshot ) );
	}

	/**
	 * Unlock a module by removing `attrs.locked` entirely. Matches Divi VB's
	 * convention: unlocked = attribute absent (NOT `{value: "off"}`). VB
	 * doesn't write a falsy value on unlock — it removes the field.
	 */
	public static function module_unlock( $request ) {
		$post_id = absint( $request['id'] );
		$backup  = self::rollback_snapshot_requested( $request );
		$target  = self::resolve_module_target( $request );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}
		$loaded = self::load_post_for_module_op( $request );
		if ( is_wp_error( $loaded ) ) {
			return self::envelope_post_load_error( $loaded, $post_id );
		}

		$blocks            = $loaded['blocks'];
		$counters          = [];
		$match_count = 0;
		$captured          = [ 'block_name' => '', 'admin_label' => '', 'was_locked' => false ];

		$found = self::walk_and_mutate(
			$blocks, $target['mode'], $target['needle'], $target['occurrence'],
			$counters, $match_count,
			function ( array &$siblings, int $i, array &$block, ?array &$parent_block ) use ( &$captured ) {
				if ( ! isset( $block['attrs'] ) || ! is_array( $block['attrs'] ) ) {
					$block['attrs'] = [];
				}
				$captured['was_locked']  = isset( $block['attrs']['locked']['desktop']['value'] )
					&& 'on' === $block['attrs']['locked']['desktop']['value'];
				$captured['block_name']  = $block['blockName'] ?? '';
				$captured['admin_label'] = $block['attrs']['module']['meta']['adminLabel']['desktop']['value'] ?? '';
				unset( $block['attrs']['locked'] );
			}
		);

		if ( ! $found ) {
			return self::envelope_error(
				'not_found',
				sprintf( "No module found matching '%s' (mode=%s) on page #%d.", $target['needle'], $target['mode'], $loaded['post']->ID ),
				'Use diviops_page_get_layout to verify available targets.',
				404,
				[
					'target_kind'  => 'module',
					'target_mode'  => $target['mode'],
					'target_value' => $target['needle'],
					'page_id'      => $loaded['post']->ID,
				]
			);
		}

		if ( (bool) $request->get_param( 'dry_run' ) ) {
			$desc = $captured['admin_label'] ?: $target['needle'];
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $loaded['post'], 'diviops_module_unlock', [ 'tool_operation' => 'module.unlock', 'target' => $desc ] ) ] : [];
			return self::dry_run_response(
				$captured['was_locked']
					? "Would unlock module '{$desc}' ({$captured['block_name']})."
					: "Module '{$desc}' ({$captured['block_name']}) is not locked — would be a no-op.",
				[ [
					'kind'   => 'module.unlock',
					'target' => "page#{$loaded['post']->ID}/{$captured['block_name']}/{$desc}",
					'before' => [ 'is_locked' => $captured['was_locked'] ],
					'after'  => [ 'is_locked' => false ],
				] ],
				[],
				$extra
			);
		}

		$desc = $captured['admin_label'] ?: $target['needle'];
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $loaded['post'], 'diviops_module_unlock', [ 'tool_operation' => 'module.unlock', 'target' => $desc ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$saved = self::save_mutated_blocks( $loaded['post'], $blocks );
		if ( is_wp_error( $saved ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $saved );
				$saved    = self::rollback_snapshot_error_with_summary( $saved, $snapshot );
			}
			return self::envelope_from_content_write_error( $saved );
		}

		if ( null !== $snapshot ) {
			$current  = get_post( (int) $loaded['post']->ID );
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $current ? (string) $current->post_content : '' );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success' => true,
			'module'  => array_merge( $captured, [ 'is_locked' => false ] ),
			'message' => $captured['was_locked'] ? 'Module unlocked.' : 'Module was not locked (no-op).',
		], $snapshot ) );
	}

	/**
	 * Clone a module by deep-copying its block JSON and inserting it next
	 * to the source within the same parent container. `position` controls
	 * before/after placement (default "after").
	 *
	 * Module IDs are reassigned by Divi at render time from the block tree
	 * position, so the clone gets fresh IDs automatically — no need to
	 * mint UUIDs on our side.
	 */
	public static function module_clone( $request ) {
		$post_id = absint( $request['id'] );
		$backup  = self::rollback_snapshot_requested( $request );
		$target  = self::resolve_module_target( $request );
		if ( is_wp_error( $target ) ) {
			return self::envelope_from_helper_error( $target, 'module', $post_id );
		}
		$loaded = self::load_post_for_module_op( $request );
		if ( is_wp_error( $loaded ) ) {
			return self::envelope_post_load_error( $loaded, $post_id );
		}

		$position = sanitize_key( (string) ( $request->get_param( 'position' ) ?? 'after' ) );
		if ( ! in_array( $position, [ 'before', 'after' ], true ) ) {
			$position = 'after';
		}

		$blocks            = $loaded['blocks'];
		$counters          = [];
		$match_count = 0;
		$captured          = [ 'block_name' => '', 'admin_label' => '' ];

		try {
			$found = self::walk_and_mutate(
				$blocks, $target['mode'], $target['needle'], $target['occurrence'],
				$counters, $match_count,
				function ( array &$siblings, int $i, array &$block, ?array &$parent_block ) use ( $position, &$captured ) {
					$captured['block_name']  = $block['blockName'] ?? '';
					$captured['admin_label'] = $block['attrs']['module']['meta']['adminLabel']['desktop']['value'] ?? '';
					// PHP arrays-of-arrays are copy-by-value — this IS a deep clone for
					// plain-array nodes (innerBlocks recursively included). No refs.
					$clone     = $block;
					$insert_at = ( 'after' === $position ) ? $i + 1 : $i;
					array_splice( $siblings, $insert_at, 0, [ $clone ] );

				// Critical: WordPress's serialize_blocks() emits innerBlocks based
				// on `null` placeholders in the parent's `innerContent`. When the
				// matched block lives inside another block (i.e. parent_block is
				// not null), we must splice a null placeholder into
				// $parent_block['innerContent'] at the SAME logical position as the
				// new innerBlocks entry — otherwise the clone is silently dropped
				// from the serialized output.
				//
				// `innerContent` is a flat array where strings are HTML chunks and
				// nulls mark innerBlock slots. To insert at position $insert_at in
				// `innerBlocks`, find the $insert_at'th null in innerContent and
				// splice a new null there (or after, to preserve any pre-block HTML
				// chunk).
				if ( null !== $parent_block && isset( $parent_block['innerContent'] ) && is_array( $parent_block['innerContent'] ) ) {
					$null_seen     = 0;
					$last_null_idx = -1;
					$ic_insert     = null;
					foreach ( $parent_block['innerContent'] as $ic_idx => $ic_item ) {
						if ( null === $ic_item ) {
							if ( $null_seen === $insert_at ) {
								// Insert at this null's position so the new placeholder
								// pairs with the cloned innerBlock at the same logical index.
								$ic_insert = $ic_idx;
								break;
							}
							$last_null_idx = $ic_idx;
							$null_seen++;
						}
					}

					// Sanity check: parent_block must have at least one null
					// placeholder, because we're cloning an EXISTING child block
					// (so parent.innerBlocks had ≥1 entry pre-splice, which
					// requires ≥1 null in innerContent for valid parsed input).
					// Zero nulls = malformed parsed block — error rather than
					// guess at insertion order.
					if ( -1 === $last_null_idx && null === $ic_insert ) {
						// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; dynamic block name is sanitized before interpolation.
						throw new \RuntimeException(
							sprintf(
								"Refusing to clone: parent block '%s' has innerBlocks but no `null` placeholders in innerContent (malformed parsed input). Cannot determine where to insert the new placeholder. Re-save the page through VB to regenerate canonical block markup, then retry.",
								sanitize_text_field( (string) ( $parent_block['blockName'] ?? 'unknown' ) )
							)
						);
						// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
					}

					// Fallback: $insert_at is beyond the last existing null
					// (e.g. inserting at end). Place the new null IMMEDIATELY
					// after the last existing null, NOT at array end — trailing
					// HTML chunks after the last null must remain after our new
					// placeholder so serialization order is preserved.
					if ( null === $ic_insert ) {
						$ic_insert = $last_null_idx + 1;
					}
					array_splice( $parent_block['innerContent'], $ic_insert, 0, [ null ] );
				}
			}
			);
		} catch ( \RuntimeException $e ) {
			return self::envelope_error(
				'divi_error',
				$e->getMessage(),
				'Re-save the page through the Visual Builder to regenerate canonical block markup, then retry.',
				500,
				[ 'page_id' => $loaded['post']->ID, 'reason' => 'malformed_parent' ]
			);
		}

		if ( ! $found ) {
			return self::envelope_error(
				'not_found',
				sprintf( "No module found matching '%s' (mode=%s) on page #%d.", $target['needle'], $target['mode'], $loaded['post']->ID ),
				'Use diviops_page_get_layout to verify available targets.',
				404,
				[
					'target_kind'  => 'module',
					'target_mode'  => $target['mode'],
					'target_value' => $target['needle'],
					'page_id'      => $loaded['post']->ID,
				]
			);
		}

		if ( (bool) $request->get_param( 'dry_run' ) ) {
			$desc = $captured['admin_label'] ?: $target['needle'];
			$extra = $backup ? [ 'backup' => self::rollback_snapshot_plan_for_post_write( $loaded['post'], 'diviops_module_clone', [ 'tool_operation' => 'module.clone', 'target' => $desc, 'position' => $position ] ) ] : [];
			return self::dry_run_response(
				"Would clone module '{$desc}' ({$captured['block_name']}) {$position} source on page #{$loaded['post']->ID}.",
				[ [
					'kind'   => 'module.clone',
					'target' => "page#{$loaded['post']->ID}/{$captured['block_name']}/{$desc}",
					'after'  => [ 'position' => $position ],
				] ],
				[],
				$extra
			);
		}

		$desc = $captured['admin_label'] ?: $target['needle'];
		$snapshot = null;
		if ( $backup ) {
			$snapshot = self::rollback_snapshot_create_for_post_write( $loaded['post'], 'diviops_module_clone', [ 'tool_operation' => 'module.clone', 'target' => $desc, 'position' => $position ] );
			if ( is_wp_error( $snapshot ) ) {
				return self::envelope_from_wp_error( $snapshot );
			}
		}

		$saved = self::save_mutated_blocks( $loaded['post'], $blocks );
		if ( is_wp_error( $saved ) ) {
			if ( null !== $snapshot ) {
				$snapshot = self::rollback_snapshot_mark_from_write_error( $snapshot, $saved );
				$saved    = self::rollback_snapshot_error_with_summary( $saved, $snapshot );
			}
			return self::envelope_from_content_write_error( $saved );
		}

		if ( null !== $snapshot ) {
			$current  = get_post( (int) $loaded['post']->ID );
			$snapshot = self::rollback_snapshot_mark_post_write( $snapshot, 'write_applied', $current ? (string) $current->post_content : '' );
		}

		return self::envelope_success( self::rollback_snapshot_add_to_response( [
			'success' => true,
			'cloned'  => array_merge( $captured, [ 'position' => $position ] ),
			'message' => sprintf( "Module cloned %s source.", $position ),
		], $snapshot ) );
	}

	/**
	 * Trash (or permanently delete) a page.
	 *
	 * Replaces the wp-cli `post delete --force=0|1` route for AI-agent callers — typed
	 * input, deterministic envelope, dry-run preview. Backs `diviops_page_trash`.
	 */
	public static function page_trash( $request ) {
		$post_id = absint( $request['id'] );
		$force   = (bool) $request->get_param( 'force' );
		$dry_run = (bool) $request->get_param( 'dry_run' );

		$post = get_post( $post_id );
		if ( ! $post ) {
			return self::envelope_error(
				'not_found',
				"Page #{$post_id} not found.",
				'Verify the page id via diviops_page_list.',
				404,
				[ 'page_id' => $post_id ]
			);
		}
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return self::envelope_error(
				'forbidden',
				"Cannot delete page #{$post_id}.",
				'Authenticate as a user with delete rights to this post.',
				403,
				[ 'page_id' => $post_id ]
			);
		}

		$current_status = (string) $post->post_status;
		$title          = (string) $post->post_title;
		$already_trash  = ( 'trash' === $current_status );

		// Idempotency + dry-run plan.
		if ( $force ) {
			$summary  = "Would permanently delete page #{$post_id} (title: '{$title}', current status: {$current_status}).";
			$action   = 'delete';
			$end_state = 'deleted';
		} elseif ( $already_trash ) {
			$summary  = "Page #{$post_id} (title: '{$title}') is already in trash — no-op.";
			$action   = 'noop';
			$end_state = 'trash';
		} else {
			$summary  = "Would move page #{$post_id} (title: '{$title}', current status: {$current_status}) to trash.";
			$action   = 'trash';
			$end_state = 'trash';
		}

		if ( $dry_run ) {
			return self::dry_run_response(
				$summary,
				[
					[
						'kind'   => $action,
						'target' => "page#{$post_id}",
						'before' => $current_status,
						'after'  => $end_state,
					],
				],
				[],
				[
					'id'    => $post_id,
					'title' => $title,
				]
			);
		}

		if ( $force ) {
			$result = wp_delete_post( $post_id, true );
			if ( ! $result ) {
				return self::envelope_error(
					'wp_error',
					"Failed to permanently delete page #{$post_id}.",
					'wp_delete_post returned false; check WordPress error logs.',
					500,
					[ 'page_id' => $post_id ]
				);
			}
			self::invalidate_divi_cache( $post_id );
			return self::envelope_success( [
				'id'     => $post_id,
				'title'  => $title,
				'status' => 'deleted',
			] );
		}

		// Idempotent success on already-trashed posts (per Q3, Option B):
		// repeat-safe semantics for AI-agent retries; the `already_trashed`
		// flag preserves the no-op signal for callers who care.
		if ( $already_trash ) {
			return self::envelope_success( [
				'id'              => $post_id,
				'title'           => $title,
				'status'          => 'trash',
				'already_trashed' => true,
			] );
		}

		$result = wp_trash_post( $post_id );
		if ( ! $result ) {
			return self::envelope_error(
				'wp_error',
				"Failed to trash page #{$post_id}.",
				'wp_trash_post returned false; check WordPress error logs.',
				500,
				[ 'page_id' => $post_id ]
			);
		}
		self::invalidate_divi_cache( $post_id );
		return self::envelope_success( [
			'id'     => $post_id,
			'title'  => $title,
			'status' => 'trash',
		] );
	}

	/**
	 * Update a standard post or page's post_status (publish/draft/private/pending/future).
	 *
	 * Replaces the wp-cli `post update --post_status=...` route for AI-agent callers.
	 * Validates the status enum; for `future`, requires a `date_gmt` in the future and
	 * writes both `post_date_gmt` and `post_date` (site-tz). For non-future statuses,
	 * a stale future date is cleared so re-publishing doesn't bounce the post back into
	 * the scheduler.
	 */
	public static function page_update_status( $request ) {
		$post_id  = absint( $request['id'] );
		$status   = sanitize_key( (string) $request->get_param( 'status' ) );
		$date_gmt = $request->get_param( 'date_gmt' );
		$dry_run  = (bool) $request->get_param( 'dry_run' );

		$post = get_post( $post_id );
		if ( ! $post || ! in_array( (string) $post->post_type, [ 'post', 'page' ], true ) ) {
			return self::envelope_error(
				'not_found',
				"Standard WordPress post or page #{$post_id} not found.",
				'Verify the post/page id. Custom post types and attachments are not supported.',
				404,
				[ 'page_id' => $post_id ]
			);
		}
		$allowed = self::supported_page_statuses();
		if ( ! in_array( $status, $allowed, true ) ) {
			return self::envelope_error(
				'invalid_input',
				"status must be one of: " . implode( ', ', $allowed ) . '.',
				'Pass status as one of the allowed values.',
				400,
				[ 'field' => 'status', 'allowed' => $allowed, 'received' => $status ]
			);
		}

		$permission = self::page_update_status_permission_result( $request );
		if ( is_wp_error( $permission ) ) {
			return self::post_type_permission_refusal( $permission );
		}

		$date_gmt = is_string( $date_gmt ) ? trim( $date_gmt ) : '';

		if ( 'future' === $status ) {
			if ( '' === $date_gmt ) {
				return self::envelope_error(
					'invalid_input',
					"date_gmt is required when status='future' (ISO 8601 UTC, e.g. '2026-06-01T09:00:00Z').",
					'Pass date_gmt alongside status=future.',
					400,
					[ 'field' => 'date_gmt', 'requires' => [ "status='future' implies non-empty date_gmt" ] ]
				);
			}
			$ts = strtotime( $date_gmt );
			if ( false === $ts ) {
				return self::envelope_error(
					'invalid_input',
					"date_gmt could not be parsed as a date: '{$date_gmt}'.",
					'Pass date_gmt as ISO 8601 UTC (e.g. 2026-06-01T09:00:00Z).',
					400,
					[ 'field' => 'date_gmt', 'received' => $date_gmt ]
				);
			}
			// Mirror core's actual scheduling rule (wp-includes/post.php:4712-4716):
			// future is silently demoted to publish when (post_date_gmt - now) < MINUTE_IN_SECONDS.
			// Reject below the same threshold so the endpoint contract matches reality.
			if ( $ts - time() < MINUTE_IN_SECONDS ) {
				return self::envelope_error(
					'invalid_input',
					"date_gmt must be at least 60 seconds in the future for status='future'.",
					'Schedule at least one minute in the future to avoid core silently demoting to publish.',
					400,
					[ 'field' => 'date_gmt', 'received' => $date_gmt, 'min_lead_seconds' => 60 ]
				);
			}
		}

		$current_status   = (string) $post->post_status;
		$current_date_gmt = (string) $post->post_date_gmt;
		$title            = (string) $post->post_title;
		$noop             = ( $current_status === $status ) && ( 'future' !== $status || gmdate( 'Y-m-d H:i:s', strtotime( $date_gmt ) ) === $current_date_gmt );

		// Build the update args.
		$update = [
			'ID'          => $post_id,
			'post_status' => $status,
		];
		$scheduled_for = null;
		if ( 'future' === $status ) {
			$ts                       = strtotime( $date_gmt );
			$update['post_date_gmt']  = gmdate( 'Y-m-d H:i:s', $ts );
			$update['post_date']      = get_date_from_gmt( $update['post_date_gmt'] );
			// Required by core (wp-includes/post.php:5261-5276): when the existing
			// post_date_gmt is '0000-00-00 00:00:00' (default for never-scheduled
			// drafts), wp_update_post sets $clear_date=true and overwrites our
			// post_date with current_time() unless edit_date is truthy in args.
			$update['edit_date']      = true;
			$scheduled_for            = $update['post_date_gmt'];
		} elseif ( 'publish' === $status && ! empty( $current_date_gmt ) && strtotime( $current_date_gmt ) > time() ) {
			// Clear a previously-set future date so re-publishing takes effect now.
			$now                     = current_time( 'mysql', true );
			$update['post_date_gmt'] = $now;
			$update['post_date']     = get_date_from_gmt( $now );
		}

		$type_label = ucfirst( $post->post_type );
		$summary  = $noop
			? "{$type_label} #{$post_id} (title: '{$title}') already has status='{$status}'" . ( $scheduled_for ? " scheduled for {$scheduled_for}" : '' ) . ' — no-op.'
			: "Would update {$post->post_type} #{$post_id} (title: '{$title}') status: '{$current_status}' → '{$status}'" . ( $scheduled_for ? " (scheduled for {$scheduled_for} UTC)" : '' ) . '.';

		if ( $dry_run ) {
			return self::dry_run_response(
				$summary,
				$noop ? [] : [
					[
						'kind'   => 'update_status',
						'target' => "{$post->post_type}#{$post_id}",
						'before' => $current_status,
						'after'  => $status,
					],
				],
				[],
				[
					'id'             => $post_id,
					'title'          => $title,
					'scheduled_for'  => $scheduled_for,
				]
			);
		}

		if ( $noop ) {
			return self::envelope_success( [
				'id'            => $post_id,
				'title'         => $title,
				'status'        => $status,
				'modified_gmt'  => (string) $post->post_modified_gmt,
				'scheduled_for' => $scheduled_for,
				'noop'          => true,
			] );
		}

		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return self::envelope_from_wp_error( $result );
		}

		self::invalidate_divi_cache( $post_id );

		$updated = get_post( $post_id );
		return self::envelope_success( [
			'id'            => $post_id,
			'title'         => (string) $updated->post_title,
			'status'        => (string) $updated->post_status,
			'modified_gmt'  => (string) $updated->post_modified_gmt,
			'scheduled_for' => 'future' === $status ? (string) $updated->post_date_gmt : null,
		] );
	}
	/** Compare stored fields only. Never resolve dynamic content or expand library references. */
	private static function wording_nodes( $blocks, $source, &$offset, $prefix = '', $i = 0 ) {
		$fields = [
			'divi/text' => [ 'content' ], 'divi/heading' => [ 'title' ],
			'divi/button' => [ 'button' ], 'divi/blurb' => [ 'title', 'content' ],
			'divi/accordion-item' => [ 'title', 'content' ], 'divi/toggle' => [ 'title', 'content' ],
		];
		$nodes = [];
		foreach ( $blocks as $block ) {
			$type = $block['blockName'] ?? 'HTML';
			$html = trim( $block['innerHTML'] ?? '' );
			if ( 'HTML' === $type && '' === $html ) {
				$offset += strlen( $block['innerHTML'] );
				continue;
			}
			$path = $prefix . ( ++$i );
			$a = (array) ( $block['attrs'] ?? [] );
			$label = $a['module']['meta']['adminLabel']['desktop']['value'] ?? '';
			$global = 'divi/global-layout' === $type;
			$container = in_array( $type, [ 'divi/section', 'divi/row', 'divi/column', 'divi/group', 'divi/placeholder', 'divi/accordion' ], true );
			$values = [];
			$gaps = [];
			if ( ! $container && ! isset( $fields[ $type ] ) ) {
				$gaps[] = $global ? 'Shared library item ' . wp_json_encode( $a['globalModule'] ?? null ) : $type;
			}
			if ( '' !== $html ) {
				$gaps[] = 'Inline block HTML';
			}
			foreach ( $fields[ $type ] ?? [] as $field ) {
				$raw = $a[ $field ]['innerContent'] ?? null;
				if ( ! is_array( $raw ) ) {
					$gaps[] = $field;
					continue;
				}
				if ( array_diff( array_keys( $raw ), [ 'desktop', 'tablet', 'phone' ] ) ) {
					$gaps[] = "$field additional variants";
				}
				$current = [ 'source' => 'not compared' ];
				foreach ( [ 'desktop', 'tablet', 'phone' ] as $device ) {
					if ( array_key_exists( $device, $raw ) ) {
						$v = $raw[ $device ]['value'] ?? null;
						$text = is_array( $v ) ? ( $v['text'] ?? null ) : $v;
						if ( ! is_string( $text ) || ( is_array( $v ) && ! in_array( $type, [ 'divi/button', 'divi/blurb' ], true ) ) || preg_match( '/@ET-DC@|@ET-DYN@|\$variable\(/i', $text ) ) {
							$current = [ 'source' => 'not compared' ];
						} else {
							$plain = preg_replace( '~<(?:br\b[^>]*|/p|/li|/h[1-6]|/td|/th|/tr)>~i', "\n", $text );
							$current = [
								'source' => $device,
								'text' => html_entity_decode( wp_strip_all_tags( $plain ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
							];
							if ( $text !== $current['text'] || is_array( $v ) ) {
								$current['stored'] = $v;
							}
							unset( $a[ $field ]['innerContent'][ $device ]['value'] );
						}
					}
					if ( 'not compared' === $current['source'] ) {
						$gaps[] = "$field.$device";
					}
					$values[ $field ][ $device ] = $current;
				}
			}
			unset( $a['builderVersion'] );
			// Preserve exact delimiters for opaque content, including JSON spelling.
			$open = '';
			$close = '';
			if ( isset( $block['blockName'] ) ) {
				$end = strpos( $source, '-->', $offset );
				if ( false !== $end ) {
					$open = substr( $source, $offset, $end + 3 - $offset );
					$offset = $end + 3;
				}
			}
			$children = [];
			foreach ( $block['innerContent'] as $piece ) {
				if ( null === $piece ) {
					$child = $block['innerBlocks'][ count( $children ) ];
					$children[] = self::wording_nodes( [ $child ], $source, $offset, $path . '.', count( $children ) )[0];
				} else {
					$offset += strlen( $piece );
				}
			}
			if ( '' !== $open && '/-->' !== substr( $open, -4 ) && '<!--' === substr( $source, $offset, 4 ) ) {
				$end = strpos( $source, '-->', $offset );
				if ( false !== $end && preg_match( '~^<!--\s+/wp:~', substr( $source, $offset, 32 ) ) ) {
					$close = substr( $source, $offset, $end + 3 - $offset );
					$offset = $end + 3;
				}
			}
			$own = hash( 'sha256', serialize( [ $open, $block['attrs'], $container ? $html : $block['innerHTML'], $close ] ) );
			$tree = hash( 'sha256', $own . implode( '', array_column( $children, 'tree' ) ) );
			$nodes[] = [
				'type' => $type, 'path' => $path, 'label' => is_string( $label ) ? $label : '',
				'values' => $values, 'gaps' => $gaps, 'other' => hash( 'sha256', serialize( [ $a, $html ] ) ),
				'own' => $global ? $tree : $own, 'tree' => $tree, 'children' => $global ? [] : $children,
			];
		}
		return $nodes;
	}

	/** Align identical siblings in order. Bound the work for unusually wide parents. */
	private static function wording_anchors( $left, $right ) {
		$start = 0;
		$end = count( $left );
		$limit = count( $right );
		$pairs = [];
		while ( $start < min( $end, $limit ) && $left[ $start ] === $right[ $start ] ) {
			$pairs[ $start ] = $start;
			++$start;
		}
		while ( $end > $start && $limit > $start && $left[ $end - 1 ] === $right[ $limit - 1 ] ) {
			$pairs[ --$end ] = --$limit;
		}
		if ( ( $end - $start ) * ( $limit - $start ) > 65536 ) {
			$positions = [];
			for ( $j = $limit - 1; $j >= $start; --$j ) {
				$positions[ $right[ $j ] ][] = $j;
			}
			$next = $start;
			for ( $i = $start; $i < $end; ++$i ) {
				while ( ! empty( $positions[ $left[ $i ] ] ) ) {
					$j = array_pop( $positions[ $left[ $i ] ] );
					if ( $j >= $next ) {
						$pairs[ $i ] = $j;
						$next = $j + 1;
						break;
					}
				}
			}
		} elseif ( $end > $start && $limit > $start ) {
			// Longest common subsequence. Store only one byte of direction per cell.
			$steps = [];
			$lengths = array_fill( 0, $limit + 1, 0 );
			for ( $i = $end - 1; $i >= $start; --$i ) {
				$down = $lengths;
				$steps[ $i ] = str_repeat( ' ', $limit - $start );
				for ( $j = $limit - 1; $j >= $start; --$j ) {
					if ( $left[ $i ] === $right[ $j ] ) {
						$lengths[ $j ] = 1 + $down[ $j + 1 ];
						$steps[ $i ][ $j - $start ] = '=';
					} elseif ( $down[ $j ] < $lengths[ $j + 1 ] ) {
						$lengths[ $j ] = $lengths[ $j + 1 ];
						$steps[ $i ][ $j - $start ] = '>';
					}
				}
			}
			$i = $start;
			$j = $start;
			while ( $i < $end && $j < $limit ) {
				$step = $steps[ $i ][ $j - $start ];
				if ( '=' === $step ) {
					$pairs[ $i++ ] = $j++;
				} elseif ( '>' === $step ) {
					++$j;
				} else {
					++$i;
				}
			}
		}
		ksort( $pairs );
		return $pairs;
	}

	/** Compare only within matched parents. Carry unmatched subtrees to the move pass. */
	private static function wording_pairs( $left, $right, &$pending, &$pairs, $uncertain = false ) {
		$anchors = self::wording_anchors( array_column( $left, 'tree' ), array_column( $right, 'tree' ) );
		$matches = $anchors;
		$used = array_flip( $anchors );
		$pool = [];
		for ( $j = count( $right ) - 1; $j >= 0; --$j ) {
			$b = $right[ $j ];
			if ( ! isset( $used[ $j ] ) ) {
				$pool[ $b['tree'] ][] = $j;
			}
		}
		$moved = [];
		foreach ( $left as $i => $a ) {
			if ( ! isset( $matches[ $i ] ) && ! empty( $pool[ $a['tree'] ] ) ) {
				$j = array_pop( $pool[ $a['tree'] ] );
				$matches[ $i ] = $j;
				$used[ $j ] = $i;
				$moved[ $i ] = true;
			}
		}
		$x = 0;
		$y = 0;
		$anchors[ count( $left ) ] = count( $right );
		foreach ( $anchors as $stop => $until ) {
			$by_type = [];
			for ( $j = $until - 1; $j >= $y; --$j ) {
				if ( ! isset( $used[ $j ] ) ) {
					$by_type[ $right[ $j ]['type'] ][] = $j;
				}
			}
			for ( $i = $x; $i < $stop; ++$i ) {
				$type = $left[ $i ]['type'];
				if ( ! isset( $matches[ $i ] ) && ! empty( $by_type[ $type ] ) ) {
					$j = array_pop( $by_type[ $type ] );
					$matches[ $i ] = $j;
					$used[ $j ] = $i;
				}
			}
			$x = $stop + 1;
			$y = $until + 1;
		}
		foreach ( $left as $i => $a ) {
			if ( ! isset( $matches[ $i ] ) ) {
				$pending[0][] = $a;
				continue;
			}
			$b = $right[ $matches[ $i ] ];
			$move = isset( $moved[ $i ] );
			$likely = $uncertain || $move || $a['tree'] !== $b['tree'];
			$pairs[] = [ $a, $b, $move, $likely ];
			if ( $a['children'] || $b['children'] ) {
				self::wording_pairs( $a['children'], $b['children'], $pending, $pairs, $likely );
			}
		}
		foreach ( $right as $j => $b ) {
			if ( ! isset( $used[ $j ] ) ) {
				$pending[1][] = $b;
			}
		}
	}

	private static function wording_rows( $before, $after, &$unchanged, &$identical ) {
		$pending = [ [], [] ];
		$pairs = [];
		self::wording_pairs( $before, $after, $pending, $pairs );
		// Exact subtrees left over in different matched parents are possible transfers.
		$dest = [];
		foreach ( $pending[1] as $i => $b ) {
			$dest[ $b['tree'] ][] = $i;
		}
		foreach ( $pending[0] as $i => $a ) {
			if ( ! empty( $dest[ $a['tree'] ] ) ) {
				$j = array_pop( $dest[ $a['tree'] ] );
				$pairs[] = [ $a, $pending[1][ $j ], true, true ];
				unset( $pending[0][ $i ], $pending[1][ $j ] );
			}
		}
		foreach ( $pending as $side => $nodes ) {
			$stack = array_reverse( $nodes );
			while ( $stack ) {
				$n = array_pop( $stack );
				$pairs[] = [ $side ? null : $n, $side ? $n : null, false, false ];
				foreach ( array_reverse( $n['children'] ) as $child ) {
					$stack[] = $child;
				}
			}
		}
		foreach ( $pairs as list( $a, $b, $move, $likely ) ) {
			$node = $a ?? $b;
			$same = $a && $b && $a['own'] === $b['own'];
			if ( $same ) {
				if ( $node['gaps'] ) {
					++$identical;
				} elseif ( $node['values'] ) {
					++$unchanged;
				}
				if ( ! $move ) {
					continue;
				}
			}
			$gaps = $same ? [] : array_merge( $a['gaps'] ?? [], $b['gaps'] ?? [] );
			if ( $a && $b && ! $same && ( $a['other'] !== $b['other'] || $a['values'] === $b['values'] ) ) {
				$gaps[] = 'Other attributes or markup';
			}
			yield [
				'module' => $node['type'], 'label' => $node['label'], 'from' => $a['path'] ?? null, 'to' => $b['path'] ?? null,
				'action' => ! $a ? 'added' : ( ! $b ? 'removed' : ( $move ? 'moved' : 'review' ) ),
				'match' => $likely ? 'likely match' : null,
				'before' => $a['values'] ?? [], 'after' => $b['values'] ?? [],
				'not compared' => array_values( array_unique( $gaps ) ),
			];
		}
	}

	private static function wording_preview( $post, $content, $cursor ) {
		$binding = implode( '|', [
			get_current_blog_id(), get_current_user_id(), $post->ID,
			hash( 'sha256', $post->post_content ), hash( 'sha256', $content ),
		] );
		$token = static function ( $expires, $offset ) use ( $binding ) {
			$id = "$expires.$offset";
			return $id . '.' . hash_hmac( 'sha256', "$binding|$id", wp_salt( 'auth' ) );
		};
		$offset = 0;
		$expires = time() + 300;
		if ( null !== $cursor ) {
			if ( ! is_string( $cursor ) || ! preg_match( '/^(\d+)\.(\d+)\.[a-f0-9]{64}$/D', $cursor, $parts )
				|| time() >= $parts[1] || ! hash_equals( $token( $parts[1], $parts[2] ), $cursor ) ) {
				return null;
			}
			$expires = (int) $parts[1];
			$offset = (int) $parts[2];
		}
		$result = [
			'scope' => 'Stored wording only. Styles and unlisted settings are not compared. Likely matches are inferred. Check each pairing before approval.',
			'rows' => [], 'complete' => true, 'total_parts' => 0,
		];
		if ( 'et_pb_layout' === $post->post_type ) {
			$result['warning'] = self::library_undo_state( (int) $post->ID )
				? 'Request a backup to enable content-only undo. Check backup.restore.restorable after saving.'
				: 'DiviOps cannot undo shared or unverified layouts. Keep a separate backup.';
		}
		$pos = 0;
		$old = self::wording_nodes( ( new WP_Block_Parser() )->parse( $post->post_content ), $post->post_content, $pos );
		if ( $post->post_content === $content ) {
			// Count coverage on one side only. No alignment, comparison or pagination.
			$result['stored content identical'] = 0;
			$result['unchanged_modules'] = 0;
			while ( $old ) {
				$node = array_pop( $old );
				if ( $node['gaps'] ) {
					++$result['stored content identical'];
				} elseif ( $node['values'] ) {
					++$result['unchanged_modules'];
				}
				foreach ( $node['children'] as $child ) {
					$old[] = $child;
				}
			}
			return $result;
		}
		$pos = 0;
		$new = self::wording_nodes( ( new WP_Block_Parser() )->parse( $content ), $content, $pos );
		$size = 0;
		$identical = 0;
		$unchanged = 0;
		foreach ( self::wording_rows( $old, $new, $unchanged, $identical ) as $index => $row ) {
			$json = wp_json_encode( $row );
			$pieces = strlen( $json ) > 24000 ? str_split( $json, 8000 ) : [];
			foreach ( $pieces ?: [ null ] as $part => $piece ) {
				if ( $result['total_parts']++ < $offset || ! $result['complete'] ) {
					continue;
				}
				$item = null === $piece ? $row : [
					'row' => $index, 'part' => $part + 1, 'parts' => count( $pieces ), 'join_json' => $piece,
				];
				$size += strlen( wp_json_encode( $item ) );
				if ( $size > 30000 || count( $result['rows'] ) >= 20 ) {
					$result['complete'] = false;
					$result['next'] = $token( $expires, $offset + count( $result['rows'] ) );
					continue;
				}
				$result['rows'][] = $item;
			}
		}
		$result['unchanged_modules'] = $unchanged;
		$result['stored content identical'] = $identical;
		return $result;
	}
}
