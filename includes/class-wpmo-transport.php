<?php
/**
 * File transport to the storage server: FTP, FTPS (explicit TLS) or SFTP.
 *
 * Paths without a leading "/" are resolved inside the folder the account lands
 * in after login (e.g. "public_html/library"), so the plugin never has to write
 * in, or even know, the server's real root.
 *
 * SFTP needs the PHP "ssh2" extension or phpseclib v3 loaded by another
 * plugin/composer. FTP/FTPS need the standard PHP "ftp" extension.
 */

defined( 'ABSPATH' ) || exit;

abstract class WPMO_Transport {

	/** @var WPMO_Transport|null */
	private static $shared = null;

	/** Folder the login lands in (absolute, as the server reports it). */
	protected $home = '/';

	/** Directories already known to exist on the server in this request. */
	protected $known_dirs = array();

	/** @return true|WP_Error */
	abstract public function connect();

	/** @return true|WP_Error */
	abstract protected function raw_put( $local, $remote );

	/** @return true|WP_Error */
	abstract protected function raw_get( $remote, $local );

	/** @return bool */
	abstract protected function raw_delete( $remote );

	/** @return bool */
	abstract protected function raw_exists( $remote );

	/** @return bool */
	abstract protected function raw_mkdir( $dir );

	/** @return bool */
	abstract protected function raw_is_dir( $dir );

	/** @return bool */
	abstract protected function raw_rename( $from, $to );

	/** @return string[]|false Sub-folder names. */
	abstract protected function raw_list_dirs( $dir );

	abstract public function close();

	/**
	 * Returns the request-wide connection, connecting on first use.
	 *
	 * @return WPMO_Transport|WP_Error
	 */
	public static function shared() {
		if ( self::$shared instanceof WPMO_Transport ) {
			return self::$shared;
		}
		$t = self::create();
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$ok = $t->connect();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		self::$shared = $t;
		add_action( 'shutdown', array( __CLASS__, 'close_shared' ) );
		return $t;
	}

	public static function close_shared() {
		if ( self::$shared ) {
			self::$shared->close();
			self::$shared = null;
		}
	}

	/** Drops a broken connection so the next call reconnects. */
	public static function reset_shared() {
		self::close_shared();
	}

	/**
	 * @param bool $need_root When false, only the login details must be set (used by the folder browser).
	 * @return WPMO_Transport|WP_Error
	 */
	public static function create( $need_root = true ) {
		$ready = $need_root
			? WPMO_Settings::is_configured()
			: ( '' !== (string) WPMO_Settings::get( 'host' ) && '' !== (string) WPMO_Settings::get( 'username' ) );
		if ( ! $ready ) {
			return new WP_Error( 'wpmo_not_configured', __( 'The media server connection is not configured yet (host, username, remote folder and media URL are required).', 'wp-media-offloader' ) );
		}
		$protocol = WPMO_Settings::get( 'protocol' );
		if ( 'sftp' === $protocol ) {
			return new WPMO_Transport_SFTP();
		}
		if ( ! function_exists( 'ftp_connect' ) ) {
			return new WP_Error( 'wpmo_no_ftp', __( 'The PHP "ftp" extension is not installed on this server. Ask your host to enable it.', 'wp-media-offloader' ) );
		}
		if ( 'ftps' === $protocol && ! function_exists( 'ftp_ssl_connect' ) ) {
			return new WP_Error( 'wpmo_no_ftps', __( 'This PHP build has no FTPS support. Use plain FTP or SFTP.', 'wp-media-offloader' ) );
		}
		return new WPMO_Transport_FTP( 'ftps' === $protocol );
	}

	/** Folder the login lands in. */
	public function home() {
		return $this->home;
	}

