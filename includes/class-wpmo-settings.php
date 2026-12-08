<?php
/**
 * Settings storage and helpers.
 *
 * Every value can be overridden from wp-config.php with a constant named
 * WPMO_<UPPERCASE_KEY>, e.g. define( 'WPMO_PASSWORD', '...' );
 * Defining the password there keeps it out of the database.
 */

defined( 'ABSPATH' ) || exit;

class WPMO_Settings {

	const OPTION = 'wpmo_settings';

	public static function defaults() {
		return array(
			// Connection.
			'protocol'        => 'ftp',  // ftp | ftps | sftp
			'host'            => '',
			'port'            => 21,
			'username'        => '',
			'password'        => '',
			'passive'         => 1,
			'ignore_pasv_ip'  => 1,      // Use control-connection IP for passive data (fixes NAT problems).
			'timeout'         => 30,
			'remote_root'     => '',     // Folder the media domain serves. Relative (no leading "/") = inside the folder you land in after login.

			// Domains.
			'media_url'       => '',     // e.g. https://media.example.com
			'site_urls'       => '',     // One per line; defaults to home URL. Used for content URL rewriting.

			// Routing / file names.
			'path_pattern'    => '{year}/{month}', // Tokens: {year} {month} {day}. Empty = flat.
			'path_prefix'     => '',     // Optional fixed folder in front, e.g. "previews".
			'duplicate'       => 'rename', // rename | suffix | overwrite
			'check_remote'    => 1,      // Also ask the server whether a file already exists.
			'filename_mode'   => 'ascii',  // keep | ascii | random

			// Behaviour.
			'enabled'         => 0,      // Offload new uploads automatically.
			'upload_mode'     => 'sync', // sync | background
			'only_images'     => 0,
			'delete_local'    => 'all',  // none | sizes | all
			'rewrite_urls'    => 1,      // Rewrite attachment URLs of offloaded files.
			'rewrite_content' => 0,      // Rewrite every uploads URL in post content (after full migration).

			// Image sizes.
			'sizes_limit'     => 0,      // 0 = generate all registered sizes; 1 = only the checked ones.
			'sizes'           => array(),
			'big_threshold'   => 2560,   // WP big-image threshold; 0 disables "-scaled" copies.
		);
	}

	/** @var array|null */
	private static $cache = null;

	public static function all() {
		if ( null === self::$cache ) {
			$saved = get_option( self::OPTION, array() );
			$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
			foreach ( array_keys( $cache ) as $key ) {
				$const = 'WPMO_' . strtoupper( $key );
				if ( defined( $const ) ) {
					$cache[ $key ] = constant( $const );
				}
			}
			self::$cache = $cache;
		}
		return self::$cache;
	}

