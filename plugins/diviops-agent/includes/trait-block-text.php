<?php
/** One previewed plain-text replacement on a core page. */
defined( 'ABSPATH' ) || exit;

trait DiviOps_Agent_Block_Text {
	/** Count non-empty classic fragments once, ignore whitespace, descend only the selected branch. */
	private static function text_walk( array &$blocks, array $path, string $text, string $marker, &$original, string $parent = '' ): ?string {
		$index = 0;
		foreach ( $blocks as &$block ) {
			$name = $block['blockName'];
			if ( null === $name && '' === trim( $block['innerHTML'] ) ) {
				continue;
			}
			if ( $index++ !== $path[0] ) {
				continue;
			}
			$attrs = $block['attrs'];
			if ( isset( $attrs['lock'] ) || isset( $attrs['templateLock'] ) ) {
				return 'locked_block';
			}
			if ( isset( $attrs['metadata']['bindings'] ) ) {
				return 'bound_block';
			}
			if ( 'core/block' === $name ) {
				return 'synced_pattern';
			}
			if ( ( 'core/columns' === $parent ) !== ( 'core/column' === $name ) ) {
				return 'unsupported_block';
			}
			if ( count( $path ) > 1 ) {
				if ( ! in_array( $name, [ 'core/group', 'core/columns', 'core/column' ], true ) ) {
					return 'unsupported_block';
				}
				return self::text_walk( $block['innerBlocks'], array_slice( $path, 1 ), $text, $marker, $original, $name );
			}
			if ( ! in_array( $name, [ 'core/heading', 'core/paragraph' ], true ) ) {
				return 'unsupported_block';
			}
			$tag = 'core/heading' === $name ? 'h[1-6]' : 'p';
			if ( $block['innerBlocks'] || ! preg_match( '~\A(\s*<(' . $tag . ')(?:\s+[^<>]*)?>)([^<>]*)(</\2>\s*)\z~u', $block['innerHTML'], $m ) ) {
				return 'inline_formatting';
			}
			$original = $m[3];
			$old = html_entity_decode( $original, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! self::draft_text_ok( $old, 1500 ) ) {
				return 'unsupported_text';
			}
			if ( $old === $text ) {
				return 'unchanged_text';
			}
			$block['innerContent'] = [ $m[1] . $marker . $m[4] ];
			return null;
		}
		return 'block_not_found';
	}

	private static function text_busy( $page ): bool {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		if ( wp_check_post_lock( $page->ID ) ) {
			return true;
		}
		foreach ( wp_get_post_revisions( $page->ID, [ 'numberposts' => -1 ] ) as $revision ) {
			if ( wp_is_post_autosave( $revision ) && $revision->post_modified_gmt >= $page->post_modified_gmt ) {
				return true;
			}
		}
		return false;
	}