	/** Turns a relative path into an absolute one inside the login folder. */
	public function abs( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			return $this->home;
		}
		if ( '/' === $path[0] ) {
			return $path;
		}
		return rtrim( $this->home, '/' ) . '/' . $path;
	}

	public function get( $remote, $local ) {
		return $this->raw_get( $this->abs( $remote ), $local );
	}

	public function delete( $remote ) {
		return $this->raw_delete( $this->abs( $remote ) );
	}

	public function exists( $remote ) {
		return $this->raw_exists( $this->abs( $remote ) );
	}

	public function is_dir( $dir ) {
		return $this->raw_is_dir( $this->abs( $dir ) );
	}

	/** @return string[]|false */
	public function list_dirs( $dir ) {
		$list = $this->raw_list_dirs( $this->abs( $dir ) );
		if ( ! is_array( $list ) ) {
			return false;
		}
		$list = array_values( array_filter( array_unique( $list ), function ( $n ) {
			return '' !== $n && '.' !== $n && '..' !== $n;
		} ) );
		natcasesort( $list );
		return array_values( $list );
	}

	/**
	 * Creates a directory and its missing parents. Parents that already exist
	 * (e.g. the login folder or public_html) are only checked, never written.
	 */
	public function mkdir_p( $dir ) {
		$dir = rtrim( $this->abs( $dir ), '/' );
		if ( '' === $dir || isset( $this->known_dirs[ $dir ] ) ) {
			return true;
		}
		if ( $this->raw_is_dir( $dir ) ) {
			$this->known_dirs[ $dir ] = true;
			return true;
		}
		// Walk up to the deepest existing parent, then create downwards.
		$missing = array();
		$cur     = $dir;
		while ( '' !== $cur && '/' !== $cur && ! isset( $this->known_dirs[ $cur ] ) && ! $this->raw_is_dir( $cur ) ) {
			array_unshift( $missing, $cur );
			$cur = rtrim( dirname( $cur ), '/' );
			if ( '.' === $cur ) {
				break;
			}
		}
		foreach ( $missing as $m ) {
			if ( ! $this->raw_mkdir( $m ) && ! $this->raw_is_dir( $m ) ) {
				return false;
			}
			$this->known_dirs[ $m ] = true;
		}
		$this->known_dirs[ $dir ] = true;
		return true;
	}

	/**
	 * Uploads a file: to a temporary name first, then renamed into place, so a
	 * visitor never gets a half-written image.
	 *
	 * @return true|WP_Error
	 */
	public function put( $local, $remote ) {
		$remote = $this->abs( $remote );
		if ( ! is_readable( $local ) ) {
			/* translators: %s: file path */
			return new WP_Error( 'wpmo_local_missing', sprintf( __( 'Local file not found: %s', 'wp-media-offloader' ), $local ) );
		}
		if ( ! $this->mkdir_p( dirname( $remote ) ) ) {
			/* translators: %s: folder path */
			return new WP_Error( 'wpmo_mkdir', sprintf( __( 'Could not create folder on the media server: %s', 'wp-media-offloader' ), dirname( $remote ) ) );
		}
		$tmp = $remote . '.wpmo-part';
		$res = $this->raw_put( $local, $tmp );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $this->raw_exists( $remote ) ) {
			$this->raw_delete( $remote ); // Some servers refuse to rename over an existing file.
		}
		if ( ! $this->raw_rename( $tmp, $remote ) ) {
			$this->raw_delete( $tmp );
			return $this->raw_put( $local, $remote ); // Fall back to a direct upload.
		}
		return true;
	}
}

class WPMO_Transport_FTP extends WPMO_Transport {

	private $ssl;
	private $conn = null;

	public function __construct( $ssl ) {
		$this->ssl = (bool) $ssl;
	}

	public function connect() {
		$host    = WPMO_Settings::get( 'host' );
		$port    = (int) WPMO_Settings::get( 'port' ) ?: 21;
		$timeout = (int) WPMO_Settings::get( 'timeout' );

		$conn = $this->ssl ? @ftp_ssl_connect( $host, $port, $timeout ) : @ftp_connect( $host, $port, $timeout );
		if ( ! $conn ) {
			/* translators: 1: host 2: port */
			return new WP_Error( 'wpmo_connect', sprintf( __( 'Could not connect to %1$s:%2$d.', 'wp-media-offloader' ), $host, $port ) );
		}
		if ( ! @ftp_login( $conn, WPMO_Settings::get( 'username' ), WPMO_Settings::get( 'password' ) ) ) {
			@ftp_close( $conn );
			return new WP_Error( 'wpmo_login', __( 'Login failed. Check the username and password.', 'wp-media-offloader' ) );
		}
		if ( WPMO_Settings::get( 'ignore_pasv_ip' ) && defined( 'FTP_USEPASVADDRESS' ) ) {
			@ftp_set_option( $conn, FTP_USEPASVADDRESS, false );
		}
		@ftp_pasv( $conn, (bool) WPMO_Settings::get( 'passive' ) );
		$this->conn = $conn;
		$pwd        = @ftp_pwd( $conn );
		$this->home = $pwd ? $pwd : '/';
		return true;
	}