	/**
	 * Uses unsaved values from the settings form for this request only
	 * (connection test and folder browser). Constants still win.
	 */
	public static function override( array $values ) {
		$all     = self::all();
		$allowed = array( 'protocol', 'host', 'port', 'username', 'password', 'passive', 'ignore_pasv_ip', 'timeout', 'remote_root', 'media_url' );
		$clean   = self::sanitize( wp_parse_args( $values, $all ) );
		foreach ( $allowed as $key ) {
			if ( ! self::is_constant( $key ) && isset( $clean[ $key ] ) ) {
				$all[ $key ] = $clean[ $key ];
			}
		}
		self::$cache = $all;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function is_constant( $key ) {
		return defined( 'WPMO_' . strtoupper( $key ) );
	}

	/** True when the plugin has enough information to talk to the server. */
	public static function is_configured() {
		return '' !== (string) self::get( 'host' )
			&& '' !== (string) self::get( 'media_url' )
			&& '' !== (string) self::get( 'username' )
			&& '' !== (string) self::get( 'remote_root' );
	}

	public static function media_url() {
		return untrailingslashit( (string) self::get( 'media_url' ) );
	}

	/**
	 * The remote folder as entered:
	 *  - "public_html/library"  relative: inside the folder the FTP/SFTP login lands in
	 *  - "/home/user/media"     absolute path on the server
	 *  - "/"                    the login folder itself when the account is locked to it
	 */
	public static function remote_root() {
		$raw  = trim( (string) self::get( 'remote_root' ) );
		$abs  = 0 === strpos( $raw, '/' );
		$path = trim( $raw, '/' );
		return $abs ? '/' . $path : $path;
	}

	/** Remote path (absolute, or relative to the login folder) for a path relative to uploads/. */
	public static function remote_path( $rel ) {
		$root = self::remote_root();
		$rel  = ltrim( $rel, '/' );
		if ( '' === $root ) {
			return $rel;
		}
		return ( '/' === $root ? '' : $root ) . '/' . $rel;
	}

	/** Public URL for a path relative to the uploads folder. */
	public static function public_url( $rel ) {
		$parts = array_map( 'rawurlencode', explode( '/', ltrim( $rel, '/' ) ) );
		return self::media_url() . '/' . implode( '/', $parts );
	}

	/** Site base URLs (old media URLs to replace), normalised, without trailing slash. */
	public static function site_urls() {
		$list = preg_split( '/[\r\n]+/', (string) self::get( 'site_urls' ) );
		$list = array_filter( array_map( 'trim', $list ) );
		if ( empty( $list ) ) {
			$list = array( home_url() );
		}
		return array_values( array_unique( array_map( 'untrailingslashit', $list ) ) );
	}

	public static function sanitize( $input ) {
		$d   = self::defaults();
		$old = get_option( self::OPTION, array() );
		$out = array();

		$out['protocol']       = in_array( $input['protocol'] ?? '', array( 'ftp', 'ftps', 'sftp' ), true ) ? $input['protocol'] : $d['protocol'];
		$out['host']           = sanitize_text_field( preg_replace( '#^[a-z]+://#i', '', trim( $input['host'] ?? '' ) ) );
		$out['port']           = absint( $input['port'] ?? 0 ) ?: ( 'sftp' === $out['protocol'] ? 22 : 21 );
		$out['username']       = sanitize_text_field( $input['username'] ?? '' );
		// Empty password field = keep the saved one.
		$pw                    = isset( $input['password'] ) ? (string) $input['password'] : '';
		$out['password']       = '' !== $pw ? $pw : ( $old['password'] ?? '' );
		if ( ! empty( $input['clear_password'] ) ) {
			$out['password'] = '';
		}
		$out['passive']        = empty( $input['passive'] ) ? 0 : 1;
		$out['ignore_pasv_ip'] = empty( $input['ignore_pasv_ip'] ) ? 0 : 1;
		$out['timeout']        = max( 5, min( 300, absint( $input['timeout'] ?? 30 ) ) );
		$root                  = trim( str_replace( '\\', '/', sanitize_text_field( $input['remote_root'] ?? '' ) ) );
		$root                  = str_replace( '..', '', preg_replace( '#/+#', '/', $root ) );
		$out['remote_root']    = ( 0 === strpos( $root, '/' ) ? '/' : '' ) . trim( $root, '/ ' );

		$out['media_url']      = esc_url_raw( untrailingslashit( trim( $input['media_url'] ?? '' ) ) );
		$urls                  = preg_split( '/[\r\n]+/', (string) ( $input['site_urls'] ?? '' ) );
		$out['site_urls']      = implode( "\n", array_filter( array_map( function ( $u ) {
			return esc_url_raw( untrailingslashit( trim( $u ) ) );
		}, $urls ) ) );

		$pattern               = trim( (string) ( $input['path_pattern'] ?? '' ) );
		if ( 'custom' === $pattern ) {
			$pattern = trim( (string) ( $input['path_pattern_custom'] ?? '' ) );
		}
		$out['path_pattern']   = self::clean_path( $pattern, true );
		$out['path_prefix']    = self::clean_path( $input['path_prefix'] ?? '', false );
		$out['duplicate']      = in_array( $input['duplicate'] ?? '', array( 'rename', 'suffix', 'overwrite' ), true ) ? $input['duplicate'] : $d['duplicate'];
		$out['check_remote']   = empty( $input['check_remote'] ) ? 0 : 1;
		$out['filename_mode']  = in_array( $input['filename_mode'] ?? '', array( 'keep', 'ascii', 'random' ), true ) ? $input['filename_mode'] : $d['filename_mode'];

		$out['enabled']        = empty( $input['enabled'] ) ? 0 : 1;
		$out['upload_mode']    = in_array( $input['upload_mode'] ?? '', array( 'sync', 'background' ), true ) ? $input['upload_mode'] : $d['upload_mode'];
		$out['only_images']    = empty( $input['only_images'] ) ? 0 : 1;
		$out['delete_local']   = in_array( $input['delete_local'] ?? '', array( 'none', 'sizes', 'all' ), true ) ? $input['delete_local'] : $d['delete_local'];
		$out['rewrite_urls']   = empty( $input['rewrite_urls'] ) ? 0 : 1;
		$out['rewrite_content'] = empty( $input['rewrite_content'] ) ? 0 : 1;

		$out['sizes_limit']    = empty( $input['sizes_limit'] ) ? 0 : 1;
		$out['sizes']          = array_values( array_map( 'sanitize_key', (array) ( $input['sizes'] ?? array() ) ) );
		$out['big_threshold']  = absint( $input['big_threshold'] ?? 0 );

		return $out;
	}

	/** Keeps letters, digits, - _ . / and {tokens}; removes "..". */
	private static function clean_path( $path, $allow_tokens ) {
		$path = str_replace( '\\', '/', (string) $path );
		$re   = $allow_tokens ? '#[^A-Za-z0-9_\-./{}]#' : '#[^A-Za-z0-9_\-./]#';
		$path = preg_replace( $re, '', $path );
		$path = preg_replace( '#/+#', '/', $path );
		$path = str_replace( '..', '', $path );
		return trim( $path, '/' );
	}
}