	public static function block_page_edit_text( $request ) {
		$a = $request->get_json_params();
		$id = $a['page_id'] ?? null;
		$path = $a['block_path'] ?? null;
		$text = $a['new_text'] ?? null;
		if ( ! self::can_create_block_draft() || '1' !== $request->get_header( 'X-DiviOps-Block-Text' )
			|| ! is_int( $id ) || $id <= 0 || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'read_post', $id ) ) {
			return self::envelope_error( 'forbidden', 'Check editing access and reconnect.', null, 403 );
		}
		if ( ! is_array( $path ) || ! $path || count( $path ) > 11 || array_values( $path ) !== $path
			|| count( array_filter( $path, 'is_int' ) ) !== count( $path ) || min( $path ) < 0
			|| ! self::draft_text_ok( $text, 1500 ) || ! is_bool( $a['dry_run'] ?? null )
			|| array_diff( array_keys( $a ), [ 'page_id', 'block_path', 'new_text', 'dry_run', 'confirmation', 'approve_visibility' ] ) ) {
			return self::envelope_error( 'invalid_input', 'Use a zero-based block path and plain replacement text.' );
		}
		$page = get_post( $id );
		$effects = [
			'draft' => 'Stays a draft. No immediate public change.',
			'publish' => 'Goes live immediately.',
			'future' => 'Changes the scheduled version immediately. Public at the scheduled time.',
			'private' => 'Changes immediately for authorized readers only. Stays private.',
		];
		if ( ! $page || 'page' !== $page->post_type || ! isset( $effects[ $page->post_status ] ) || $page->post_password
			|| ! use_block_editor_for_post( $page ) || ! wp_revisions_enabled( $page )
			|| 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) || preg_match( '/\[\/?et_pb_|<!--\s+\/?wp:divi\//i', $page->post_content )
			|| strlen( $page->post_content ) > 500000 ) {
			return self::envelope_error( 'unsupported', 'Use a core block page with revisions enabled.' );
		}
		if ( 1 === (int) wp_revisions_to_keep( $page ) ) {
			return self::envelope_error( 'unsafe_save', 'This page needs room for both the recovery revision and the saved version.', null, 409 );
		}
		if ( self::text_busy( $page ) ) {
			return self::envelope_error( 'busy', 'Another editor has this page open or a newer autosave exists. Resolve it first.', null, 409 );
		}
		$blocks = parse_blocks( $page->post_content );
		if ( serialize_blocks( $blocks ) !== $page->post_content ) {
			return self::envelope_error( 'unsafe_roundtrip', 'WordPress cannot preserve every byte of this page.' );
		}
		$marker = wp_generate_uuid4();
		$original = null;
		$error = self::text_walk( $blocks, $path, $text, $marker, $original );
		if ( null !== $error ) {
			$messages = [
				'block_not_found' => 'No block at that path. Count each non-empty classic HTML fragment once and ignore whitespace.',
				'unsupported_block' => 'Choose a core heading or paragraph at the top level or inside groups and columns.',
				'inline_formatting' => 'This text contains links, bold or other formatting that this edit cannot preserve.',
				'locked_block' => 'The block or its container is locked.',
				'bound_block' => 'The block or its container has a binding.',
				'synced_pattern' => 'This selection belongs to a synced pattern.',
				'unsupported_text' => 'Select non-empty plain text without shortcodes, up to 1500 bytes.',
				'unchanged_text' => 'The selected text already matches the replacement.',
			];
			return self::envelope_error( $error, $messages[ $error ] );
		}
		// Prove the exact prefix and suffix, even when identical text occurs elsewhere.
		$parts = explode( $marker, serialize_blocks( $blocks ) );
		if ( 2 !== count( $parts ) || $parts[0] . $original . $parts[1] !== $page->post_content ) {
			return self::envelope_error( 'unsafe_roundtrip', 'Could not isolate the selected text.' );
		}
		$old = html_entity_decode( $original, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$content = $parts[0] . htmlspecialchars( $text, ENT_NOQUOTES, 'UTF-8' ) . $parts[1];
		if ( wp_unslash( sanitize_post_field( 'post_content', wp_slash( $content ), $id, 'db' ) ) !== $content ) {
			return self::envelope_error( 'filtered', 'WordPress would filter the page. No content was saved.', null, 409 );
		}
		$preview = [
			'page_id' => $id, 'title' => $page->post_title, 'address' => get_permalink( $page ),
			'status' => $page->post_status, 'effect' => $effects[ $page->post_status ],
			'block_path' => $path, 'old_text' => $old, 'new_text' => $text,
			'checksum' => hash( 'sha256', $page->post_content ),
		];
		$token = hash_hmac( 'sha256', wp_json_encode( [ get_current_user_id(), $preview, $page->post_modified_gmt, $page->post_date, $page->post_author ] ), wp_salt() );
		if ( $a['dry_run'] ) {
			return self::envelope_success( $preview + [ 'confirmation' => $token, 'dry_run' => true ] );
		}
		if ( ! is_string( $a['confirmation'] ?? null ) || ! hash_equals( $token, $a['confirmation'] )
			|| ( 'draft' !== $page->post_status && true !== ( $a['approve_visibility'] ?? null ) ) ) {
			return self::envelope_error( 'confirmation_required', 'Preview again and explicitly approve the visibility effect before saving.', null, 409 );
		}
		return self::save_block_text( $page, $content );
	}

	/** Hold the page row through readback. A rollback undoes only our uncommitted changes. */
	private static function save_block_text( $page, string $content ) {
		global $wpdb;
		$id = $page->ID;
		$failure = 'Cannot guarantee a recoverable save on this database.';
		$tables = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (%s,%s)",
			$wpdb->posts, $wpdb->postmeta
		) );
		if ( 2 !== (int) $tables || false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) || false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::envelope_error( 'unsafe_save', $failure, null, 409 );
		}
		$read = static function () use ( $wpdb, $id ) {
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d FOR UPDATE", $id ) );
		};
		$matches = static function ( $row, $expected ) use ( $page ) {
			if ( ! $row || $row->post_content !== $expected ) {
				return false;
			}
			foreach ( [ 'post_type', 'post_title', 'post_name', 'post_author', 'post_date', 'post_date_gmt', 'post_status', 'post_password', 'post_parent', 'post_excerpt' ] as $key ) {
				if ( (string) $row->$key !== (string) $page->$key ) {
					return false;
				}
			}
			return true;
		};
		$guard = static function ( $data, $args ) use ( $matches, $id, $content ) {
			if ( (int) ( $args['ID'] ?? 0 ) === $id && ! $matches( (object) wp_unslash( $data ), $content ) ) {
				throw new RuntimeException();
			}
			return $data;
		};
		$done = false;
		try {
			$row = $read();
			$failure = 'Page changed or busy. Check it and preview again.';
			if ( ! $matches( $row, $page->post_content ) || $row->post_modified_gmt !== $page->post_modified_gmt || self::text_busy( $page ) ) {
				throw new RuntimeException();
			}
			$failure = 'Could not verify an exact recovery revision.';
			$revision = _wp_put_post_revision( $page );
			// Read storage directly before and after hooks. A cached revision may have been pruned.
			$recoverable = static function () use ( $wpdb, $revision, $id, $page ) {
				return is_int( $revision ) && $page->post_content === $wpdb->get_var( $wpdb->prepare(
					"SELECT post_content FROM $wpdb->posts WHERE ID = %d AND post_parent = %d AND post_type = 'revision' FOR UPDATE",
					$revision, $id
				) );
			};
			if ( ! $recoverable() ) {
				throw new RuntimeException();
			}
			$failure = 'Save or readback failed. Check the page and revision before retrying.';
			add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
			$result = wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $content, 'edit_date' => true ] ), true );
			if ( $result !== $id || ! $matches( $read(), $content ) || ! $recoverable() || false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException();
			}
			$done = true;
			// A second connection can cache the old row during the pre-commit hooks.
			clean_post_cache( $id );
			return self::envelope_success( [ 'page_id' => $id, 'revision' => $revision, 'checksum' => hash( 'sha256', $content ) ] );
		} catch ( Throwable $error ) {
			if ( $done ) {
				return self::envelope_error( 'cache_error', 'The edit committed. Check the page cache before continuing.', null, 500 );
			}
			return self::envelope_error( 'unsafe_save', $failure, null, 409 );
		} finally {
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
			if ( ! $done ) {
				$wpdb->query( 'ROLLBACK' );
				clean_post_cache( $id );
			}
		}
	}
}