	protected function raw_put( $local, $remote ) {
		if ( @ftp_put( $this->conn, $remote, $local, FTP_BINARY ) ) {
			return true;
		}
		$err = error_get_last();
		/* translators: 1: remote path 2: error */
		return new WP_Error( 'wpmo_put', sprintf( __( 'Upload failed: %1$s (%2$s)', 'wp-media-offloader' ), $remote, $err['message'] ?? '?' ) );
	}

	protected function raw_get( $remote, $local ) {
		wp_mkdir_p( dirname( $local ) );
		if ( @ftp_get( $this->conn, $local, $remote, FTP_BINARY ) ) {
			return true;
		}
		/* translators: %s: remote path */
		return new WP_Error( 'wpmo_get', sprintf( __( 'Download failed: %s', 'wp-media-offloader' ), $remote ) );
	}

	protected function raw_delete( $remote ) {
		return (bool) @ftp_delete( $this->conn, $remote );
	}

	protected function raw_exists( $remote ) {
		$size = @ftp_size( $this->conn, $remote );
		if ( $size >= 0 ) {
			return true;
		}
		// Some servers don't support SIZE; fall back to a listing of the folder.
		$list = @ftp_nlist( $this->conn, dirname( $remote ) );
		if ( is_array( $list ) ) {
			$base = basename( $remote );
			foreach ( $list as $item ) {
				if ( basename( $item ) === $base ) {
					return true;
				}
			}
		}
		return false;
	}

	protected function raw_mkdir( $dir ) {
		return false !== @ftp_mkdir( $this->conn, $dir );
	}

	protected function raw_is_dir( $dir ) {
		$cwd = @ftp_pwd( $this->conn );
		if ( @ftp_chdir( $this->conn, $dir ) ) {
			@ftp_chdir( $this->conn, $cwd ? $cwd : $this->home );
			return true;
		}
		return false;
	}

	protected function raw_rename( $from, $to ) {
		return (bool) @ftp_rename( $this->conn, $from, $to );
	}

