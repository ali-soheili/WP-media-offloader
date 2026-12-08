<?php
/**
 * Core: routing, duplicate names, uploading after sizes are generated,
 * URL rewriting, remote deletion and fetching files back for editing.
 *
 * Post meta used per attachment:
 *   _wpmo_offloaded  1 when every file of the attachment is on the media server
 *   _wpmo_files      list of paths (relative to uploads/) that are on the server
 *   _wpmo_status     done | pending | failed
 *   _wpmo_error      last error message
 *   _wpmo_attempts   number of failed attempts
 */

defined( 'ABSPATH' ) || exit;

class WPMO_Offloader {

	/** @var WPMO_Offloader */
	private static $instance;

	/** Attachment IDs whose sizes are being generated right now. */
	private $generating = array();

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		$s = WPMO_Settings::all();

		// Image sizes (works even when offloading is off).
		add_filter( 'intermediate_image_sizes_advanced', array( $this, 'filter_sizes' ), 20, 3 );
		add_filter( 'big_image_size_threshold', array( $this, 'big_threshold' ), 20 );

		if ( $s['enabled'] && WPMO_Settings::is_configured() ) {
			add_filter( 'upload_dir', array( $this, 'upload_dir' ) );
			add_filter( 'wp_handle_upload_prefilter', array( $this, 'rename_incoming' ) );
			add_filter( 'wp_handle_sideload_prefilter', array( $this, 'rename_incoming' ) );
			add_filter( 'wp_unique_filename', array( $this, 'unique_filename' ), 20, 6 );
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'after_generate' ), 999, 2 );
			add_filter( 'wp_update_attachment_metadata', array( $this, 'after_update' ), 999, 2 );
		}

		// These must keep working even if auto-offload is switched off later.
		add_action( 'delete_attachment', array( $this, 'delete_remote' ), 5 );
		add_filter( 'load_image_to_edit_path', array( $this, 'ensure_local_for_edit' ), 5, 2 );
		add_filter( 'wp_get_original_image_path', array( $this, 'ensure_local_original' ), 5, 2 );

		if ( $s['rewrite_urls'] && WPMO_Settings::media_url() ) {
			add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 99, 2 );
			add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset' ), 99, 5 );
		}
		if ( $s['rewrite_content'] && WPMO_Settings::media_url() ) {
			foreach ( array( 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ) as $hook ) {
				add_filter( $hook, array( $this, 'filter_content' ), 99 );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Image sizes                                                         */
	/* ------------------------------------------------------------------ */

	public function filter_sizes( $sizes, $meta = array(), $attachment_id = 0 ) {
		if ( $attachment_id ) {
			$this->generating[ $attachment_id ] = true;
		}
		if ( WPMO_Settings::get( 'sizes_limit' ) ) {
			$keep = (array) WPMO_Settings::get( 'sizes' );
			foreach ( array_keys( $sizes ) as $name ) {
				if ( ! in_array( $name, $keep, true ) ) {
					unset( $sizes[ $name ] );
				}
			}
		}
		return $sizes;
	}

	public function big_threshold( $threshold ) {
		$v = (int) WPMO_Settings::get( 'big_threshold' );
		return $v > 0 ? $v : false;
	}

	/* ------------------------------------------------------------------ */
	/* Routing                                                             */
	/* ------------------------------------------------------------------ */

	/** Builds the folder (relative to uploads/) from the pattern. */
	public static function build_subdir( $year = null, $month = null ) {
		$now     = current_time( 'timestamp' );
		$year    = $year ? $year : gmdate( 'Y', $now );
		$month   = $month ? $month : gmdate( 'm', $now );
		$pattern = (string) WPMO_Settings::get( 'path_pattern' );
		$path    = strtr( $pattern, array(
			'{year}'  => $year,
			'{month}' => $month,
			'{day}'   => gmdate( 'd', $now ),
		) );
		$path   = preg_replace( '#\{[^}]*\}#', '', $path ); // Unknown tokens.
		$prefix = (string) WPMO_Settings::get( 'path_prefix' );
		$full   = trim( $prefix . '/' . $path, '/' );
		return preg_replace( '#/+#', '/', $full );
	}

	public function upload_dir( $uploads ) {
		// Keep WordPress' choice of year/month (it uses the post's date when uploading inside a post).
		$year = $month = null;
		if ( ! empty( $uploads['subdir'] ) && preg_match( '#/(\d{4})/(\d{2})$#', $uploads['subdir'], $m ) ) {
			$year  = $m[1];
			$month = $m[2];
		}
		$sub               = self::build_subdir( $year, $month );
		$uploads['subdir'] = $sub ? '/' . $sub : '';
		$uploads['path']   = $uploads['basedir'] . $uploads['subdir'];
		$uploads['url']    = $uploads['baseurl'] . $uploads['subdir'];
		return $uploads;
	}

	/* ------------------------------------------------------------------ */
	/* File names                                                          */
	/* ------------------------------------------------------------------ */

	/** Replaces non-Latin (e.g. Persian) or all file names before WP sanitises them. */
	public function rename_incoming( $file ) {
		$mode = WPMO_Settings::get( 'filename_mode' );
		if ( 'keep' === $mode || empty( $file['name'] ) ) {
			return $file;
		}
		$ext  = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		$base = pathinfo( $file['name'], PATHINFO_FILENAME );

		if ( 'random' === $mode ) {
			$base = current_time( 'Ymd' ) . '-' . strtolower( wp_generate_password( 10, false ) );
		} else { // ascii
			$ascii = function_exists( 'remove_accents' ) ? remove_accents( $base ) : $base;
			$ascii = preg_replace( '/[^A-Za-z0-9\-_]+/', '-', $ascii );
			$ascii = trim( preg_replace( '/-+/', '-', $ascii ), '-_' );
			// If little or nothing Latin survived, use a generated name.
			if ( strlen( $ascii ) < 3 ) {
				$ascii = 'img-' . current_time( 'Ymd' ) . '-' . strtolower( wp_generate_password( 6, false ) );
			}
			$base = strtolower( $ascii );
		}
		$file['name'] = $base . ( $ext ? '.' . $ext : '' );
		return $file;
	}

	/**
	 * Local files are deleted after upload, so WordPress can no longer see
	 * name clashes by itself. This checks the database (and optionally the
	 * server) and applies the chosen duplicate policy.
	 */
	public function unique_filename( $filename, $ext, $dir, $callback = null, $alt = array(), $number = '' ) {
		if ( $callback ) {
			return $filename;
		}
		$policy = WPMO_Settings::get( 'duplicate' );
		if ( 'overwrite' === $policy ) {
			return $filename;
		}
		$uploads = wp_get_upload_dir();
		$subdir  = trim( str_replace( wp_normalize_path( $uploads['basedir'] ), '', wp_normalize_path( $dir ) ), '/' );

		if ( ! $this->name_taken( $subdir, $filename, $dir ) ) {
			return $filename;
		}

		$info = pathinfo( $filename );
		$name = $info['filename'];
		$dext = isset( $info['extension'] ) ? '.' . $info['extension'] : '';

		if ( 'suffix' === $policy ) {
			do {
				$candidate = $name . '-' . strtolower( wp_generate_password( 6, false ) ) . $dext;
			} while ( $this->name_taken( $subdir, $candidate, $dir ) );
			return $candidate;
		}

		// "rename": same as WordPress: photo.jpg -> photo-1.jpg -> photo-2.jpg ...
		// If WordPress already added "-N" itself, continue counting from the plain name.
		$base = ( '' !== (string) $number && preg_match( '/-' . preg_quote( (string) $number, '/' ) . '$/', $name ) )
			? substr( $name, 0, -strlen( '-' . $number ) )
			: $name;
		$i    = 1;
		do {
			$candidate = $base . '-' . $i . $dext;
			$i++;
		} while ( $i < 10000 && $this->name_taken( $subdir, $candidate, $dir ) );
		return $candidate;
	}

	private function name_taken( $subdir, $filename, $dir ) {
		global $wpdb;
		if ( file_exists( trailingslashit( $dir ) . $filename ) ) {
			return true;
		}
		$rel = ltrim( $subdir . '/' . $filename, '/' );
		$hit = $wpdb->get_var( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s) LIMIT 1",
			$rel,
			preg_replace( '/(\.[^.]+)$/', '-scaled$1', $rel )
		) );
		if ( $hit ) {
			return true;
		}
		if ( WPMO_Settings::get( 'check_remote' ) ) {
			$t = WPMO_Transport::shared();
			if ( ! is_wp_error( $t ) && $t->exists( WPMO_Settings::remote_path( $rel ) ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Upload                                                              */
	/* ------------------------------------------------------------------ */

	public function should_offload( $attachment_id ) {
		if ( WPMO_Settings::get( 'only_images' ) && ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}
		return (bool) apply_filters( 'wpmo_should_offload', true, $attachment_id );
	}

	/** Runs once WordPress has made every image size for a new upload. */
	public function after_generate( $meta, $attachment_id ) {
		unset( $this->generating[ $attachment_id ] );
		if ( ! $this->should_offload( $attachment_id ) ) {
			return $meta;
		}
		if ( 'background' === WPMO_Settings::get( 'upload_mode' ) ) {
			self::mark_pending( $attachment_id, '' );
			WPMO_Bulk::kick();
			return $meta;
		}
		$res = $this->offload( $attachment_id, $meta );
		if ( is_wp_error( $res ) ) {
			self::mark_pending( $attachment_id, $res->get_error_message() );
			WPMO_Bulk::kick();
		}
		return $meta;
	}

	/** Catches new files on already-offloaded items (image editor, crops). */
	public function after_update( $meta, $attachment_id ) {
		if ( isset( $this->generating[ $attachment_id ] ) || ! get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			return $meta;
		}
		$res = $this->offload( $attachment_id, $meta, array( 'only_new' => true ) );
		if ( is_wp_error( $res ) ) {
			self::mark_pending( $attachment_id, $res->get_error_message() );
		}
		return $meta;
	}

	/**
	 * Every file (relative to uploads/) that belongs to an attachment.
	 */
	public static function files_of( $attachment_id, $meta = null ) {
		$main = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! $main ) {
			return array();
		}
		if ( null === $meta ) {
			$meta = wp_get_attachment_metadata( $attachment_id, true );
		}
		$dir   = dirname( $main );
		$dir   = ( '.' === $dir ) ? '' : $dir . '/';
		$files = array( $main );

		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['original_image'] ) ) {
				$files[] = $dir . $meta['original_image'];
			}
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$files[] = $dir . $size['file'];
					}
				}
			}
		}
		$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		if ( is_array( $backups ) ) {
			foreach ( $backups as $b ) {
				if ( ! empty( $b['file'] ) ) {
					$files[] = $dir . $b['file'];
				}
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Uploads all files of an attachment, then deletes local copies per settings.
	 *
	 * @param int        $attachment_id
	 * @param array|null $meta          Fresh metadata (during upload it is not saved yet).
	 * @param array      $args          'mark_only' => bool (files were copied by hand),
	 *                                  'verify'    => bool (with mark_only: check each URL),
	 *                                  'delete_local' => override setting.
	 * @return true|WP_Error
	 */
	public function offload( $attachment_id, $meta = null, $args = array() ) {
		$args = wp_parse_args( $args, array(
			'mark_only'    => false,
			'verify'       => false,
			'only_new'     => false,
			'delete_local' => WPMO_Settings::get( 'delete_local' ),
		) );

		$files = self::files_of( $attachment_id, $meta );
		if ( empty( $files ) ) {
			return new WP_Error( 'wpmo_no_file', __( 'Attachment has no file.', 'wp-media-offloader' ) );
		}

		$basedir = wp_get_upload_dir()['basedir'];
		$done    = (array) get_post_meta( $attachment_id, '_wpmo_files', true );
		$done    = array_filter( $done );

		if ( $args['mark_only'] ) {
			if ( $args['verify'] ) {
				foreach ( $files as $rel ) {
					$r = wp_remote_head( WPMO_Settings::public_url( $rel ), array( 'timeout' => 15, 'redirection' => 2 ) );
					if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
						return new WP_Error( 'wpmo_verify', sprintf( __( 'Not found on media server: %s', 'wp-media-offloader' ), WPMO_Settings::public_url( $rel ) ) );
					}
				}
			}
			$done = $files;
		} else {
			$todo = array();
			foreach ( $files as $rel ) {
				$on_server = in_array( $rel, $done, true );
				if ( $on_server && ( $args['only_new'] || ! file_exists( $basedir . '/' . $rel ) ) ) {
					continue; // Already uploaded earlier.
				}
				if ( ! file_exists( $basedir . '/' . $rel ) ) {
					return new WP_Error( 'wpmo_local_missing', sprintf( __( 'Local file missing and not on server: %s', 'wp-media-offloader' ), $rel ) );
				}
				$todo[] = $rel;
			}
			$t = empty( $todo ) ? null : WPMO_Transport::shared();
			if ( is_wp_error( $t ) ) {
				return $t;
			}
			foreach ( $todo as $rel ) {
				$local = $basedir . '/' . $rel;
				$res = $t->put( $local, WPMO_Settings::remote_path( $rel ) );
				if ( is_wp_error( $res ) ) {
					WPMO_Transport::reset_shared(); // Connection may be broken; reconnect next time.
					update_post_meta( $attachment_id, '_wpmo_files', array_values( array_unique( $done ) ) );
					return $res;
				}
				$done[] = $rel;
			}
		}

		update_post_meta( $attachment_id, '_wpmo_files', array_values( array_unique( $done ) ) );
		update_post_meta( $attachment_id, '_wpmo_offloaded', 1 );
		update_post_meta( $attachment_id, '_wpmo_status', 'done' );
		delete_post_meta( $attachment_id, '_wpmo_error' );
		delete_post_meta( $attachment_id, '_wpmo_attempts' );

		if ( 'none' !== $args['delete_local'] ) {
			self::delete_local( $attachment_id, $args['delete_local'], $files );
		}
		do_action( 'wpmo_offloaded', $attachment_id, $files );
		return true;
	}

	/**
	 * Removes local copies. $mode 'sizes' keeps the main file and the original.
	 */
	public static function delete_local( $attachment_id, $mode = 'all', $files = null ) {
		if ( ! get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			return 0;
		}
		$files   = null === $files ? self::files_of( $attachment_id ) : $files;
		$basedir = wp_get_upload_dir()['basedir'];
		$keep    = array();
		if ( 'sizes' === $mode ) {
			$main   = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$keep[] = $main;
			$meta   = wp_get_attachment_metadata( $attachment_id, true );
			if ( ! empty( $meta['original_image'] ) ) {
				$d      = dirname( $main );
				$keep[] = ( '.' === $d ? '' : $d . '/' ) . $meta['original_image'];
			}
		}
		$count = 0;
		foreach ( $files as $rel ) {
			if ( in_array( $rel, $keep, true ) ) {
				continue;
			}
			$path = $basedir . '/' . $rel;
			if ( file_exists( $path ) && @unlink( $path ) ) {
				$count++;
			}
		}
		return $count;
	}

	public static function mark_pending( $attachment_id, $error ) {
		$attempts = (int) get_post_meta( $attachment_id, '_wpmo_attempts', true );
		if ( '' !== $error ) {
			$attempts++;
			update_post_meta( $attachment_id, '_wpmo_attempts', $attempts );
			update_post_meta( $attachment_id, '_wpmo_error', $error );
		}
		// After 5 failed tries stop retrying automatically.
		update_post_meta( $attachment_id, '_wpmo_status', $attempts >= 5 ? 'failed' : 'pending' );
	}

	/* ------------------------------------------------------------------ */
	/* Deleting                                                            */
	/* ------------------------------------------------------------------ */

	public function delete_remote( $attachment_id ) {
		if ( ! get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			return;
		}
		if ( ! apply_filters( 'wpmo_delete_remote', true, $attachment_id ) ) {
			return;
		}
		$files = array_unique( array_merge(
			(array) get_post_meta( $attachment_id, '_wpmo_files', true ),
			self::files_of( $attachment_id )
		) );
		$t = WPMO_Transport::shared();
		if ( is_wp_error( $t ) ) {
			error_log( '[WP Media Offloader] Could not delete remote files for #' . $attachment_id . ': ' . $t->get_error_message() );
			return;
		}
		foreach ( array_filter( $files ) as $rel ) {
			$t->delete( WPMO_Settings::remote_path( $rel ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Getting files back for the image editor / thumbnail regeneration    */
	/* ------------------------------------------------------------------ */

	public function ensure_local_for_edit( $path, $attachment_id ) {
		if ( $path && ! wp_http_validate_url( $path ) && ! file_exists( $path ) ) {
			$this->fetch_back( $attachment_id, $path );
		}
		return $path;
	}

	public function ensure_local_original( $path, $attachment_id ) {
		if ( $path && ! file_exists( $path ) ) {
			$this->fetch_back( $attachment_id, $path );
		}
		return $path;
	}

	/** Downloads a missing local file of an offloaded attachment from the media URL. */
	public function fetch_back( $attachment_id, $local_path ) {
		if ( ! get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			return false;
		}
		$basedir = wp_normalize_path( wp_get_upload_dir()['basedir'] );
		$local   = wp_normalize_path( $local_path );
		if ( 0 !== strpos( $local, $basedir ) ) {
			return false;
		}
		$rel = ltrim( substr( $local, strlen( $basedir ) ), '/' );
		wp_mkdir_p( dirname( $local ) );
		$r = wp_remote_get( WPMO_Settings::public_url( $rel ), array(
			'timeout'  => 60,
			'stream'   => true,
			'filename' => $local,
		) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			@unlink( $local );
			return false;
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* URL rewriting                                                       */
	/* ------------------------------------------------------------------ */

	private function local_base_urls() {
		static $bases = null;
		if ( null === $bases ) {
			$uploads = wp_get_upload_dir();
			$path    = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ); // e.g. /wp-content/uploads
			$bases   = array( $uploads['baseurl'] );
			foreach ( WPMO_Settings::site_urls() as $site ) {
				$bases[] = $site . $path;
			}
			$bases = array_values( array_unique( $bases ) );
			// Longest first so the most specific match wins.
			usort( $bases, function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			} );
		}
		return $bases;
	}

	private function swap_base( $url ) {
		foreach ( $this->local_base_urls() as $base ) {
			foreach ( array( $base, set_url_scheme( $base, 'http' ), set_url_scheme( $base, 'https' ) ) as $b ) {
				if ( 0 === strpos( $url, $b . '/' ) ) {
					return WPMO_Settings::media_url() . substr( $url, strlen( $b ) );
				}
			}
		}
		return $url;
	}

	public function filter_attachment_url( $url, $attachment_id ) {
		if ( get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			return $this->swap_base( $url );
		}
		return $url;
	}

	public function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		if ( is_array( $sources ) && get_post_meta( $attachment_id, '_wpmo_offloaded', true ) ) {
			foreach ( $sources as $w => $src ) {
				$sources[ $w ]['url'] = $this->swap_base( $src['url'] );
			}
		}
		return $sources;
	}

	/** Replaces every uploads URL in content. Only enable after a full migration. */
	public function filter_content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'uploads' ) ) {
			return $content;
		}
		$media = WPMO_Settings::media_url();
		foreach ( $this->local_base_urls() as $base ) {
			$host_path = preg_replace( '#^https?:#', '', $base ); // //example.com/wp-content/uploads
			$content   = preg_replace( '#(?:https?:)?' . preg_quote( $host_path, '#' ) . '/#', $media . '/', $content );
		}
		return $content;
	}
}
