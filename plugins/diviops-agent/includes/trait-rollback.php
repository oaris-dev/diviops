<?php
/**
 * Rollback snapshot storage and read/delete tools.
 *
 * Typed storage inspection, cleanup, backup, and restore support.
 *
 * @package DiviOpsAgent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait DiviOps_Agent_Rollback {
	private static function rollback_snapshot_option_prefix(): string {
		return 'diviops_rollback_snapshot_';
	}

	private static function rollback_snapshot_created_stale_seconds(): int {
		$minute = defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60;
		return 15 * $minute;
	}

	private static function rollback_snapshot_validate_id( $snapshot_id ) {
		$snapshot_id = sanitize_text_field( (string) $snapshot_id );
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{2,127}$/', $snapshot_id ) ) {
			return false;
		}
		return $snapshot_id;
	}

	private static function rollback_snapshot_option_name( string $snapshot_id ): string {
		return self::rollback_snapshot_option_prefix() . $snapshot_id;
	}

	private static function rollback_snapshot_id_from_option_name( string $option_name ) {
		$prefix = self::rollback_snapshot_option_prefix();
		if ( 0 !== strpos( $option_name, $prefix ) ) {
			return false;
		}
		return self::rollback_snapshot_validate_id( substr( $option_name, strlen( $prefix ) ) );
	}

	/**
	 * Normalize the database-local options insertion sequence without relying on
	 * the platform integer width.
	 *
	 * @return string|null Canonical unsigned BIGINT decimal, or null when unsafe.
	 */
	private static function rollback_snapshot_storage_sequence( $option_id ): ?string {
		if ( ! is_int( $option_id ) && ! is_string( $option_id ) ) {
			return null;
		}
		$sequence = (string) $option_id;
		if ( ! preg_match( '/^[0-9]+$/', $sequence ) ) {
			return null;
		}
		$sequence = ltrim( $sequence, '0' );
		if ( '' === $sequence ) {
			return null;
		}
		$maximum = '18446744073709551615';
		if ( strlen( $sequence ) > strlen( $maximum ) || ( strlen( $sequence ) === strlen( $maximum ) && 0 < strcmp( $sequence, $maximum ) ) ) {
			return null;
		}
		return $sequence;
	}

	private static function rollback_snapshot_current_user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	private static function rollback_snapshot_user_login(): ?string {
		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return null;
		}
		$user = wp_get_current_user();
		if ( ! is_object( $user ) || empty( $user->user_login ) ) {
			return null;
		}
		return (string) $user->user_login;
	}

	private static function rollback_snapshot_expiry_seconds(): int {
		$day = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		return 7 * $day;
	}

	private static function rollback_snapshot_requested( $request ): bool {
		$value = $request->get_param( 'backup' ) ?? false;
		if ( function_exists( 'rest_sanitize_boolean' ) ) {
			return rest_sanitize_boolean( $value );
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( (string) $value ), [ '1', 'true', 'yes', 'on' ], true );
	}

	private static function rollback_snapshot_now(): string {
		return gmdate( 'c' );
	}

	private static function rollback_snapshot_checksum( string $value ): string {
		return 'sha256:' . hash( 'sha256', $value );
	}

	private static function rollback_snapshot_generate_id( int $post_id, string $tool ): string {
		$seed = $tool . '|' . $post_id . '|' . microtime( true ) . '|' . wp_rand();
		return 'snap_' . gmdate( 'YmdHis' ) . '_' . substr( hash( 'sha256', $seed ), 0, 16 );
	}

	private static function rollback_snapshot_side_effect_meta_keys(): array {
		return [
			'_et_pb_use_builder',
			'_et_pb_use_divi_5',
			'_et_pb_page_layout',
			'_et_pb_built_for_post_type',
		];
	}

	private static function rollback_snapshot_capture_side_effects( int $post_id ): array {
		$post_meta = [];
		foreach ( self::rollback_snapshot_side_effect_meta_keys() as $key ) {
			$exists = function_exists( 'metadata_exists' )
				? metadata_exists( 'post', $post_id, $key )
				: '' !== (string) get_post_meta( $post_id, $key, true );
			$post_meta[ $key ] = [
				'exists' => (bool) $exists,
				'value'  => $exists ? get_post_meta( $post_id, $key, true ) : null,
			];
		}

		return [ 'post_meta' => $post_meta ];
	}

	private static function rollback_snapshot_target_from_post( $post ): array {
		return [
			'kind'      => 'post',
			'id'        => (int) $post->ID,
			'post_type' => sanitize_key( (string) ( $post->post_type ?? '' ) ),
		];
	}

	private static function rollback_snapshot_before_from_post( $post ): array {
		$value = (string) ( $post->post_content ?? '' );
		return [
			'checksum'     => self::rollback_snapshot_checksum( $value ),
			'byte_length'  => strlen( $value ),
			'value'        => $value,
			'side_effects' => self::rollback_snapshot_capture_side_effects( (int) $post->ID ),
		];
	}

	/** Read authoritative state, including assignments and separate CSS. Never expand shared items. */
	private static function library_undo_state( int $id, bool $lock = false ) {
		global $wpdb;
		if ( ! function_exists( 'wp_get_object_terms' ) || ! $id ) {
			return null;
		}
		$row = $lock
			? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d FOR UPDATE", $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $id ), ARRAY_A );
		if ( ! $row || 'et_pb_layout' !== $row['post_type'] || ! in_array( $row['post_status'], [ 'publish', 'draft', 'private' ], true ) ) {
			return null;
		}
		$meta = $lock
			? $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM $wpdb->postmeta WHERE post_id = %d ORDER BY meta_id FOR UPDATE", $id ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM $wpdb->postmeta WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return null;
		}
		$locked = false;
		$stable = [];
		foreach ( $meta as $m ) {
			if ( '_edit_lock' === $m['meta_key'] ) {
				$locked = $locked || (int) $m['meta_value'] > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 );
			} elseif ( '_et_builder_module_features_cache' !== $m['meta_key'] ) {
				$stable[] = $m;
			}
		}
		$terms = $lock
			? $wpdb->get_results( $wpdb->prepare(
			"SELECT r.term_taxonomy_id,r.term_order,t.taxonomy,s.slug FROM $wpdb->term_relationships r
			JOIN $wpdb->term_taxonomy t ON t.term_taxonomy_id=r.term_taxonomy_id
			JOIN $wpdb->terms s ON s.term_id=t.term_id WHERE r.object_id=%d ORDER BY r.term_taxonomy_id FOR UPDATE", $id
		), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare(
			"SELECT r.term_taxonomy_id,r.term_order,t.taxonomy,s.slug FROM $wpdb->term_relationships r
			JOIN $wpdb->term_taxonomy t ON t.term_taxonomy_id=r.term_taxonomy_id
			JOIN $wpdb->terms s ON s.term_id=t.term_id WHERE r.object_id=%d ORDER BY r.term_taxonomy_id", $id
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			return null;
		}
		$types = [];
		foreach ( $terms as $t ) {
			$types[ $t['taxonomy'] ][] = $t['slug'];
		}
		// Divi falls back to local scope and the requested type for older items.
		// Leave an absent type unknown. Never infer through conflicting terms.
		if ( isset( $types['scope'] ) && ! in_array( $types['scope'], [ [ 'not_global' ], [ 'non_global' ] ], true ) ) {
			return null;
		}
		if ( isset( $types['layout_type'] ) && ( 1 !== count( $types['layout_type'] )
			|| ! in_array( $types['layout_type'][0], [ 'layout', 'section', 'row', 'module' ], true ) ) ) {
			return null;
		}
		if ( ! isset( $types['scope'] ) ) {
			// Search stored references, including nested blocks, without expanding them
			// or disclosing the referring posts. Match numeric and quoted IDs exactly.
			$pattern = '"globalModule"[[:space:]]*:[[:space:]]*"?[[:space:]]*[+-]?0*' . $id . '([^0-9]|$)';
			$used = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_content REGEXP %s LIMIT 1", $pattern ) );
			if ( null !== $used || $wpdb->last_error ) {
				return null;
			}
		}
		$content = $row['post_content'];
		unset( $row['post_content'] );
		return [
			'identity' => hash( 'sha256', serialize( [ get_current_blog_id(), $id, html_entity_decode( $row['guid'], ENT_QUOTES, 'UTF-8' ), $row['post_date_gmt'], $terms ] ) ),
			'attributes' => hash( 'sha256', serialize( [ $row, $stable, $terms ] ) ),
			'content' => $content, 'locked' => $locked, 'status' => $row['post_status'],
		];
	}

	private static function library_undo_signature( array $record ): string {
		unset( $record['library']['signature'] );
		return hash_hmac( 'sha256', serialize( $record ), wp_salt( 'auth' ) );
	}

	private static function library_undo_available( array $record ): bool {
		$proof = $record['library'] ?? [];
		$before = $record['before'] ?? [];
		return 1 === ( $proof['version'] ?? null ) && isset( $proof['identity'], $proof['attributes'], $proof['after'], $proof['signature'] )
			&& 'write_applied' === ( $record['status'] ?? '' ) && ! empty( $record['restore']['restorable'] )
			&& is_string( $before['value'] ?? null ) && strlen( $before['value'] ) === ( $before['byte_length'] ?? null )
			&& self::rollback_snapshot_checksum( $before['value'] ) === ( $before['checksum'] ?? null )
			&& is_string( $proof['signature'] ) && hash_equals( self::library_undo_signature( $record ), $proof['signature'] );
	}

	private static function library_undo( $post, array $record, bool $preview, $confirmation, $cursor ) {
		global $wpdb;
		$id = (int) $post->ID;
		$fail = static function ( $message, $status = 409 ) {
			return self::envelope_error( 403 === $status ? 'forbidden' : ( 400 === $status ? 'invalid_input' : 'conflict' ), $message, null, $status );
		};
		if ( ! self::library_undo_available( $record ) ) {
			return $fail( 'Cannot undo shared layouts or older, incomplete or already restored backups.', 400 );
		}
		$type = get_post_type_object( 'et_pb_layout' );
		if ( ! $type || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'unfiltered_html' )
			|| ( 'draft' !== $post->post_status && ! current_user_can( $type->cap->publish_posts ) ) ) {
			return $fail( 'Library undo needs edit and unfiltered HTML permissions, plus publication rights for published or private items.', 403 );
		}
		$until = $preview ? time() + 300 : ( is_string( $confirmation ) && preg_match( '/^(\d+)\.[a-f0-9]{64}$/D', $confirmation, $parts ) ? (int) $parts[1] : 0 );
		$token = $until . '.' . hash_hmac( 'sha256', serialize( [ get_current_user_id(), $until, $record['library']['signature'] ] ), wp_salt( 'auth' ) );
		if ( ! $preview && ( null !== $cursor || time() >= $until || ! hash_equals( $token, $confirmation ) ) ) {
			return $fail( 'Preview the library undo first. After approval, send its current confirmation.' );
		}
		$name = self::rollback_snapshot_option_name( $record['snapshot_id'] );
		$before = $record['before']['value'];
		$data = [
			'snapshot_id' => $record['snapshot_id'], 'target' => $record['target'], 'dry_run' => $preview,
			'scope' => 'Only library content. Inserted copies stay independent. By default no embedding pages are refreshed. Check pages that use another plugin to embed this item.',
		];
		if ( ! $preview ) {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND ENGINE='InnoDB' AND table_name IN (%s,%s,%s,%s,%s,%s)",
				$wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships
			) );
			if ( 6 !== (int) $count || false === $wpdb->query( 'START TRANSACTION' ) ) {
				return $fail( 'Library undo requires transactional WordPress tables and a separate transaction.' );
			}
		}
		$committed = false;
		try {
			$state = self::library_undo_state( $id, ! $preview );
			if ( ! $state || $state['identity'] !== $record['library']['identity'] ) {
				return $fail( 'The layout is shared, missing, replaced or reassigned.' );
			}
			if ( $state['locked'] ) {
				return $fail( 'This layout is open for editing. Close the editor and wait for its lock to expire.' );
			}
			if ( $record['library']['after'] !== $state['attributes'] || $state['content'] !== $post->post_content
				|| self::rollback_snapshot_checksum( $state['content'] ) !== $record['after']['checksum'] ) {
				return $fail( 'The layout changed after the backup. Nothing was overwritten.' );
			}
			if ( $preview ) {
				$data['wording'] = self::wording_preview( $post, $before, $cursor );
				if ( null === $data['wording'] ) {
					return $fail( 'Start a fresh undo preview.' );
				}
				unset( $data['wording']['warning'] );
				if ( $data['wording']['complete'] ) {
					$data['library_confirmation'] = $token;
				}
				return self::envelope_success( $data );
			}
			$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name=%s FOR UPDATE", $name ) );
			if ( maybe_serialize( $record ) !== $stored ) {
				return $fail( 'Backup changed. Start again.' );
			}
			// Avoid publishing a recovery option to a persistent cache before commit.
			$copy = self::rollback_snapshot_build_record( $post, 'diviops_rollback_snapshot_restore', [ 'source' => $record['snapshot_id'] ] );
			$copy_name = self::rollback_snapshot_option_name( $copy['snapshot_id'] );
			$copy['status'] = 'write_applied';
			$copy['after'] = [ 'checksum' => $record['before']['checksum'], 'byte_length' => strlen( $before ), 'side_effects' => $copy['before']['side_effects'] ];
			$copy['library']['after'] = $state['attributes'];
			$copy['library']['signature'] = self::library_undo_signature( $copy );
			if ( ! self::library_undo_available( $copy ) || 1 !== $wpdb->insert( $wpdb->options, [
				'option_name' => $copy_name, 'option_value' => maybe_serialize( $copy ), 'autoload' => 'no',
			] ) || maybe_serialize( $copy ) !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name=%s", $copy_name ) ) ) {
				return $fail( 'Could not verify the recovery backup.' );
			}
			if ( 1 !== $wpdb->update( $wpdb->posts, [ 'post_content' => $before ], [ 'ID' => $id ] ) ) {
				return $fail( 'Could not restore the content.' );
			}
			$check = self::library_undo_state( $id, true );
			$record['status'] = 'restore_applied';
			$record['restore'] = [ 'restorable' => false, 'restored_at' => self::rollback_snapshot_now(), 'restored_by' => get_current_user_id() ];
			if ( ! $check || $check['locked'] || $check['content'] !== $before || $check['attributes'] !== $state['attributes']
				|| 1 !== $wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $record ) ], [ 'option_name' => $name ] )
				|| maybe_serialize( $record ) !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name=%s", $name ) )
				|| false === $wpdb->query( 'COMMIT' ) ) {
				return $fail( 'Library undo could not be verified.' );
			}
			$committed = true;
		} finally {
			if ( ! $preview && ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
		wp_cache_delete( $name, 'options' );
		clean_post_cache( $id );
		self::invalidate_divi_cache( $id, false );
		/**
		 * Supply verified live page IDs for a custom library embed. Empty by default.
		 * Only editable pages have generated CSS and module/feature detection cleared. No discovery.
		 *
		 * @param int[] $ids Consumer page IDs, as integers.
		 * @param int   $id  Restored library item ID.
		 */
		foreach ( (array) apply_filters( 'diviops_library_consumer_ids', [], $id ) as $page ) {
			if ( is_int( $page ) && $page > 0 && 'page' === get_post_type( $page ) && current_user_can( 'edit_post', $page ) ) {
				self::invalidate_divi_cache( $page, false );
				// No save hook runs here. Divi can reuse stale detection even after CSS removal.
				delete_post_meta( $page, '_divi_dynamic_assets_cached_modules' );
				delete_post_meta( $page, '_divi_dynamic_assets_cached_feature_used' );
			}
		}
		$data['restore_backup'] = self::rollback_snapshot_summary_for_record( $copy );
		$data['status'] = 'restore_applied';
		return self::envelope_success( $data );
	}

	// Recompute on read too. Older records advertised restore for every type.
	private static function rollback_snapshot_restore_info( $post, array $info, ?array $record = null ): array {
		if ( 'et_pb_layout' === ( $post->post_type ?? '' ) ) {
			$available = null === $record ? self::library_undo_state( (int) $post->ID ) : self::library_undo_available( $record );
			$info['restorable'] = (bool) $available;
			$info['message'] = $available ? 'Preview and confirm to undo content only. Independent copies stay unchanged.' : 'Cannot undo shared, unverified or previously restored layouts or older backups. Keep a separate backup.';
			if ( ! $available ) {
				$info['reason'] = 'unsupported_post_type';
			}
			return $info;
		}
		if ( ! self::rollback_snapshot_supported_target( $post ) ) {
			$info['restorable'] = false;
			$info['reason']     = 'unsupported_post_type';
			$info['message']    = 'DiviOps cannot restore snapshots for this post type. Keep a separate backup before editing.';
		}
		return $info;
	}

	private static function rollback_snapshot_plan_for_post_write( $post, string $tool, array $operation ): array {
		$before = self::rollback_snapshot_before_from_post( $post );
		unset( $before['value'] );

		return [
			'requested'  => true,
			'created'    => false,
			'dry_run'    => true,
			'tool'       => $tool,
			'operation'  => (object) $operation,
			'target'     => self::rollback_snapshot_target_from_post( $post ),
			'restore'    => self::rollback_snapshot_restore_info( $post, [ 'restorable' => true ] ),
			'before'     => $before,
			'created_at' => null,
			'expires_at' => null,
		];
	}

	private static function rollback_snapshot_noop_for_post_write( $post, string $tool, array $operation ): array {
		$plan = self::rollback_snapshot_plan_for_post_write( $post, $tool, $operation );
		$plan['dry_run'] = false;
		$plan['reason']  = 'noop';
		$plan['restore']['restorable'] = false;
		return $plan;
	}

	private static function rollback_snapshot_build_record( $post, string $tool, array $operation ) {
		$snapshot_id = self::rollback_snapshot_generate_id( (int) $post->ID, $tool );
		$created_at  = self::rollback_snapshot_now();
		$expires_at  = gmdate( 'c', time() + self::rollback_snapshot_expiry_seconds() );
		$record      = [
			'schema_version' => 1,
			'snapshot_id'    => $snapshot_id,
			'status'         => 'created',
			'created_at'     => $created_at,
			'expires_at'     => $expires_at,
			'created_by'     => [
				'user_id' => self::rollback_snapshot_current_user_id(),
				'login'   => self::rollback_snapshot_user_login(),
			],
			'tool'           => $tool,
			'operation'      => array_merge( [ 'dry_run' => false ], $operation ),
			'target'         => self::rollback_snapshot_target_from_post( $post ),
			'before'         => self::rollback_snapshot_before_from_post( $post ),
			'after'          => [
				'checksum'     => null,
				'byte_length'  => null,
				'side_effects' => null,
			],
			'restore'        => self::rollback_snapshot_restore_info( $post, [ 'restorable' => true, 'restored_at' => null, 'restored_by' => null ] ),
			'cleanup'        => [ 'deleted_at' => null, 'deleted_by' => null ],
		];

		if ( 'et_pb_layout' === $post->post_type && $record['restore']['restorable'] ) {
			$state = self::library_undo_state( (int) $post->ID );
			if ( $state && $state['content'] === $post->post_content ) {
				$record['library'] = [ 'version' => 1, 'identity' => $state['identity'], 'attributes' => $state['attributes'] ];
			}
		}
		return $record;
	}

	private static function rollback_snapshot_create_for_post_write( $post, string $tool, array $operation ) {
		$record = self::rollback_snapshot_build_record( $post, $tool, $operation );
		$snapshot_id = $record['snapshot_id'];
		$option_name = self::rollback_snapshot_option_name( $snapshot_id );
		$added       = add_option( $option_name, $record, '', 'no' );
		if ( ! $added || ( isset( $record['library'] ) && ! self::rollback_snapshot_record_persisted( $record ) ) ) {
			return new WP_Error(
				'rollback_snapshot.storage_failed',
				'Could not create rollback snapshot before content write.',
				[
					'status' => 500,
					'hint'   => 'Retry after confirming the WordPress options table is writable.',
					'target' => self::rollback_snapshot_target_from_post( $post ),
				]
			);
		}

		return $record;
	}

	private static function rollback_snapshot_summary_for_record( array $record ): array {
		if ( array_key_exists( 'created', $record ) && false === $record['created'] && empty( $record['snapshot_id'] ) ) {
			$record['requested'] = true;
			return $record;
		}

		$summary = self::rollback_snapshot_normalize_record( $record, self::rollback_snapshot_option_name( (string) $record['snapshot_id'] ), $record );
		if ( null === $summary ) {
			return [
				'requested'   => true,
				'created'     => true,
				'snapshot_id' => (string) ( $record['snapshot_id'] ?? '' ),
				'status'      => (string) ( $record['status'] ?? '' ),
			];
		}
		$summary['requested'] = true;
		$summary['created']   = true;
		return $summary;
	}

	private static function rollback_snapshot_mark_post_write( array $record, string $status, ?string $after_content = null ): array {
		$record['status'] = $status;
		if ( null !== $after_content ) {
			$record['after'] = [
				'checksum'     => self::rollback_snapshot_checksum( $after_content ),
				'byte_length'  => strlen( $after_content ),
				'side_effects' => self::rollback_snapshot_capture_side_effects( (int) $record['target']['id'] ),
			];
		}
		if ( isset( $record['library'] ) && 'write_applied' === $status ) {
			$state = self::library_undo_state( (int) $record['target']['id'] );
			if ( $state && $state['identity'] === $record['library']['identity'] && $state['content'] === $after_content ) {
				$record['library']['after'] = $state['attributes'];
				$record['library']['signature'] = self::library_undo_signature( $record );
			}
		}
		update_option( self::rollback_snapshot_option_name( (string) $record['snapshot_id'] ), $record, false );
		if ( isset( $record['library'] ) && ! self::rollback_snapshot_record_persisted( $record ) ) {
			unset( $record['library'] );
		}
		return $record;
	}

	private static function rollback_snapshot_mark_from_write_error( array $record, $error ): array {
		$code   = is_object( $error ) && method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
		$data   = is_object( $error ) && method_exists( $error, 'get_error_data' ) ? $error->get_error_data() : null;
		$status = 'aborted_before_write';
		if ( false !== strpos( $code, '.content_write_corruption' ) ) {
			$status = is_array( $data ) && true === ( $data['revert']['verified'] ?? null ) ? 'write_failed_restored' : 'write_failed';
		}
		$current = get_post( (int) $record['target']['id'] );
		$after   = $current && isset( $current->post_content ) ? (string) $current->post_content : null;
		return self::rollback_snapshot_mark_post_write( $record, $status, $after );
	}

	private static function rollback_snapshot_error_with_summary( $error, array $record ) {
		$data = is_object( $error ) && method_exists( $error, 'get_error_data' ) && is_array( $error->get_error_data() )
			? $error->get_error_data()
			: [];
		$data['backup'] = self::rollback_snapshot_summary_for_record( $record );
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	private static function rollback_snapshot_add_to_response( array $response, ?array $record ): array {
		if ( null !== $record ) {
			$response['backup'] = self::rollback_snapshot_summary_for_record( $record );
		}
		return $response;
	}

	private static function rollback_snapshot_created_by_current_user( array $record ): bool {
		$user_id = self::rollback_snapshot_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		$created_by = self::rollback_snapshot_as_array( $record['created_by'] ?? [] );
		return $user_id === (int) ( $created_by['user_id'] ?? 0 );
	}

	private static function rollback_snapshot_as_array( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_object( $value ) ) {
			return get_object_vars( $value );
		}
		return [];
	}

	private static function rollback_snapshot_raw_byte_size( $raw_value, array $record ): int {
		if ( is_string( $raw_value ) ) {
			return strlen( $raw_value );
		}
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $record ) : json_encode( $record );
		return is_string( $json ) ? strlen( $json ) : 0;
	}

	private static function rollback_snapshot_normalize_record( array $record, string $option_name, $raw_value = null, ?string $autoload = null ) {
		$option_snapshot_id = self::rollback_snapshot_id_from_option_name( $option_name );
		$snapshot_id        = self::rollback_snapshot_validate_id( $record['snapshot_id'] ?? $option_snapshot_id );
		if ( false === $option_snapshot_id || false === $snapshot_id || $option_snapshot_id !== $snapshot_id ) {
			return null;
		}

		$target = self::rollback_snapshot_as_array( $record['target'] ?? [] );
		$target_id = absint( $target['id'] ?? 0 );
		if ( $target_id <= 0 ) {
			return null;
		}
		$target_kind = sanitize_key( (string) ( $target['kind'] ?? 'post' ) );
		if ( '' === $target_kind ) {
			$target_kind = 'post';
		}

		$status = sanitize_key( (string) ( $record['status'] ?? 'created' ) );
		if ( '' === $status ) {
			$status = 'created';
		}

		$created_at = sanitize_text_field( (string) ( $record['created_at'] ?? '' ) );
		$expires_at = sanitize_text_field( (string) ( $record['expires_at'] ?? '' ) );
		$created_ts = '' !== $created_at ? strtotime( $created_at ) : false;
		$expires_ts = '' !== $expires_at ? strtotime( $expires_at ) : false;
		$now = time();

		$created_by = self::rollback_snapshot_as_array( $record['created_by'] ?? [] );
		$before     = self::rollback_snapshot_as_array( $record['before'] ?? [] );
		$after      = self::rollback_snapshot_as_array( $record['after'] ?? [] );
		$restore    = self::rollback_snapshot_as_array( $record['restore'] ?? [] );
		$cleanup    = self::rollback_snapshot_as_array( $record['cleanup'] ?? [] );

		return [
			'schema_version' => absint( $record['schema_version'] ?? 1 ),
			'snapshot_id'    => $snapshot_id,
			'status'         => $status,
			'created_at'     => $created_at,
			'expires_at'     => $expires_at,
			'expired'        => false !== $expires_ts && $expires_ts < $now,
			'interrupted'    => 'created' === $status && false !== $created_ts && ( $now - $created_ts ) > self::rollback_snapshot_created_stale_seconds(),
			'created_by'     => [
				'user_id' => absint( $created_by['user_id'] ?? 0 ),
				'login'   => sanitize_text_field( (string) ( $created_by['login'] ?? '' ) ),
			],
			'tool'           => sanitize_key( (string) ( $record['tool'] ?? '' ) ),
			'operation'      => (object) self::rollback_snapshot_as_array( $record['operation'] ?? [] ),
			'target'         => [
				'kind'      => $target_kind,
				'id'        => $target_id,
				'post_type' => sanitize_key( (string) ( $target['post_type'] ?? '' ) ),
			],
			'before'         => [
				'checksum'    => sanitize_text_field( (string) ( $before['checksum'] ?? '' ) ),
				'byte_length' => isset( $before['byte_length'] ) ? absint( $before['byte_length'] ) : null,
				'has_value'   => array_key_exists( 'value', $before ),
			],
			'after'          => [
				'checksum'    => sanitize_text_field( (string) ( $after['checksum'] ?? '' ) ),
				'byte_length' => isset( $after['byte_length'] ) ? absint( $after['byte_length'] ) : null,
			],
			'restore'        => self::rollback_snapshot_restore_info( (object) $target, [
				'restorable'  => (bool) ( $restore['restorable'] ?? false ),
				'restored_at' => isset( $restore['restored_at'] ) ? sanitize_text_field( (string) $restore['restored_at'] ) : null,
			], $record ),
			'cleanup'        => [
				'deleted_at' => isset( $cleanup['deleted_at'] ) ? sanitize_text_field( (string) $cleanup['deleted_at'] ) : null,
			],
			'option'         => [
				'name'      => $option_name,
				'autoload'  => null === $autoload ? null : sanitize_key( (string) $autoload ),
				'byte_size' => self::rollback_snapshot_raw_byte_size( $raw_value, $record ),
			],
		];
	}

	private static function rollback_snapshot_target_post( array $summary ) {
		return function_exists( 'get_post' ) ? get_post( (int) $summary['target']['id'] ) : null;
	}

	/**
	 * Batch-load managed-inventory targets and prime their post-meta caches.
	 *
	 * @param int[] $target_ids Snapshot target post IDs.
	 * @return array<int,object> Posts keyed by ID.
	 */
	private static function rollback_snapshot_managed_target_posts( array $target_ids ): array {
		$target_ids = array_values( array_unique( array_filter( array_map( 'absint', $target_ids ) ) ) );
		if ( empty( $target_ids ) ) {
			return [];
		}

		$posts = [];
		if ( function_exists( 'get_posts' ) ) {
			$loaded = get_posts( [
				'post__in'               => $target_ids,
				'post_type'              => 'any',
				'post_status'            => 'any',
				'numberposts'             => count( $target_ids ),
				'orderby'                 => 'post__in',
				'suppress_filters'        => false,
				'no_found_rows'           => true,
				'update_post_meta_cache'  => true,
				'update_post_term_cache'  => false,
			] );
			foreach ( is_array( $loaded ) ? $loaded : [] as $post ) {
				if ( is_object( $post ) && ! empty( $post->ID ) ) {
					$posts[ (int) $post->ID ] = $post;
				}
			}
			// Query filters can scope the batch result (for example, to the
			// current language). Backfill requested IDs individually so an
			// existing recovery target is never misclassified as missing.
			foreach ( $target_ids as $target_id ) {
				if ( isset( $posts[ $target_id ] ) ) {
					continue;
				}
				$post = function_exists( 'get_post' ) ? get_post( $target_id ) : null;
				if ( is_object( $post ) && ! empty( $post->ID ) ) {
					$posts[ (int) $post->ID ] = $post;
				}
			}
			return $posts;
		}

		// Standalone fixtures and unusually small hosts may not expose get_posts().
		foreach ( $target_ids as $target_id ) {
			$post = function_exists( 'get_post' ) ? get_post( $target_id ) : null;
			if ( $post ) {
				$posts[ $target_id ] = $post;
			}
		}
		return $posts;
	}

	private static function rollback_snapshot_target_access( array $summary ): array {
		$post = self::rollback_snapshot_target_post( $summary );
		if ( $post ) {
			return [
				'exists'  => true,
				'allowed' => self::can_inspect_post_object( $post ),
				'creator' => self::rollback_snapshot_created_by_current_user( $summary ),
				'admin'   => current_user_can( 'manage_options' ),
			];
		}

		$creator = self::rollback_snapshot_created_by_current_user( $summary );
		$admin   = current_user_can( 'manage_options' );
		return [
			'exists'  => false,
			'allowed' => $creator || $admin,
			'creator' => $creator,
			'admin'   => $admin,
		];
	}

	private static function rollback_snapshot_scan_records( int $scan_limit = 250 ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return [];
		}

		$like = $wpdb->esc_like( self::rollback_snapshot_option_prefix() ) . '%';
		$scan_limit = max( 1, min( 1000, $scan_limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- `$wpdb->options` is the WordPress options table; this bounded snapshot scan prepares both values and has no stable cache API equivalent.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT %d", $like, $scan_limit ) );
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$records = [];
		foreach ( $rows as $row ) {
			$option_name  = is_array( $row ) ? (string) ( $row['option_name'] ?? '' ) : (string) ( $row->option_name ?? '' );
			$option_value = is_array( $row ) ? ( $row['option_value'] ?? null ) : ( $row->option_value ?? null );
			$autoload     = is_array( $row ) ? ( $row['autoload'] ?? null ) : ( $row->autoload ?? null );
			$value        = maybe_unserialize( $option_value );
			if ( ! is_array( $value ) ) {
				continue;
			}
			$summary = self::rollback_snapshot_normalize_record( $value, $option_name, $option_value, null === $autoload ? null : (string) $autoload );
			if ( null !== $summary ) {
				$records[] = $summary;
			}
		}

		usort(
			$records,
			static function ( $a, $b ) {
				return strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) );
			}
		);

		return $records;
	}

	/**
	 * Return the complete metadata-only snapshot inventory used by trusted
	 * site-local recovery orchestration.
	 *
	 * This is deliberately a PHP service seam, not a REST route. The Pro
	 * caller must pass the site-wide administrator gate before it can inspect
	 * viability, and this method repeats that gate before touching records.
	 * Snapshot payload bytes and raw post-meta values never leave this method.
	 *
	 * @return array|WP_Error Complete inventory evidence or a refusal.
	 */
	public static function rollback_snapshot_managed_inventory() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', 'Managed rollback inventory requires manage_options.', [ 'status' => 403 ] );
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return new WP_Error( 'rollback_snapshot.inventory_unavailable', 'Rollback snapshot inventory is unavailable.', [ 'status' => 500 ] );
		}

		$maximum = 1000;
		$like    = $wpdb->esc_like( self::rollback_snapshot_option_prefix() ) . '%';
		// Fetch one sentinel row beyond the supported ceiling so orchestration
		// can fail closed instead of planning from a silently truncated subset.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded internal inventory has no stable cache API equivalent.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT %d", $like, $maximum + 1 ) );
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'rollback_snapshot.inventory_unavailable', 'Rollback snapshot inventory query failed.', [ 'status' => 500 ] );
		}

		$truncated = count( $rows ) > $maximum;
		$rows      = array_slice( $rows, 0, $maximum );
		$records   = [];
		$target_ids = [];
		foreach ( $rows as $row ) {
			$option_value = is_array( $row ) ? ( $row['option_value'] ?? null ) : ( $row->option_value ?? null );
			$value = maybe_unserialize( $option_value );
			if ( is_array( $value ) ) {
				$target = self::rollback_snapshot_as_array( $value['target'] ?? [] );
				if ( ! empty( $target['id'] ) ) {
					$target_ids[] = absint( $target['id'] );
				}
			}
		}
		$target_posts = self::rollback_snapshot_managed_target_posts( $target_ids );
		$target_side_effects = [];
		foreach ( $rows as $row ) {
			$option_name       = is_array( $row ) ? (string) ( $row['option_name'] ?? '' ) : (string) ( $row->option_name ?? '' );
			$option_value      = is_array( $row ) ? ( $row['option_value'] ?? null ) : ( $row->option_value ?? null );
			$autoload          = is_array( $row ) ? ( $row['autoload'] ?? null ) : ( $row->autoload ?? null );
			$storage_option_id = is_array( $row ) ? ( $row['option_id'] ?? null ) : ( $row->option_id ?? null );
			$storage_sequence  = self::rollback_snapshot_storage_sequence( $storage_option_id );
			$value             = maybe_unserialize( $option_value );
			$snapshot_id_from_option_name = self::rollback_snapshot_id_from_option_name( $option_name );
			$byte_size         = is_string( $option_value ) ? strlen( $option_value ) : ( is_array( $value ) ? self::rollback_snapshot_raw_byte_size( $option_value, $value ) : 0 );

			if ( ! is_array( $value ) ) {
				$records[] = [
					'snapshot_id'      => false === $snapshot_id_from_option_name ? '' : $snapshot_id_from_option_name,
					'storage_sequence' => $storage_sequence,
					'malformed'        => true,
					'viable'           => false,
					'viability_reasons' => [ 'record_not_array' ],
					'option'           => [ 'autoload' => null === $autoload ? null : sanitize_key( (string) $autoload ), 'byte_size' => $byte_size ],
				];
				continue;
			}

			$summary = self::rollback_snapshot_normalize_record( $value, $option_name, $option_value, null === $autoload ? null : (string) $autoload );
			if ( null === $summary ) {
				$records[] = [
					'snapshot_id'      => false === $snapshot_id_from_option_name ? '' : $snapshot_id_from_option_name,
					'storage_sequence' => $storage_sequence,
					'malformed'        => true,
					'viable'           => false,
					'viability_reasons' => [ 'record_identity_invalid' ],
					'option'           => [ 'autoload' => null === $autoload ? null : sanitize_key( (string) $autoload ), 'byte_size' => $byte_size ],
				];
				continue;
			}

			$reasons = [];
			if ( 1 !== (int) $summary['schema_version'] ) {
				$reasons[] = 'schema_unsupported';
			}
			if ( empty( $summary['before']['has_value'] ) ) {
				$reasons[] = 'payload_missing';
			}
			if ( ! preg_match( '/^sha256:[a-f0-9]{64}$/', (string) $summary['before']['checksum'] ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/', (string) $summary['after']['checksum'] ) ) {
				$reasons[] = 'checksum_evidence_missing';
			}
			if ( empty( $summary['restore']['restorable'] ) || 'write_applied' !== $summary['status'] ) {
				$reasons[] = 'status_not_restorable';
			}

			$target_id = (int) $summary['target']['id'];
			$post = $target_posts[ $target_id ] ?? null;
			if ( ! $post ) {
				$reasons[] = 'target_missing';
			} elseif ( ! self::rollback_snapshot_supported_target( $post ) ) {
				$reasons[] = 'target_unsupported';
			} elseif ( ! self::can_inspect_post_object( $post ) ) {
				$reasons[] = 'permission_uncertain';
			} else {
				$current_checksum = self::rollback_snapshot_checksum( (string) ( $post->post_content ?? '' ) );
				if ( ! hash_equals( (string) $summary['after']['checksum'], $current_checksum ) ) {
					$reasons[] = 'content_drift';
				}
				$after = self::rollback_snapshot_as_array( $value['after'] ?? [] );
				$expected_side_effects = self::rollback_snapshot_as_array( $after['side_effects'] ?? [] );
				if ( ! empty( $expected_side_effects ) && ! isset( $target_side_effects[ $target_id ] ) ) {
					$target_side_effects[ $target_id ] = self::rollback_snapshot_capture_side_effects( $target_id );
				}
				if ( ! empty( $expected_side_effects ) && ! self::rollback_snapshot_side_effects_equal( $expected_side_effects, $target_side_effects[ $target_id ] ) ) {
					$reasons[] = 'side_effect_drift';
				}
			}

			$records[] = [
				'snapshot_id'      => $summary['snapshot_id'],
				'storage_sequence' => $storage_sequence,
				'schema_version'   => $summary['schema_version'],
				'serializer'       => 'wordpress_divi_full_content.v1',
				'status'           => $summary['status'],
				'created_at'       => $summary['created_at'],
				'expires_at'       => $summary['expires_at'],
				'expired'          => $summary['expired'],
				'interrupted'      => $summary['interrupted'],
				'target'           => array_merge( $summary['target'], [ 'exists' => (bool) $post ] ),
				'before_checksum'  => $summary['before']['checksum'],
				'after_checksum'   => $summary['after']['checksum'],
				'restorable'       => $summary['restore']['restorable'],
				'malformed'        => false,
				'viable'           => empty( $reasons ),
				'viability_reasons' => $reasons,
				'option'           => [
					'autoload'  => $summary['option']['autoload'],
					'byte_size' => $summary['option']['byte_size'],
				],
			];
		}

		usort( $records, static function ( $a, $b ) { return strcmp( (string) ( $a['snapshot_id'] ?? '' ), (string) ( $b['snapshot_id'] ?? '' ) ); } );
		return [
			'complete'        => ! $truncated,
			'truncated'       => $truncated,
			'limit'           => $maximum,
			'count'           => count( $records ),
			'bytes'           => array_sum( array_map( static function ( $record ) { return (int) ( $record['option']['byte_size'] ?? 0 ); }, $records ) ),
			'malformed_count' => count( array_filter( $records, static function ( $record ) { return ! empty( $record['malformed'] ); } ) ),
			'records'         => $records,
		];
	}

	/**
	 * Delete one exact snapshot ID for trusted managed-retention code.
	 * Existing target permission and missing-target administrator cleanup
	 * semantics remain owned here in Free/core.
	 *
	 * @return array|WP_Error Deletion/readback evidence or a refusal.
	 */
	public static function rollback_snapshot_managed_delete_exact( $snapshot_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', 'Managed rollback deletion requires manage_options.', [ 'status' => 403 ] );
		}
		$snapshot_id = self::rollback_snapshot_validate_id( $snapshot_id );
		if ( false === $snapshot_id ) {
			return new WP_Error( 'invalid_input', 'Invalid rollback snapshot id.', [ 'status' => 400 ] );
		}

		$option_name = self::rollback_snapshot_option_name( $snapshot_id );
		$record      = get_option( $option_name, null );
		if ( ! is_array( $record ) ) {
			return [ 'snapshot_id' => $snapshot_id, 'deleted' => false, 'already_absent' => true, 'byte_size' => 0 ];
		}
		$summary = self::rollback_snapshot_normalize_record( $record, $option_name, $record );
		if ( null === $summary ) {
			return new WP_Error( 'rollback_snapshot.malformed', 'Rollback snapshot record is malformed.', [ 'status' => 409, 'snapshot_id' => $snapshot_id ] );
		}
		$access = self::rollback_snapshot_target_access( $summary );
		if ( ! $access['allowed'] ) {
			return new WP_Error( 'forbidden', 'You cannot delete this rollback snapshot.', [ 'status' => 403, 'snapshot_id' => $snapshot_id ] );
		}

		$deleted = delete_option( $option_name );
		$absent  = null === get_option( $option_name, null );
		if ( ! $deleted || ! $absent ) {
			return new WP_Error( 'rollback_snapshot.delete_failed', 'Rollback snapshot deletion did not verify.', [ 'status' => 500, 'snapshot_id' => $snapshot_id, 'deleted' => (bool) $deleted, 'absent' => $absent ] );
		}
		return [
			'snapshot_id' => $snapshot_id,
			'deleted'     => true,
			'already_absent' => false,
			'byte_size'   => (int) $summary['option']['byte_size'],
			'target'      => [ 'kind' => $summary['target']['kind'], 'id' => $summary['target']['id'], 'exists' => $access['exists'] ],
		];
	}

	private static function rollback_snapshot_filtered_summaries( $request ): array {
		$target_kind = sanitize_key( (string) ( $request->get_param( 'target_kind' ) ?? '' ) );
		$target_id   = absint( $request->get_param( 'target_id' ) ?? 0 );
		$status      = sanitize_key( (string) ( $request->get_param( 'status' ) ?? '' ) );
		$limit       = absint( $request->get_param( 'limit' ) ?? 20 );
		$limit       = max( 1, min( 100, $limit ) );

		$rows = [];
		foreach ( self::rollback_snapshot_scan_records() as $summary ) {
			if ( '' !== $target_kind && $target_kind !== $summary['target']['kind'] ) {
				continue;
			}
			if ( $target_id > 0 && $target_id !== (int) $summary['target']['id'] ) {
				continue;
			}
			if ( '' !== $status && $status !== $summary['status'] ) {
				continue;
			}

			$access = self::rollback_snapshot_target_access( $summary );
			if ( ! $access['allowed'] ) {
				continue;
			}
			$summary['target']['exists'] = $access['exists'];
			if ( ! $access['exists'] ) {
				$summary['payload_redacted'] = true;
				$summary['warning']          = 'target_missing_metadata_only';
			}
			$rows[] = $summary;
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		return $rows;
	}

	public static function rollback_snapshot_list( $request ) {
		$snapshots = self::rollback_snapshot_filtered_summaries( $request );
		return self::envelope_success( [
			'snapshots' => $snapshots,
			'count'     => count( $snapshots ),
		] );
	}

	public static function rollback_snapshot_get( $request ) {
		$snapshot_id = self::rollback_snapshot_validate_id( $request->get_param( 'snapshot_id' ) );
		if ( false === $snapshot_id ) {
			return self::envelope_error( 'invalid_input', 'Invalid rollback snapshot id.', 'Use the snapshot_id returned by diviops_rollback_snapshot_list.', 400 );
		}

		$option_name = self::rollback_snapshot_option_name( $snapshot_id );
		$record      = get_option( $option_name, null );
		if ( ! is_array( $record ) ) {
			return self::envelope_error( 'not_found', 'Rollback snapshot not found.', null, 404, [ 'snapshot_id' => $snapshot_id ] );
		}
		$summary = self::rollback_snapshot_normalize_record( $record, $option_name, $record );
		if ( null === $summary ) {
			return self::envelope_error( 'invalid_input', 'Rollback snapshot record is malformed.', null, 400, [ 'snapshot_id' => $snapshot_id ] );
		}

		$access = self::rollback_snapshot_target_access( $summary );
		if ( ! $access['allowed'] ) {
			return self::envelope_error( 'forbidden', 'You cannot inspect this rollback snapshot target.', null, 403, [ 'snapshot_id' => $snapshot_id, 'target' => $summary['target'] ] );
		}

		$include_value = rest_sanitize_boolean( $request->get_param( 'include_value' ) ?? false );
		$summary['target']['exists'] = $access['exists'];
		$data = [ 'snapshot' => $summary ];

		if ( ! $access['exists'] ) {
			$data['snapshot']['payload_redacted'] = true;
			$data['snapshot']['warning']          = 'target_missing_payload_redacted';
			return self::envelope_success( $data );
		}

		if ( $include_value ) {
			$before = self::rollback_snapshot_as_array( $record['before'] ?? [] );
			$after  = self::rollback_snapshot_as_array( $record['after'] ?? [] );
			$data['snapshot']['before']['value'] = $before['value'] ?? null;
			if ( isset( $before['side_effects'] ) ) {
				$data['snapshot']['before']['side_effects'] = $before['side_effects'];
			}
			if ( isset( $after['side_effects'] ) ) {
				$data['snapshot']['after']['side_effects'] = $after['side_effects'];
			}
		}

		return self::envelope_success( $data );
	}

	public static function rollback_snapshot_delete( $request ) {
		$snapshot_id = self::rollback_snapshot_validate_id( $request->get_param( 'snapshot_id' ) );
		if ( false === $snapshot_id ) {
			return self::envelope_error( 'invalid_input', 'Invalid rollback snapshot id.', 'Use the snapshot_id returned by diviops_rollback_snapshot_list.', 400 );
		}

		$option_name = self::rollback_snapshot_option_name( $snapshot_id );
		$record      = get_option( $option_name, null );
		if ( ! is_array( $record ) ) {
			return self::envelope_error( 'not_found', 'Rollback snapshot not found.', null, 404, [ 'snapshot_id' => $snapshot_id ] );
		}
		$summary = self::rollback_snapshot_normalize_record( $record, $option_name, $record );
		if ( null === $summary ) {
			return self::envelope_error( 'invalid_input', 'Rollback snapshot record is malformed.', null, 400, [ 'snapshot_id' => $snapshot_id ] );
		}

		$access = self::rollback_snapshot_target_access( $summary );
		if ( ! $access['allowed'] ) {
			return self::envelope_error( 'forbidden', 'You cannot delete this rollback snapshot.', null, 403, [ 'snapshot_id' => $snapshot_id, 'target' => $summary['target'] ] );
		}

		$deleted = delete_option( $option_name );
		return self::envelope_success( [
			'snapshot_id' => $snapshot_id,
			'deleted'     => (bool) $deleted,
			'target'      => [
				'kind'   => $summary['target']['kind'],
				'id'     => $summary['target']['id'],
				'exists' => $access['exists'],
			],
			'deleted_by'  => [
				'user_id' => self::rollback_snapshot_current_user_id(),
				'login'   => self::rollback_snapshot_user_login(),
			],
		] );
	}

	private static function rollback_snapshot_supported_target( $post ): bool {
		return is_object( $post ) && in_array(
			(string) ( $post->post_type ?? '' ),
			[ 'post', 'page', 'et_header_layout', 'et_body_layout', 'et_footer_layout' ],
			true
		);
	}

	private static function rollback_snapshot_normalize_nested_value( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value );
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::rollback_snapshot_normalize_nested_value( $item );
		}
		return $value;
	}

	private static function rollback_snapshot_side_effects_equal( array $expected, array $actual ): bool {
		return self::rollback_snapshot_normalize_nested_value( $expected['post_meta'] ?? [] ) === self::rollback_snapshot_normalize_nested_value( $actual['post_meta'] ?? [] );
	}

	private static function rollback_snapshot_restore_side_effects( int $post_id, array $side_effects ) {
		$captured = self::rollback_snapshot_as_array( $side_effects['post_meta'] ?? [] );
		foreach ( self::rollback_snapshot_side_effect_meta_keys() as $key ) {
			if ( ! array_key_exists( $key, $captured ) ) {
				continue;
			}
			$state = self::rollback_snapshot_as_array( $captured[ $key ] );
			if ( ! empty( $state['exists'] ) ) {
				update_post_meta( $post_id, $key, $state['value'] ?? null );
			} else {
				delete_post_meta( $post_id, $key );
			}
		}

		$readback = self::rollback_snapshot_capture_side_effects( $post_id );
		if ( ! self::rollback_snapshot_side_effects_equal( $side_effects, $readback ) ) {
			return new WP_Error(
				'rollback_snapshot.side_effect_readback_failed',
				'Rollback content was written, but captured Divi post-meta did not verify after restore.',
				[ 'status' => 500, 'side_effects' => [ 'expected' => $side_effects, 'readback' => $readback ] ]
			);
		}
		return $readback;
	}

	public static function rollback_snapshot_restore( $request ) {
		return self::rollback_snapshot_restore_service(
			$request->get_param( 'snapshot_id' ),
			rest_sanitize_boolean( $request->get_param( 'dry_run' ) ?? false ), false,
			$request->get_param( 'library_confirmation' ), $request->get_param( 'wording_cursor' )
		);
	}

	/** Shared Free restore; protection is an internal choice, never a REST input. */
	public static function rollback_snapshot_restore_service( $snapshot_id, bool $dry_run = false, bool $protect_current = false, $confirmation = null, $cursor = null ) {
		$point = null;
		$respond = static function ( $response ) use ( $protect_current, &$point ) {
			if ( ! $protect_current ) {
				return $response;
			}
			$body = $response->get_data();
			if ( empty( $body['ok'] ) ) {
				// Keep the original failure, but do not expose content or historical meta.
				$data = self::rollback_snapshot_as_array( $body['error']['data'] ?? [] );
				$body['error']['data'] = array_intersect_key( $data, array_flip( [ 'snapshot_id', 'record_id', 'committed', 'changed_fields', 'prior_checksum', 'intended_checksum', 'expected_checksum', 'restored_checksum' ] ) );
				$body['error']['data']['recovery_point'] = null !== $point
					? self::rollback_snapshot_finish_recovery_point( $point, true )
					: [ 'created' => false, 'finalized' => false, 'usable' => false, 'recovery_attempted' => false, 'recovery_verified' => false ];
				if ( null !== $point && ! array_key_exists( 'committed', $body['error']['data'] ) ) {
					$body['error']['data']['committed'] = $body['error']['data']['recovery_point']['state_changed'] ?? null;
				}
				$response->set_data( $body );
			}
			return $response;
		};
		$snapshot_id = self::rollback_snapshot_validate_id( $snapshot_id );
		if ( false === $snapshot_id ) {
			return $respond( self::envelope_error( 'invalid_input', 'Invalid rollback snapshot id.', 'Use the snapshot_id returned by diviops_rollback_snapshot_list.', 400 ) );
		}

		$option_name = self::rollback_snapshot_option_name( $snapshot_id );
		$record      = get_option( $option_name, null );
		if ( ! is_array( $record ) ) {
			return $respond( self::envelope_error( 'not_found', 'Rollback snapshot not found.', null, 404, [ 'snapshot_id' => $snapshot_id ] ) );
		}
		$summary = self::rollback_snapshot_normalize_record( $record, $option_name, $record );
		if ( null === $summary ) {
			return $respond( self::envelope_error( 'invalid_input', 'Rollback snapshot record is malformed.', null, 400, [ 'snapshot_id' => $snapshot_id ] ) );
		}

		// Do not read or copy before.value until the live target's row-level edit gate passes.
		$post = self::rollback_snapshot_target_post( $summary );
		if ( ! $post ) {
			return $respond( self::envelope_error( 'not_found', 'Rollback snapshot target no longer exists.', null, 404, [ 'snapshot_id' => $snapshot_id, 'target' => $summary['target'] ] ) );
		}
		if ( ! self::can_inspect_post_object( $post ) ) {
			return $respond( self::envelope_error( 'forbidden', 'You cannot restore this rollback snapshot target.', null, 403, [ 'snapshot_id' => $snapshot_id, 'target' => $summary['target'] ] ) );
		}
		if ( 'et_pb_layout' === $post->post_type || 'et_pb_layout' === $summary['target']['post_type'] ) {
			if ( $snapshot_id !== $record['snapshot_id'] ) {
				return self::envelope_error( 'invalid_input', 'Backup identity mismatch.', null, 400 );
			}
			return self::library_undo( $post, $record, $dry_run, $confirmation, $cursor );
		}
		if ( null !== $confirmation || null !== $cursor ) {
			return self::envelope_error( 'invalid_input', 'These fields require a library snapshot.', null, 400 );
		}
		if ( ! self::rollback_snapshot_supported_target( $post ) ) {
			return $respond( self::envelope_error( 'invalid_input', 'This rollback snapshot target type is not supported by the restore MVP.', null, 400, [ 'snapshot_id' => $snapshot_id, 'post_type' => (string) $post->post_type ] ) );
		}

		$before = self::rollback_snapshot_as_array( $record['before'] ?? [] );
		$after  = self::rollback_snapshot_as_array( $record['after'] ?? [] );
		if ( empty( $summary['restore']['restorable'] ) || ! array_key_exists( 'value', $before ) || empty( $after['checksum'] ) ) {
			return $respond( self::envelope_error( 'conflict', 'Rollback snapshot is not in a restorable state.', null, 409, [ 'snapshot_id' => $snapshot_id, 'status' => $summary['status'] ] ) );
		}

		$current_content      = (string) ( $post->post_content ?? '' );
		$current_checksum     = self::rollback_snapshot_checksum( $current_content );
		$current_side_effects = self::rollback_snapshot_capture_side_effects( (int) $post->ID );
		$after_side_effects   = self::rollback_snapshot_as_array( $after['side_effects'] ?? [] );
		$content_drift        = ! hash_equals( (string) $after['checksum'], $current_checksum );
		$side_effect_drift    = ! empty( $after_side_effects ) && ! self::rollback_snapshot_side_effects_equal( $after_side_effects, $current_side_effects );
		if ( $content_drift || $side_effect_drift ) {
			return $respond( self::envelope_error(
				'conflict',
				'Rollback refused because the target changed after the snapshot write.',
				'Inspect the drift and create a fresh guarded backup before any later restore attempt. This MVP has no force override.',
				409,
				[
					'snapshot_id' => $snapshot_id,
					'drift'       => [
						'content'      => $content_drift,
						'side_effects' => $side_effect_drift,
						'expected_after_checksum' => (string) $after['checksum'],
						'current_checksum'        => $current_checksum,
						'expected_after_side_effects' => $after_side_effects,
						'current_side_effects'        => $current_side_effects,
					],
				]
			) );
		}

		$restore_content = (string) $before['value'];
		if ( $protect_current ) {
			foreach ( [ $restore_content, $current_content ] as $content ) {
				$preflight = self::assert_divi_full_content_safe_for_write( $content, 'content' );
				if ( is_wp_error( $preflight ) ) {
					return $respond( self::envelope_from_content_write_error( $preflight ) );
				}
			}
		}
		if ( $dry_run ) {
			return self::dry_run_response(
				"Would restore rollback snapshot {$snapshot_id} to {$post->post_type}#{$post->ID}.",
				[ [ 'kind' => 'rollback_snapshot.restore', 'target' => "{$post->post_type}#{$post->ID}", 'before' => [ 'checksum' => $current_checksum ], 'after' => [ 'checksum' => self::rollback_snapshot_checksum( $restore_content ) ] ] ]
			);
		}
		if ( $protect_current ) {
			$captured = self::rollback_snapshot_create_for_post_write( $post, 'rollback_snapshot_restore', [ 'snapshot_id' => $snapshot_id ] );
			if ( is_wp_error( $captured ) ) {
				return $respond( self::envelope_from_content_write_error( $captured ) );
			}
			if ( ! self::rollback_snapshot_record_persisted( $captured ) ) {
				return self::envelope_error( 'rollback_snapshot.capture_readback_failed', 'Pre-restore recovery point did not verify in storage.', null, 500, [ 'snapshot_id' => $snapshot_id, 'committed' => false, 'recovery_point' => [ 'snapshot_id' => $captured['snapshot_id'], 'created' => true, 'capture_verified' => false, 'finalized' => false, 'usable' => false, 'recovery_attempted' => false, 'recovery_verified' => false ] ] );
			}
			$point = $captured;
		}

		$result = self::update_post_content_with_integrity_guard(
			(int) $post->ID,
			$restore_content,
			'rollback_snapshot',
			"rollback snapshot {$snapshot_id}",
			$current_content
		);
		if ( is_wp_error( $result ) ) {
			return $respond( self::envelope_from_content_write_error( $result ) );
		}

		$side_effect_readback = self::rollback_snapshot_restore_side_effects( (int) $post->ID, self::rollback_snapshot_as_array( $before['side_effects'] ?? [] ) );
		if ( is_wp_error( $side_effect_readback ) ) {
			$error_data = $side_effect_readback->get_error_data();
			self::invalidate_divi_cache( (int) $post->ID );
			return $respond( self::envelope_error(
				'rollback_snapshot.side_effect_readback_failed',
				'Rollback content was written, but captured Divi post-meta did not verify after restore.',
				'The target content changed; inspect the side-effect diagnostics before retrying.',
				500,
				[
					'snapshot_id'       => $snapshot_id,
					'record_id'         => (int) $post->ID,
					'committed'         => true,
					'changed_fields'    => [ 'post_content', 'post_meta' ],
					'prior_checksum'    => $current_checksum,
					'intended_checksum' => self::rollback_snapshot_checksum( $restore_content ),
					'side_effects'      => is_array( $error_data ) ? ( $error_data['side_effects'] ?? null ) : null,
				]
			) );
		}

		$readback          = get_post( (int) $post->ID );
		$readback_content  = $readback && isset( $readback->post_content ) ? (string) $readback->post_content : '';
		$restored_checksum = self::rollback_snapshot_checksum( $readback_content );
		$expected_checksum = self::rollback_snapshot_checksum( $restore_content );
		if ( ! hash_equals( $expected_checksum, $restored_checksum ) ) {
			self::invalidate_divi_cache( (int) $post->ID );
			return $respond( self::envelope_error(
				'readback_failed',
				'Rollback restore readback checksum did not match after the content write.',
				'The target content may have changed; inspect checksums before retrying.',
				500,
				[
					'snapshot_id'       => $snapshot_id,
					'record_id'         => (int) $post->ID,
					'committed'         => true,
					'changed_fields'    => [ 'post_content', 'post_meta' ],
					'prior_checksum'    => $current_checksum,
					'expected_checksum' => $expected_checksum,
					'restored_checksum' => $restored_checksum,
				]
			) );
		}

		$protection = null !== $point ? self::rollback_snapshot_finish_recovery_point( $point, false ) : null;
		if ( null !== $protection && empty( $protection['usable'] ) ) {
			self::invalidate_divi_cache( (int) $post->ID );
			return self::envelope_error( 'rollback_snapshot.finalization_failed', 'Restore wrote content, but its recovery point did not verify.', null, 500, [ 'snapshot_id' => $snapshot_id, 'committed' => true, 'changed_fields' => [ 'post_content', 'post_meta' ], 'recovery_point' => $protection ] );
		}

		self::invalidate_divi_cache( (int) $post->ID );
		$record['status']                            = 'restore_applied';
		$record['restore']                           = self::rollback_snapshot_as_array( $record['restore'] ?? [] );
		$record['restore']['restored_at']            = self::rollback_snapshot_now();
		$record['restore']['restored_by']            = [ 'user_id' => self::rollback_snapshot_current_user_id(), 'login' => self::rollback_snapshot_user_login() ];
		$record['restore']['prior_current_checksum'] = $current_checksum;
		$record['restore']['restored_checksum']      = $restored_checksum;
		update_option( $option_name, $record, false );
		if ( $protect_current && ! self::rollback_snapshot_record_persisted( $record ) ) {
			return $respond( self::envelope_error( 'rollback_snapshot.status_readback_failed', 'Restore wrote content, but its snapshot status did not verify in storage.', null, 500, [ 'snapshot_id' => $snapshot_id, 'committed' => true ] ) );
		}

		$data = [
			'snapshot_id'           => $snapshot_id,
			'target'                => [ 'kind' => 'post', 'id' => (int) $post->ID, 'post_type' => (string) $post->post_type ],
			'prior_current_checksum' => $current_checksum,
			'restored_checksum'      => $restored_checksum,
			'readback'               => [ 'verified' => true, 'checksum' => $restored_checksum, 'byte_length' => strlen( $readback_content ), 'side_effects' => $side_effect_readback ],
			'cache'                  => [ 'invalidated' => true, 'post_id' => (int) $post->ID ],
			'status'                 => [ 'before' => $summary['status'], 'after' => 'restore_applied', 'restored_at' => $record['restore']['restored_at'] ],
			'force'                  => [ 'supported' => false, 'used' => false ],
			'restore_backup'         => [ 'created' => false, 'deferred' => true, 'reason' => 'Strict checksum binding prevents intervening-state overwrite in this MVP.' ],
		];
		if ( $protect_current ) {
			unset( $data['readback']['side_effects'] );
			$data['restore_backup'] = $protection;
		}
		return self::envelope_success( $data );
	}

	private static function rollback_snapshot_record_persisted( array $record ): bool {
		$stored = get_option( self::rollback_snapshot_option_name( $record['snapshot_id'] ), null );
		return is_array( $stored ) && self::rollback_snapshot_normalize_nested_value( $stored ) === self::rollback_snapshot_normalize_nested_value( $record );
	}

	/** Finalize observed state before allowing one strict, unprotected recovery. */
	private static function rollback_snapshot_finish_recovery_point( array $point, bool $failed ): array {
		$evidence = [ 'snapshot_id' => $point['snapshot_id'], 'created' => true, 'capture_verified' => true, 'finalized' => false, 'usable' => false, 'before_checksum' => $point['before']['checksum'], 'recovery_attempted' => false, 'recovery_verified' => false ];
		$post = self::rollback_snapshot_target_post( [ 'target' => $point['target'] ] );
		if ( ! $post || ! self::can_inspect_post_object( $post ) ) {
			return $evidence;
		}
		$content = (string) $post->post_content;
		$meta = self::rollback_snapshot_capture_side_effects( (int) $post->ID );
		$unchanged = $point['before']['value'] === $content && self::rollback_snapshot_side_effects_equal( $point['before']['side_effects'], $meta );
		$evidence['state_changed'] = ! $unchanged;
		$point = self::rollback_snapshot_mark_post_write( $point, $failed && $unchanged ? 'aborted_before_write' : 'write_applied', $content );
		$evidence['after_checksum'] = $point['after']['checksum'];
		$evidence['finalized'] = self::rollback_snapshot_record_persisted( $point );
		$evidence['usable'] = $evidence['finalized'] && 'write_applied' === $point['status'];
		if ( ! $failed || $unchanged || ! $evidence['usable'] ) {
			return $evidence;
		}
		$evidence['recovery_attempted'] = true;
		$recovery = self::rollback_snapshot_restore_service( $point['snapshot_id'], false, false )->get_data();
		$readback = get_post( (int) $post->ID );
		$restored_point = $point;
		$restored_point['status'] = 'restore_applied';
		$restored_point['restore']['restored_at'] = $recovery['data']['status']['restored_at'] ?? null;
		$restored_point['restore']['restored_by'] = [ 'user_id' => self::rollback_snapshot_current_user_id(), 'login' => self::rollback_snapshot_user_login() ];
		$restored_point['restore']['prior_current_checksum'] = $point['after']['checksum'];
		$restored_point['restore']['restored_checksum'] = $point['before']['checksum'];
		$evidence['recovery_verified'] = ! empty( $recovery['ok'] ) && $readback
			&& $point['before']['value'] === (string) $readback->post_content
			&& self::rollback_snapshot_side_effects_equal( $point['before']['side_effects'], self::rollback_snapshot_capture_side_effects( (int) $post->ID ) )
			&& self::rollback_snapshot_record_persisted( $restored_point );
		$evidence['usable'] = false;
		return $evidence;
	}
}