	protected function raw_list_dirs( $dir ) {
		if ( function_exists( 'ftp_mlsd' ) ) {
			$items = @ftp_mlsd( $this->conn, $dir );
			if ( is_array( $items ) ) {
				$out = array();
				foreach ( $items as $i ) {
					if ( isset( $i['type'] ) && 'dir' === $i['type'] ) {
						$out[] = $i['name'];
					}
				}
				return $out;
			}
		}
		// Fallback 1: parse a Unix-style "ls -l" listing.
		$raw = @ftp_rawlist( $this->conn, $dir );
		if ( is_array( $raw ) && ! empty( $raw ) ) {
			$out = array();
			foreach ( $raw as $line ) {
				if ( isset( $line[0] ) && 'd' === $line[0] ) {
					$parts = preg_split( '/\s+/', $line, 9 );
					if ( isset( $parts[8] ) ) {
						$out[] = $parts[8];
					}
				}
			}
			return $out;
		}
		// Fallback 2: plain name list, then test each name (slower, works on picky servers).
		$names = @ftp_nlist( $this->conn, $dir );
		if ( ! is_array( $names ) ) {
			// Some servers only list the current folder.
			$cwd = @ftp_pwd( $this->conn );
			if ( @ftp_chdir( $this->conn, $dir ) ) {
				$names = @ftp_nlist( $this->conn, '.' );
				@ftp_chdir( $this->conn, $cwd ? $cwd : $this->home );
			}
		}
		if ( ! is_array( $names ) ) {
			return is_array( $raw ) ? array() : false; // Empty rawlist = empty folder.
		}
		$out = array();
		foreach ( array_slice( $names, 0, 500 ) as $n ) {
			$name = basename( $n );
			if ( '' !== $name && '.' !== $name && '..' !== $name && $this->raw_is_dir( rtrim( $dir, '/' ) . '/' . $name ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	public function close() {
		if ( $this->conn ) {
			@ftp_close( $this->conn );
			$this->conn = null;
		}
	}
}

class WPMO_Transport_SFTP extends WPMO_Transport {

	/** @var \phpseclib3\Net\SFTP|null */
	private $lib = null;
	private $ssh = null;
	private $sftp = null;

	public function connect() {
		$host = WPMO_Settings::get( 'host' );
		$port = (int) WPMO_Settings::get( 'port' ) ?: 22;
		$user = WPMO_Settings::get( 'username' );
		$pass = WPMO_Settings::get( 'password' );

		if ( class_exists( '\phpseclib3\Net\SFTP' ) ) {
			$sftp = new \phpseclib3\Net\SFTP( $host, $port, (int) WPMO_Settings::get( 'timeout' ) );
			if ( ! $sftp->login( $user, $pass ) ) {
				return new WP_Error( 'wpmo_login', __( 'Login failed. Check the username and password.', 'wp-media-offloader' ) );
			}
			$this->lib  = $sftp;
			$pwd        = $sftp->pwd();
			$this->home = $pwd ? $pwd : '/';
			return true;
		}

		if ( ! function_exists( 'ssh2_connect' ) ) {
			return new WP_Error( 'wpmo_no_sftp', __( 'SFTP needs the PHP "ssh2" extension or phpseclib v3. Neither is available; use FTPS instead.', 'wp-media-offloader' ) );
		}
		$ssh = @ssh2_connect( $host, $port );
		if ( ! $ssh ) {
			/* translators: 1: host 2: port */
			return new WP_Error( 'wpmo_connect', sprintf( __( 'Could not connect to %1$s:%2$d.', 'wp-media-offloader' ), $host, $port ) );
		}
		if ( ! @ssh2_auth_password( $ssh, $user, $pass ) ) {
			return new WP_Error( 'wpmo_login', __( 'Login failed. Check the username and password.', 'wp-media-offloader' ) );
		}
		$this->ssh  = $ssh;
		$this->sftp = @ssh2_sftp( $ssh );
		if ( ! $this->sftp ) {
			return new WP_Error( 'wpmo_sftp', __( 'Could not start the SFTP subsystem.', 'wp-media-offloader' ) );
		}
		$pwd        = @ssh2_sftp_realpath( $this->sftp, '.' );
		$this->home = $pwd ? $pwd : '/';
		return true;
	}

	private function url( $path ) {
		return 'ssh2.sftp://' . intval( $this->sftp ) . $path;
	}

	protected function raw_put( $local, $remote ) {
		$ok = $this->lib
			? $this->lib->put( $remote, $local, \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE )
			: @copy( $local, $this->url( $remote ) );
		/* translators: 1: remote path 2: error */
		return $ok ? true : new WP_Error( 'wpmo_put', sprintf( __( 'Upload failed: %1$s (%2$s)', 'wp-media-offloader' ), $remote, 'SFTP' ) );
	}

	protected function raw_get( $remote, $local ) {
		wp_mkdir_p( dirname( $local ) );
		$ok = $this->lib ? $this->lib->get( $remote, $local ) : @copy( $this->url( $remote ), $local );
		/* translators: %s: remote path */
		return $ok ? true : new WP_Error( 'wpmo_get', sprintf( __( 'Download failed: %s', 'wp-media-offloader' ), $remote ) );
	}

	protected function raw_delete( $remote ) {
		return $this->lib ? (bool) $this->lib->delete( $remote, false ) : (bool) @ssh2_sftp_unlink( $this->sftp, $remote );
	}

	protected function raw_exists( $remote ) {
		return $this->lib ? $this->lib->file_exists( $remote ) : file_exists( $this->url( $remote ) );
	}

	protected function raw_mkdir( $dir ) {
		return $this->lib ? (bool) $this->lib->mkdir( $dir ) : (bool) @ssh2_sftp_mkdir( $this->sftp, $dir, 0755 );
	}

	protected function raw_is_dir( $dir ) {
		return $this->lib ? $this->lib->is_dir( $dir ) : is_dir( $this->url( $dir ) );
	}

	protected function raw_rename( $from, $to ) {
		return $this->lib ? (bool) $this->lib->rename( $from, $to ) : (bool) @ssh2_sftp_rename( $this->sftp, $from, $to );
	}

	protected function raw_list_dirs( $dir ) {
		$out = array();
		if ( $this->lib ) {
			$list = $this->lib->rawlist( $dir );
			if ( ! is_array( $list ) ) {
				return false;
			}
			foreach ( $list as $name => $attr ) {
				if ( isset( $attr['type'] ) && 2 === (int) $attr['type'] ) { // NET_SFTP_TYPE_DIRECTORY
					$out[] = (string) $name;
				}
			}
			return $out;
		}
		$names = @scandir( $this->url( $dir ) );
		if ( ! is_array( $names ) ) {
			return false;
		}
		foreach ( $names as $n ) {
			if ( is_dir( $this->url( rtrim( $dir, '/' ) . '/' . $n ) ) ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	public function close() {
		if ( $this->lib ) {
			$this->lib->disconnect();
			$this->lib = null;
		}
		if ( $this->ssh && function_exists( 'ssh2_disconnect' ) ) {
			@ssh2_disconnect( $this->ssh );
		}
		$this->ssh  = null;
		$this->sftp = null;
	}
}
