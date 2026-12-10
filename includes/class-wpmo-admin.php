<?php
/**
 * Settings page (Settings → Media Offloader): settings, migration tools,
 * GitHub updates, connection test, folder browser, .htaccess helper and a
 * status column in the Media Library list view.
 */

defined( 'ABSPATH' ) || exit;

class WPMO_Admin {

	/** @var WPMO_Admin */
	private static $instance;

	const SLUG = 'wp-media-offloader';

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_init', array( $this, 'save_updates' ) );
		add_action( 'admin_post_wpmo_check_updates', array( $this, 'check_updates' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_wpmo_test', array( $this, 'ajax_test' ) );
		add_action( 'wp_ajax_wpmo_browse', array( $this, 'ajax_browse' ) );
		add_action( 'wp_ajax_wpmo_htaccess', array( $this, 'ajax_htaccess' ) );
		add_filter( 'manage_media_columns', array( $this, 'media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'media_column_value' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( WPMO_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	public static function page_url( $tab = '', $args = array() ) {
		$args = array_merge( array( 'page' => self::SLUG ), $tab ? array( 'tab' => $tab ) : array(), $args );
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
	}

	public function menu() {
		add_options_page(
			__( 'Media Offloader', 'wp-media-offloader' ),
			__( 'Media Offloader', 'wp-media-offloader' ),
			'manage_options',
			self::SLUG,
			array( $this, 'page' )
		);
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'wp-media-offloader' ) . '</a>' );
		return $links;
	}

	public function register() {
		register_setting( 'wpmo', WPMO_Settings::OPTION, array(
			'sanitize_callback' => array( 'WPMO_Settings', 'sanitize' ),
		) );
	}

	public function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wpmo-admin', WPMO_PLUGIN_URL . 'assets/admin.css', array(), wpmo_version() );
		wp_enqueue_script( 'wpmo-admin', WPMO_PLUGIN_URL . 'assets/admin.js', array( 'jquery' ), wpmo_version(), true );
		wp_localize_script( 'wpmo-admin', 'WPMO', array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'testNonce' => wp_create_nonce( 'wpmo_test' ),
			'bulkNonce' => wp_create_nonce( 'wpmo_bulk' ),
			'i18n'      => array(
				'confirmDelete'  => __( 'Delete LOCAL copies of all offloaded files? Make sure the media domain shows them correctly first. Files on the media server are not touched.', 'wp-media-offloader' ),
				'confirmMark'    => __( 'Mark attachments as already on the media server, without uploading? Use this only if you copied the uploads folder to the server yourself.', 'wp-media-offloader' ),
				'unexpected'     => __( 'Unexpected response from the server.', 'wp-media-offloader' ),
				/* translators: %s: HTTP status code */
				'requestFailed'  => __( 'Request failed: HTTP %s', 'wp-media-offloader' ),
				'working'        => __( 'Working…', 'wp-media-offloader' ),
				'loginFolder'    => __( 'Login folder', 'wp-media-offloader' ),
				'up'             => __( 'Up one level', 'wp-media-offloader' ),
				'useFolder'      => __( 'Use this folder', 'wp-media-offloader' ),
				'noSubfolders'   => __( 'No subfolders.', 'wp-media-offloader' ),
				'close'          => __( 'Close', 'wp-media-offloader' ),
				'newFolder'      => __( 'New subfolder name', 'wp-media-offloader' ),
				'useNew'         => __( 'Use as new folder', 'wp-media-offloader' ),
				/* translators: 1: total 2: offloaded 3: remaining 4: pending 5: failed */
				'stats'          => __( 'Total: %1$s · On media server: %2$s · Not yet: %3$s · Waiting for retry: %4$s · Failed: %5$s', 'wp-media-offloader' ),
				/* translators: 1: processed 2: total 3: percent */
				'progress'       => __( '%1$s / ~%2$s (%3$s%%)', 'wp-media-offloader' ),
				/* translators: 1: status word 2: processed 3: OK 4: errors */
				'summary'        => __( '%1$s — processed %2$s, OK %3$s, errors %4$s.', 'wp-media-offloader' ),
				'finished'       => __( 'Finished', 'wp-media-offloader' ),
				'stopped'        => __( 'Stopped', 'wp-media-offloader' ),
				'serverError'    => __( 'Server error', 'wp-media-offloader' ),
				/* translators: %s: HTTP status code */
				'retrying'       => __( 'HTTP %s — retrying in 10 seconds…', 'wp-media-offloader' ),
				/* translators: %s: HTTP status code */
				'gaveUp'         => __( 'Stopped after repeated errors (HTTP %s)', 'wp-media-offloader' ),
				'stillRunning'   => __( 'A job is still running.', 'wp-media-offloader' ),
			),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	private function field_name( $key ) {
		return WPMO_Settings::OPTION . '[' . $key . ']';
	}

	private function locked( $key ) {
		if ( WPMO_Settings::is_constant( $key ) ) {
			/* translators: %s: constant name */
			echo ' <span class="wpmo-locked">' . esc_html( sprintf( __( 'Set in wp-config.php (%s)', 'wp-media-offloader' ), 'WPMO_' . strtoupper( $key ) ) ) . '</span>';
			return true;
		}
		return false;
	}

	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'settings';
		$tabs = array(
			'settings'  => __( 'Settings', 'wp-media-offloader' ),
			'migration' => __( 'Existing media', 'wp-media-offloader' ),
			'updates'   => __( 'Updates', 'wp-media-offloader' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}
		?>
		<div class="wrap wpmo-wrap">
			<h1><?php esc_html_e( 'WP Media Offloader', 'wp-media-offloader' ); ?></h1>

			<?php
			$messages = array(
				'updates-saved'   => __( 'Update settings saved.', 'wp-media-offloader' ),
				'updates-checked' => __( 'Checked GitHub for updates.', 'wp-media-offloader' ),
			);
			$msg = isset( $_GET['wpmo-message'] ) ? sanitize_key( $_GET['wpmo-message'] ) : '';
			if ( isset( $messages[ $msg ] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $msg ] ) . '</p></div>';
			}
			?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $key ) ); ?>" class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'migration' === $tab ) {
				$this->tab_migration();
			} elseif ( 'updates' === $tab ) {
				$this->tab_updates();
			} else {
				$this->tab_settings();
			}
			?>
		</div>
		<?php
	}

	private function tab_settings() {
		$s       = WPMO_Settings::all();
		$pattern = $s['path_pattern'];
		$presets = array(
			'{year}/{month}'       => __( 'Year / Month — 2026/12/ (WordPress default)', 'wp-media-offloader' ),
			'{year}'               => __( 'Year — 2026/', 'wp-media-offloader' ),
			'{year}/{month}/{day}' => __( 'Year / Month / Day — 2026/12/05/', 'wp-media-offloader' ),
			''                     => __( 'No subfolders (all files in one folder — not recommended for large libraries)', 'wp-media-offloader' ),
		);
		$is_custom = ! array_key_exists( $pattern, $presets );
		$example   = WPMO_Offloader::build_subdir();
		$example   = WPMO_Settings::media_url() ? WPMO_Settings::media_url() . '/' . ( $example ? $example . '/' : '' ) . 'photo.jpg' : '';
		$sizes     = wp_get_registered_image_subsizes();
		?>
		<?php if ( ! $s['enabled'] ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Automatic offloading of new uploads is OFF. Fill in the connection, click "Test connection", then turn it on.', 'wp-media-offloader' ); ?></p></div>
		<?php endif; ?>

		<form method="post" action="options.php" id="wpmo-settings-form">
			<?php settings_fields( 'wpmo' ); ?>

			<h2 class="title"><?php esc_html_e( '1. Media server connection', 'wp-media-offloader' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Tip: create a separate FTP account on the storage server whose home folder is only the media folder. Then these credentials can never reach your other files.', 'wp-media-offloader' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Protocol', 'wp-media-offloader' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $this->field_name( 'protocol' ) ); ?>" id="wpmo-protocol" data-conn="protocol">
							<option value="ftp" <?php selected( $s['protocol'], 'ftp' ); ?>>FTP</option>
							<option value="ftps" <?php selected( $s['protocol'], 'ftps' ); ?>><?php esc_html_e( 'FTPS (FTP over TLS — recommended)', 'wp-media-offloader' ); ?></option>
							<option value="sftp" <?php selected( $s['protocol'], 'sftp' ); ?>>SFTP (SSH)</option>
						</select>
						<?php $this->locked( 'protocol' ); ?>
						<p class="description"><?php echo wp_kses_post( $this->env_summary() ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-host"><?php esc_html_e( 'Host', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="text" class="regular-text ltr" id="wpmo-host" data-conn="host" name="<?php echo esc_attr( $this->field_name( 'host' ) ); ?>" value="<?php echo esc_attr( $s['host'] ); ?>" placeholder="<?php esc_attr_e( 'ftp.example.com or IP address', 'wp-media-offloader' ); ?>">
						<label><?php esc_html_e( 'Port', 'wp-media-offloader' ); ?> <input type="number" class="small-text" data-conn="port" name="<?php echo esc_attr( $this->field_name( 'port' ) ); ?>" value="<?php echo esc_attr( $s['port'] ); ?>"></label>
						<?php $this->locked( 'host' ); ?>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-user"><?php esc_html_e( 'Username', 'wp-media-offloader' ); ?></label></th>
					<td><input type="text" class="regular-text ltr" id="wpmo-user" data-conn="username" autocomplete="off" name="<?php echo esc_attr( $this->field_name( 'username' ) ); ?>" value="<?php echo esc_attr( $s['username'] ); ?>"><?php $this->locked( 'username' ); ?></td>
				</tr>
				<tr>
					<th><label for="wpmo-pass"><?php esc_html_e( 'Password', 'wp-media-offloader' ); ?></label></th>
					<td>
						<?php if ( ! $this->locked( 'password' ) ) : ?>
							<input type="password" class="regular-text ltr" id="wpmo-pass" data-conn="password" autocomplete="new-password" name="<?php echo esc_attr( $this->field_name( 'password' ) ); ?>" value="" placeholder="<?php echo $s['password'] ? esc_attr__( 'Saved — leave empty to keep', 'wp-media-offloader' ) : ''; ?>">
							<p class="description"><?php esc_html_e( 'More secure: put define( \'WPMO_PASSWORD\', \'...\' ); in wp-config.php instead of saving it here.', 'wp-media-offloader' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-root"><?php esc_html_e( 'Remote folder', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code ltr" id="wpmo-root" data-conn="remote_root" name="<?php echo esc_attr( $this->field_name( 'remote_root' ) ); ?>" value="<?php echo esc_attr( $s['remote_root'] ); ?>" placeholder="public_html/library">
						<?php if ( ! WPMO_Settings::is_constant( 'remote_root' ) ) : ?>
							<button type="button" class="button" id="wpmo-browse"><?php esc_html_e( 'Browse…', 'wp-media-offloader' ); ?></button>
						<?php endif; ?>
						<?php $this->locked( 'remote_root' ); ?>
						<div id="wpmo-browser" class="wpmo-browser" hidden></div>
						<p class="description"><?php esc_html_e( 'The folder the media domain serves. Without a leading "/" it is inside the folder you land in after login, e.g. public_html/library. Nothing is ever written in the login folder itself.', 'wp-media-offloader' ); ?></p>
						<p class="description"><?php esc_html_e( 'Use "/" only if the FTP account is locked to the media folder. A path starting with "/" is an absolute path on the server.', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Advanced', 'wp-media-offloader' ); ?></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( $this->field_name( 'passive' ) ); ?>" value="0">
						<label><input type="checkbox" data-conn="passive" name="<?php echo esc_attr( $this->field_name( 'passive' ) ); ?>" value="1" <?php checked( $s['passive'] ); ?>> <?php esc_html_e( 'Passive mode (FTP)', 'wp-media-offloader' ); ?></label><br>
						<input type="hidden" name="<?php echo esc_attr( $this->field_name( 'ignore_pasv_ip' ) ); ?>" value="0">
						<label><input type="checkbox" data-conn="ignore_pasv_ip" name="<?php echo esc_attr( $this->field_name( 'ignore_pasv_ip' ) ); ?>" value="1" <?php checked( $s['ignore_pasv_ip'] ); ?>> <?php esc_html_e( 'Ignore the IP address the server sends in passive mode (fixes hangs behind NAT/firewalls)', 'wp-media-offloader' ); ?></label><br>
						<label><?php esc_html_e( 'Timeout (seconds)', 'wp-media-offloader' ); ?> <input type="number" class="small-text" data-conn="timeout" name="<?php echo esc_attr( $this->field_name( 'timeout' ) ); ?>" value="<?php echo esc_attr( $s['timeout'] ); ?>"></label>
					</td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( '2. Domains', 'wp-media-offloader' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="wpmo-media-url"><?php esc_html_e( 'Media URL', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="url" class="regular-text code ltr" id="wpmo-media-url" data-conn="media_url" name="<?php echo esc_attr( $this->field_name( 'media_url' ) ); ?>" value="<?php echo esc_attr( $s['media_url'] ); ?>" placeholder="https://media.example.com/library">
						<?php $this->locked( 'media_url' ); ?>
						<p class="description"><?php esc_html_e( 'Public address of the remote folder above. It may include a subfolder.', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-site-urls"><?php esc_html_e( 'Main site address(es)', 'wp-media-offloader' ); ?></label></th>
					<td>
						<textarea class="large-text code ltr" rows="3" id="wpmo-site-urls" name="<?php echo esc_attr( $this->field_name( 'site_urls' ) ); ?>" placeholder="<?php echo esc_attr( "https://example.com\nhttps://www.example.com" ); ?>"><?php echo esc_textarea( $s['site_urls'] ); ?></textarea>
						<?php /* translators: %s: site address */ ?>
						<p class="description"><?php echo esc_html( sprintf( __( 'One per line. Image links with these addresses are switched to the media URL. Empty = %s', 'wp-media-offloader' ), home_url() ) ); ?></p>
					</td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( '3. Folders and file names', 'wp-media-offloader' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Folder structure', 'wp-media-offloader' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $this->field_name( 'path_pattern' ) ); ?>" id="wpmo-pattern">
							<?php foreach ( $presets as $val => $label ) : ?>
								<option value="<?php echo esc_attr( $val ); ?>" <?php selected( ! $is_custom && $pattern === $val ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							<option value="custom" <?php selected( $is_custom ); ?>><?php esc_html_e( 'Custom…', 'wp-media-offloader' ); ?></option>
						</select>
						<input type="text" class="regular-text code ltr wpmo-custom-pattern" name="<?php echo esc_attr( $this->field_name( 'path_pattern_custom' ) ); ?>" value="<?php echo esc_attr( $is_custom ? $pattern : '' ); ?>" placeholder="photos/{year}/{month}">
						<p class="description"><?php esc_html_e( 'Tokens: {year} {month} {day}. When you upload inside a post, WordPress uses that post\'s date for year/month (same as normal WordPress).', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-prefix"><?php esc_html_e( 'Fixed prefix folder', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code ltr" id="wpmo-prefix" name="<?php echo esc_attr( $this->field_name( 'path_prefix' ) ); ?>" value="<?php echo esc_attr( $s['path_prefix'] ); ?>" placeholder="<?php esc_attr_e( '(optional) e.g. previews', 'wp-media-offloader' ); ?>">
						<?php if ( $example ) : ?>
							<p class="description"><?php esc_html_e( 'A new upload today would be served at:', 'wp-media-offloader' ); ?> <code class="ltr"><?php echo esc_html( $example ); ?></code></p>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Changing folders only affects new uploads; existing files keep their paths.', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'If a file with the same name exists', 'wp-media-offloader' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'duplicate' ) ); ?>" value="rename" <?php checked( $s['duplicate'], 'rename' ); ?>> <?php esc_html_e( 'Add a number like WordPress does (photo.jpg → photo-1.jpg) — recommended', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'duplicate' ) ); ?>" value="suffix" <?php checked( $s['duplicate'], 'suffix' ); ?>> <?php esc_html_e( 'Add a random code (photo-k3x9qa.jpg) — harder to guess', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'duplicate' ) ); ?>" value="overwrite" <?php checked( $s['duplicate'], 'overwrite' ); ?>> <?php esc_html_e( 'Overwrite the existing file — dangerous: two attachments then share one file, and browsers may keep showing the old image', 'wp-media-offloader' ); ?></label>
						</fieldset>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'check_remote' ) ); ?>" value="1" <?php checked( $s['check_remote'] ); ?>> <?php esc_html_e( 'Also check the media server for an existing file (one extra request per upload; catches files that were put there by hand)', 'wp-media-offloader' ); ?></label>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'File names', 'wp-media-offloader' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'filename_mode' ) ); ?>" value="ascii" <?php checked( $s['filename_mode'], 'ascii' ); ?>> <?php esc_html_e( 'Latin only: replace non-Latin (e.g. Persian) characters; if nothing usable is left, generate a name — recommended', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'filename_mode' ) ); ?>" value="random" <?php checked( $s['filename_mode'], 'random' ); ?>> <?php esc_html_e( 'Always generate a name (20261205-a8f3k2m9qz.jpg)', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'filename_mode' ) ); ?>" value="keep" <?php checked( $s['filename_mode'], 'keep' ); ?>> <?php esc_html_e( 'Keep the original name', 'wp-media-offloader' ); ?></label>
						</fieldset>
					</td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( '4. Behaviour', 'wp-media-offloader' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Offload new uploads', 'wp-media-offloader' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'enabled' ) ); ?>" value="1" <?php checked( $s['enabled'] ); ?>> <strong><?php esc_html_e( 'Enabled', 'wp-media-offloader' ); ?></strong></label>
						<p>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'upload_mode' ) ); ?>" value="sync" <?php checked( $s['upload_mode'], 'sync' ); ?>> <?php esc_html_e( 'Immediately, during the upload (the image is on the media server as soon as the upload finishes)', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'upload_mode' ) ); ?>" value="background" <?php checked( $s['upload_mode'], 'background' ); ?>> <?php esc_html_e( 'In the background (faster uploads; served from this site for a few minutes)', 'wp-media-offloader' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'If an immediate upload fails, it is retried automatically every 5 minutes (up to 5 times); until then the image is served from this site.', 'wp-media-offloader' ); ?></p>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'only_images' ) ); ?>" value="1" <?php checked( $s['only_images'] ); ?>> <?php esc_html_e( 'Only images (leave PDFs, ZIPs etc. on this site)', 'wp-media-offloader' ); ?></label>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Local copies after upload', 'wp-media-offloader' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'delete_local' ) ); ?>" value="all" <?php checked( $s['delete_local'], 'all' ); ?>> <?php esc_html_e( 'Delete all (saves the most space; files are downloaded back automatically when you edit an image or regenerate sizes)', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'delete_local' ) ); ?>" value="sizes" <?php checked( $s['delete_local'], 'sizes' ); ?>> <?php esc_html_e( 'Delete generated sizes, keep the main image', 'wp-media-offloader' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $this->field_name( 'delete_local' ) ); ?>" value="none" <?php checked( $s['delete_local'], 'none' ); ?>> <?php esc_html_e( 'Keep everything (useful while testing)', 'wp-media-offloader' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Links', 'wp-media-offloader' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'rewrite_urls' ) ); ?>" value="1" <?php checked( $s['rewrite_urls'] ); ?>> <?php esc_html_e( 'Serve offloaded files from the media URL (featured images, galleries, srcset, media library)', 'wp-media-offloader' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'rewrite_content' ) ); ?>" value="1" <?php checked( $s['rewrite_content'] ); ?>> <?php esc_html_e( 'Also rewrite image links typed inside post content — turn on only after ALL existing files are on the media server', 'wp-media-offloader' ); ?></label>
					</td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( '5. Image sizes', 'wp-media-offloader' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Each size is a separate file on the server. Generate only the sizes your theme really uses.', 'wp-media-offloader' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Sizes to create', 'wp-media-offloader' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'sizes_limit' ) ); ?>" value="1" <?php checked( $s['sizes_limit'] ); ?>> <?php esc_html_e( 'Only create the sizes checked below', 'wp-media-offloader' ); ?></label>
						<div class="wpmo-sizes">
							<?php foreach ( $sizes as $name => $d ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'sizes' ) ); ?>[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) $s['sizes'], true ) ); ?>>
									<code><?php echo esc_html( $name ); ?></code> — <span class="ltr"><?php echo esc_html( sprintf( '%d × %d', $d['width'], $d['height'] ) ); ?></span><?php echo $d['crop'] ? ' ' . esc_html__( '(cropped)', 'wp-media-offloader' ) : ''; ?>
								</label>
							<?php endforeach; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th><label for="wpmo-big"><?php esc_html_e( 'Big image limit (px)', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="number" class="small-text" id="wpmo-big" name="<?php echo esc_attr( $this->field_name( 'big_threshold' ) ); ?>" value="<?php echo esc_attr( $s['big_threshold'] ); ?>">
						<p class="description"><?php esc_html_e( 'WordPress makes an extra "-scaled" copy of images larger than this. Set 0 to turn that off (recommended if your images are already prepared at the right size).', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button(); ?>
		</form>

		<hr>
		<h2><?php esc_html_e( 'Check the setup', 'wp-media-offloader' ); ?></h2>
		<p><?php esc_html_e( 'The test uses the values currently in the form (no need to save first). It uploads a small file into the remote folder, opens it through the media URL, then deletes it.', 'wp-media-offloader' ); ?></p>
		<p>
			<button type="button" class="button button-secondary" id="wpmo-test"><?php esc_html_e( 'Test connection', 'wp-media-offloader' ); ?></button>
			<button type="button" class="button" id="wpmo-htaccess"><?php esc_html_e( 'Install .htaccess on media server', 'wp-media-offloader' ); ?></button>
		</p>
		<p class="description"><?php esc_html_e( 'The .htaccess goes into the remote folder only. It turns off folder listing, blocks running scripts there, and tells browsers to cache images for a year. It works on Apache and LiteSpeed servers.', 'wp-media-offloader' ); ?></p>
		<div id="wpmo-test-result" class="wpmo-result"></div>
		<?php
	}

	private function tab_migration() {
		$stats = WPMO_Bulk::stats();
		?>
		<p class="wpmo-stats" id="wpmo-stats">
			<?php echo esc_html( sprintf(
				/* translators: 1: total 2: offloaded 3: remaining 4: pending 5: failed */
				__( 'Total: %1$s · On media server: %2$s · Not yet: %3$s · Waiting for retry: %4$s · Failed: %5$s', 'wp-media-offloader' ),
				number_format_i18n( $stats['total'] ), number_format_i18n( $stats['offloaded'] ), number_format_i18n( $stats['remaining'] ), number_format_i18n( $stats['pending'] ), number_format_i18n( $stats['failed'] )
			) ); ?>
		</p>

		<?php if ( ! WPMO_Settings::is_configured() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Configure and test the connection on the Settings tab first.', 'wp-media-offloader' ); ?></p></div>
		<?php endif; ?>

		<div class="wpmo-tools">
			<div class="wpmo-tool">
				<h3><?php esc_html_e( 'A. Upload existing files', 'wp-media-offloader' ); ?></h3>
				<p><?php esc_html_e( 'Uploads every attachment that is not on the media server yet. Keep this tab open. For large libraries the WP-CLI command "wp wpmo offload" is faster and safer.', 'wp-media-offloader' ); ?></p>
				<button type="button" class="button button-primary wpmo-job" data-job="offload"><?php esc_html_e( 'Start upload', 'wp-media-offloader' ); ?></button>
			</div>
			<div class="wpmo-tool">
				<h3><?php esc_html_e( 'B. I copied the files myself', 'wp-media-offloader' ); ?></h3>
				<p><?php esc_html_e( 'If you copied wp-content/uploads into the remote folder yourself (same folder structure), this only marks the attachments as offloaded — nothing is uploaded.', 'wp-media-offloader' ); ?></p>
				<label><input type="checkbox" id="wpmo-verify" checked> <?php esc_html_e( 'Check that every file opens on the media URL first (slower, safer)', 'wp-media-offloader' ); ?></label><br>
				<label><input type="checkbox" id="wpmo-delete-after-mark"> <?php esc_html_e( 'Delete local copies right after marking', 'wp-media-offloader' ); ?></label><br>
				<button type="button" class="button wpmo-job" data-job="mark"><?php esc_html_e( 'Mark as offloaded', 'wp-media-offloader' ); ?></button>
			</div>
			<div class="wpmo-tool">
				<h3><?php esc_html_e( 'C. Free up space', 'wp-media-offloader' ); ?></h3>
				<p><?php esc_html_e( 'Deletes local copies of files that are already on the media server.', 'wp-media-offloader' ); ?></p>
				<button type="button" class="button wpmo-job" data-job="delete_local"><?php esc_html_e( 'Delete local copies', 'wp-media-offloader' ); ?></button>
			</div>
			<div class="wpmo-tool">
				<h3><?php esc_html_e( 'D. Retry failed', 'wp-media-offloader' ); ?></h3>
				<p><?php esc_html_e( 'Tries again every item that is waiting or failed.', 'wp-media-offloader' ); ?></p>
				<button type="button" class="button wpmo-job" data-job="retry"><?php esc_html_e( 'Retry now', 'wp-media-offloader' ); ?></button>
			</div>
		</div>

		<div id="wpmo-progress" class="wpmo-progress" hidden>
			<div class="wpmo-bar"><span></span></div>
			<p class="wpmo-progress-text"></p>
			<button type="button" class="button" id="wpmo-stop"><?php esc_html_e( 'Stop', 'wp-media-offloader' ); ?></button>
			<details><summary><?php esc_html_e( 'Errors', 'wp-media-offloader' ); ?> (<span class="wpmo-err-count">0</span>)</summary><pre class="wpmo-errors ltr"></pre></details>
		</div>
		<?php
	}

	/** Same layout and behaviour as the Updates tab of Multi Post Adder. */
	private function tab_updates() {
		$settings  = WPMO_GitHub_Updater::get_settings();
		$version   = wpmo_version();
		$cached    = get_site_transient( WPMO_GitHub_Updater::CACHE_KEY );
		$has_new   = is_array( $cached ) && ! empty( $cached['version'] ) && version_compare( $cached['version'], $version, '>' );
		$check_url = wp_nonce_url( admin_url( 'admin-post.php?action=wpmo_check_updates&return=settings' ), 'wpmo_check_updates' );
		?>
		<h2><?php esc_html_e( 'Update status', 'wp-media-offloader' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Installed version', 'wp-media-offloader' ); ?></th>
				<td><code><?php echo esc_html( $version ); ?></code></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Latest version on GitHub', 'wp-media-offloader' ); ?></th>
				<td>
					<?php if ( ! WPMO_GitHub_Updater::is_enabled() ) : ?>
						<em><?php esc_html_e( 'Update checks are turned off.', 'wp-media-offloader' ); ?></em>
					<?php elseif ( is_array( $cached ) && ! empty( $cached['error'] ) ) : ?>
						<span class="wpmo-no"><?php echo esc_html( $cached['error'] ); ?></span>
					<?php elseif ( is_array( $cached ) && ! empty( $cached['version'] ) ) : ?>
						<code><?php echo esc_html( $cached['version'] ); ?></code>
						<?php if ( $has_new ) : ?>
							&nbsp;<a class="button button-primary" href="<?php echo esc_url( self_admin_url( 'update-core.php' ) ); ?>"><?php esc_html_e( 'Update now', 'wp-media-offloader' ); ?></a>
						<?php else : ?>
							&nbsp;<span class="wpmo-ok"><?php esc_html_e( 'You are up to date.', 'wp-media-offloader' ); ?></span>
						<?php endif; ?>
					<?php else : ?>
						<em><?php esc_html_e( 'Not checked yet.', 'wp-media-offloader' ); ?></em>
					<?php endif; ?>
					<?php if ( is_array( $cached ) && ! empty( $cached['checked_at'] ) ) : ?>
						<p class="description">
							<?php
							/* translators: %s: human readable time difference, e.g. "5 mins" */
							printf( esc_html__( 'Last checked %s ago.', 'wp-media-offloader' ), esc_html( human_time_diff( $cached['checked_at'] ) ) );
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php if ( WPMO_GitHub_Updater::is_enabled() ) : ?>
			<p><a class="button" href="<?php echo esc_url( $check_url ); ?>"><?php esc_html_e( 'Check for updates now', 'wp-media-offloader' ); ?></a></p>
		<?php endif; ?>

		<hr>

		<h2><?php esc_html_e( 'GitHub source', 'wp-media-offloader' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'wpmo_save_updates', 'wpmo_updates_nonce' ); ?>
			<input type="hidden" name="wpmo-settings-action" value="save_updates">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Update checks', 'wp-media-offloader' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="wpmo-update-enabled" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>>
							<?php esc_html_e( 'Check GitHub for new versions', 'wp-media-offloader' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Turn this off on sites without internet access (e.g. an intranet). The plugin works fully without it.', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpmo-update-repo"><?php esc_html_e( 'Repository', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="text" id="wpmo-update-repo" name="wpmo-update-repo" class="regular-text ltr" value="<?php echo esc_attr( $settings['repo'] ); ?>" placeholder="owner/repository">
						<p class="description"><?php esc_html_e( 'Format: owner/repository', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Update source', 'wp-media-offloader' ); ?></th>
					<td>
						<fieldset>
							<label>
								<input type="radio" name="wpmo-update-source" value="branch" <?php checked( $settings['source'], 'branch' ); ?>>
								<?php esc_html_e( 'Branch: offer an update whenever the Version in the plugin file on the branch is higher', 'wp-media-offloader' ); ?>
							</label><br>
							<label>
								<input type="radio" name="wpmo-update-source" value="release" <?php checked( $settings['source'], 'release' ); ?>>
								<?php esc_html_e( 'Releases: offer an update only when a new GitHub Release is published', 'wp-media-offloader' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpmo-update-branch"><?php esc_html_e( 'Branch', 'wp-media-offloader' ); ?></label></th>
					<td><input type="text" id="wpmo-update-branch" name="wpmo-update-branch" class="regular-text ltr" value="<?php echo esc_attr( $settings['branch'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpmo-update-token"><?php esc_html_e( 'Access token', 'wp-media-offloader' ); ?></label></th>
					<td>
						<input type="password" id="wpmo-update-token" name="wpmo-update-token" class="regular-text ltr" value="" autocomplete="new-password"
							placeholder="<?php echo $settings['token'] ? esc_attr__( 'Saved — leave empty to keep', 'wp-media-offloader' ) : ''; ?>">
						<?php if ( $settings['token'] ) : ?>
							<br><label><input type="checkbox" name="wpmo-update-token-remove" value="1"> <?php esc_html_e( 'Remove saved token', 'wp-media-offloader' ); ?></label>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Only needed if the repository is private. Use a fine-grained token with read-only “Contents” access to this repository.', 'wp-media-offloader' ); ?></p>
					</td>
				</tr>
			</table>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Changes', 'wp-media-offloader' ); ?></button>
		</form>
		<?php
	}

	/** Saves the Updates tab (same rules as Multi Post Adder). */
	public function save_updates() {
		if ( empty( $_POST['wpmo-settings-action'] ) || 'save_updates' !== $_POST['wpmo-settings-action'] ) {
			return;
		}
		if ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( empty( $_POST['wpmo_updates_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpmo_updates_nonce'] ) ), 'wpmo_save_updates' ) ) {
			return;
		}

		$current = WPMO_GitHub_Updater::get_settings();

		$repo = isset( $_POST['wpmo-update-repo'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wpmo-update-repo'] ) ) ) : '';
		$repo = preg_replace( '#^https?://github\.com/#i', '', $repo );
		$repo = preg_replace( '#\.git$#i', '', trim( $repo, '/ ' ) );
		if ( ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			$repo = WPMO_GitHub_Updater::DEFAULT_REPO;
		}

		$branch = isset( $_POST['wpmo-update-branch'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wpmo-update-branch'] ) ) ) : '';
		$source = ( isset( $_POST['wpmo-update-source'] ) && 'release' === $_POST['wpmo-update-source'] ) ? 'release' : 'branch';

		$token = $current['token'];
		if ( ! empty( $_POST['wpmo-update-token-remove'] ) ) {
			$token = '';
		}
		if ( ! empty( $_POST['wpmo-update-token'] ) ) {
			$token = trim( sanitize_text_field( wp_unslash( $_POST['wpmo-update-token'] ) ) );
		}

		WPMO_GitHub_Updater::save_settings( array(
			'repo'    => $repo,
			'branch'  => $branch ? $branch : WPMO_GitHub_Updater::DEFAULT_BRANCH,
			'source'  => $source,
			'token'   => $token,
			'enabled' => ! empty( $_POST['wpmo-update-enabled'] ),
		) );

		wp_safe_redirect( self::page_url( 'updates', array( 'wpmo-message' => 'updates-saved' ) ) );
		exit;
	}

	/** "Check for updates now" (Updates tab and the link on the Plugins screen). */
	public function check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to update plugins.', 'wp-media-offloader' ) );
		}
		check_admin_referer( 'wpmo_check_updates' );

		WPMO_GitHub_Updater::clear_cache();
		wp_update_plugins();

		if ( isset( $_GET['return'] ) && 'settings' === $_GET['return'] ) {
			wp_safe_redirect( self::page_url( 'updates', array( 'wpmo-message' => 'updates-checked' ) ) );
		} else {
			wp_safe_redirect( self_admin_url( 'plugins.php' ) );
		}
		exit;
	}

	private function env_summary() {
		$ok = '<span class="wpmo-ok">✔</span>';
		$no = '<span class="wpmo-no">✘</span>';
		return sprintf(
			/* translators: 1: FTP status 2: FTPS status 3: SFTP status */
			esc_html__( 'PHP on this server: FTP %1$s · FTPS %2$s · SFTP %3$s', 'wp-media-offloader' ),
			function_exists( 'ftp_connect' ) ? $ok : $no,
			function_exists( 'ftp_ssl_connect' ) ? $ok : $no,
			( function_exists( 'ssh2_connect' ) || class_exists( '\phpseclib3\Net\SFTP' ) ) ? $ok : $no
		);
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/** Applies the unsaved values posted from the settings form. */
	private function use_form_values() {
		if ( ! empty( $_POST['conn'] ) && is_array( $_POST['conn'] ) ) {
			WPMO_Settings::override( wp_unslash( $_POST['conn'] ) );
		}
	}

	private function ajax_guard() {
		check_ajax_referer( 'wpmo_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$this->use_form_values();
	}

	public function ajax_test() {
		$this->ajax_guard();
		$steps = array();
		$fail  = function ( $msg ) use ( &$steps ) {
			$steps[] = array( 'ok' => false, 'msg' => $msg );
			wp_send_json_success( $steps );
		};

		if ( '' === WPMO_Settings::remote_root() ) {
			$fail( __( 'Choose a remote folder first (use Browse…). The plugin does not write in the login folder itself.', 'wp-media-offloader' ) );
		}
		$t = WPMO_Transport::create();
		if ( is_wp_error( $t ) ) {
			$fail( $t->get_error_message() );
		}
		$c = $t->connect();
		if ( is_wp_error( $c ) ) {
			$fail( $c->get_error_message() );
		}
		/* translators: %s: folder path */
		$steps[] = array( 'ok' => true, 'msg' => sprintf( __( 'Connected and logged in. Login folder: %s', 'wp-media-offloader' ), $t->home() ) );

		$root = $t->abs( WPMO_Settings::remote_root() );
		if ( rtrim( $root, '/' ) === rtrim( $t->home(), '/' ) && '/' !== WPMO_Settings::remote_root() ) {
			$t->close();
			$fail( __( 'The remote folder is the login folder itself. Choose a subfolder such as public_html/library.', 'wp-media-offloader' ) );
		}
		if ( ! $t->is_dir( WPMO_Settings::remote_root() ) ) {
			if ( ! $t->mkdir_p( WPMO_Settings::remote_root() ) ) {
				$t->close();
				/* translators: %s: folder path */
				$fail( sprintf( __( 'The remote folder %s does not exist and could not be created.', 'wp-media-offloader' ), $root ) );
			}
			/* translators: %s: folder path */
			$steps[] = array( 'ok' => true, 'msg' => sprintf( __( 'Created the remote folder %s', 'wp-media-offloader' ), $root ) );
		}

		$name   = 'wpmo-test-' . strtolower( wp_generate_password( 8, false ) ) . '.txt';
		$body   = 'wp-media-offloader ' . wp_generate_password( 16, false );
		$tmp    = wp_tempnam( $name );
		file_put_contents( $tmp, $body );
		$remote = WPMO_Settings::remote_path( $name );
		$put    = $t->put( $tmp, $remote );
		@unlink( $tmp );
		if ( is_wp_error( $put ) ) {
			$t->close();
			$fail( $put->get_error_message() . ' ' . __( 'Check the remote folder and that the account may write there.', 'wp-media-offloader' ) );
		}
		/* translators: %s: file path */
		$steps[] = array( 'ok' => true, 'msg' => sprintf( __( 'Uploaded a test file to %s', 'wp-media-offloader' ), $t->abs( $remote ) ) );

		$url = WPMO_Settings::public_url( $name );
		$r   = wp_remote_get( $url, array( 'timeout' => 20, 'redirection' => 2 ) );
		$t->delete( $remote );
		$t->close();

		if ( is_wp_error( $r ) ) {
			/* translators: 1: URL 2: error */
			$fail( sprintf( __( 'Could not open %1$s: %2$s (are DNS and SSL for the media domain ready?)', 'wp-media-offloader' ), $url, $r->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 !== $code || trim( wp_remote_retrieve_body( $r ) ) !== $body ) {
			/* translators: 1: URL 2: HTTP status */
			$fail( sprintf( __( 'Opened %1$s but got HTTP %2$d or different content. The remote folder is probably not the folder the media URL serves.', 'wp-media-offloader' ), $url, $code ) );
		}
		/* translators: %s: URL */
		$steps[] = array( 'ok' => true, 'msg' => sprintf( __( 'The test file is publicly reachable at %s — remote folder and media URL match.', 'wp-media-offloader' ), $url ) );
		$steps[] = array( 'ok' => true, 'msg' => __( 'Test file deleted. Everything works — remember to save the settings.', 'wp-media-offloader' ) );
		wp_send_json_success( $steps );
	}

	/** Lists folders so the remote folder can be picked instead of typed. */
	public function ajax_browse() {
		$this->ajax_guard();
		$t = WPMO_Transport::create( false );
		if ( is_wp_error( $t ) ) {
			wp_send_json_error( $t->get_error_message() );
		}
		$c = $t->connect();
		if ( is_wp_error( $c ) ) {
			wp_send_json_error( $c->get_error_message() );
		}
		// Path relative to the login folder; ".." segments are not allowed.
		$path = isset( $_POST['path'] ) ? trim( str_replace( '\\', '/', sanitize_text_field( wp_unslash( $_POST['path'] ) ) ), '/' ) : '';
		$path = implode( '/', array_filter( explode( '/', $path ), function ( $p ) {
			return '' !== $p && '.' !== $p && '..' !== $p;
		} ) );
		$home = $t->home();
		$note = '';

		// The folder may not exist yet (it is created by "Test connection"): show its nearest existing parent.
		if ( '' !== $path && ! $t->is_dir( $path ) ) {
			$wanted = $path;
			while ( '' !== $path && ! $t->is_dir( $path ) ) {
				$path = false !== strpos( $path, '/' ) ? substr( $path, 0, strrpos( $path, '/' ) ) : '';
			}
			$note = sprintf(
				/* translators: 1: folder that does not exist 2: folder shown instead */
				__( 'The folder %1$s does not exist yet, so %2$s is shown. You can still use it: "Test connection" creates it.', 'wp-media-offloader' ),
				$wanted,
				'' === $path ? __( 'the login folder', 'wp-media-offloader' ) : $path
			);
		}

		$dirs = $t->list_dirs( $path );
		$t->close();
		if ( false === $dirs ) {
			wp_send_json_error(
				/* translators: %s: folder path */
				sprintf( __( 'Could not list %s', 'wp-media-offloader' ), rtrim( $home, '/' ) . '/' . $path ) . ' — ' .
				__( 'The login worked, but the server did not send the folder list. This is usually the FTP data connection: switch "Passive mode" or "Ignore the IP address…" under Advanced and try again. You can also type the folder name and click "Test connection".', 'wp-media-offloader' )
			);
		}
		wp_send_json_success( array(
			'home' => $home,
			'path' => $path,
			'dirs' => $dirs,
			'note' => $note,
		) );
	}

	public static function htaccess_content() {
		return <<<'HT'
# WP Media Offloader — media folder rules
Options -Indexes

# Never run scripts from the media folder.
<FilesMatch "\.(php[0-9]?|phtml|phar|pl|py|cgi|sh|asp|aspx|jsp)$">
	<IfModule mod_authz_core.c>
		Require all denied
	</IfModule>
	<IfModule !mod_authz_core.c>
		Order allow,deny
		Deny from all
	</IfModule>
</FilesMatch>
<IfModule mod_php.c>
	php_flag engine off
</IfModule>
<IfModule mod_php7.c>
	php_flag engine off
</IfModule>

# Hide half-uploaded files.
<FilesMatch "\.wpmo-part$">
	<IfModule mod_authz_core.c>
		Require all denied
	</IfModule>
</FilesMatch>

# Long browser caching for media (file names change when content changes).
<IfModule mod_expires.c>
	ExpiresActive On
	ExpiresByType image/jpeg "access plus 1 year"
	ExpiresByType image/png "access plus 1 year"
	ExpiresByType image/gif "access plus 1 year"
	ExpiresByType image/webp "access plus 1 year"
	ExpiresByType image/avif "access plus 1 year"
	ExpiresByType image/svg+xml "access plus 1 year"
	ExpiresByType video/mp4 "access plus 1 year"
</IfModule>
<IfModule mod_headers.c>
	<FilesMatch "\.(jpe?g|png|gif|webp|avif|svg|mp4|webm)$">
		Header set Cache-Control "public, max-age=31536000, immutable"
	</FilesMatch>
	Header set X-Content-Type-Options "nosniff"
</IfModule>
HT;
	}

	public function ajax_htaccess() {
		$this->ajax_guard();
		$out = function ( $steps ) {
			wp_send_json_success( $steps );
		};
		if ( '' === WPMO_Settings::remote_root() ) {
			$out( array( array( 'ok' => false, 'msg' => __( 'Choose a remote folder first (use Browse…). The plugin does not write in the login folder itself.', 'wp-media-offloader' ) ) ) );
		}
		$t = WPMO_Transport::create();
		if ( is_wp_error( $t ) ) {
			$out( array( array( 'ok' => false, 'msg' => $t->get_error_message() ) ) );
		}
		$c = $t->connect();
		if ( is_wp_error( $c ) ) {
			$out( array( array( 'ok' => false, 'msg' => $c->get_error_message() ) ) );
		}
		$remote = WPMO_Settings::remote_path( '.htaccess' );
		$steps  = array();
		if ( $t->exists( $remote ) ) {
			$backup = WPMO_Settings::remote_path( '.htaccess.bak-' . gmdate( 'YmdHis' ) );
			$tmpb   = wp_tempnam( 'htb' );
			if ( ! is_wp_error( $t->get( $remote, $tmpb ) ) && ! is_wp_error( $t->put( $tmpb, $backup ) ) ) {
				/* translators: %s: file path */
				$steps[] = array( 'ok' => true, 'msg' => sprintf( __( 'Existing .htaccess backed up to %s', 'wp-media-offloader' ), $t->abs( $backup ) ) );
			}
			@unlink( $tmpb );
		}
		$tmp = wp_tempnam( 'ht' );
		file_put_contents( $tmp, self::htaccess_content() );
		$res = $t->put( $tmp, $remote );
		@unlink( $tmp );
		$abs = $t->abs( $remote );
		$t->close();
		/* translators: %s: file path */
		$steps[] = is_wp_error( $res )
			? array( 'ok' => false, 'msg' => $res->get_error_message() )
			: array( 'ok' => true, 'msg' => sprintf( __( '.htaccess installed at %s', 'wp-media-offloader' ), $abs ) );
		$out( $steps );
	}

	/* ------------------------------------------------------------------ */
	/* Media Library column                                                */
	/* ------------------------------------------------------------------ */

	public function media_column( $cols ) {
		$cols['wpmo'] = __( 'Media server', 'wp-media-offloader' );
		return $cols;
	}

	public function media_column_value( $col, $id ) {
		if ( 'wpmo' !== $col ) {
			return;
		}
		$status = get_post_meta( $id, '_wpmo_status', true );
		if ( 'done' === $status ) {
			echo '<span class="dashicons dashicons-cloud-saved" style="color:#008a20"></span> ' . esc_html__( 'Offloaded', 'wp-media-offloader' );
		} elseif ( 'pending' === $status || 'failed' === $status ) {
			$err = get_post_meta( $id, '_wpmo_error', true );
			echo '<span class="dashicons dashicons-warning" style="color:#d63638"></span> '
				. esc_html( 'failed' === $status ? __( 'Failed', 'wp-media-offloader' ) : __( 'Waiting for retry', 'wp-media-offloader' ) )
				. ( $err ? '<br><small>' . esc_html( $err ) . '</small>' : '' );
		} else {
			echo '—';
		}
	}
}
