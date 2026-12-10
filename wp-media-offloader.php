<?php
/**
 * Plugin Name: WP Media Offloader
 * Description: Uploads media and all generated image sizes to your own storage server over FTP/FTPS/SFTP and serves them from a separate media domain.
 * Version: 1.1.1
 * Author: A Soheili
 * Text Domain: wp-media-offloader
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Update URI: https://github.com/ali-soheili/wp-media-offloader
 */
if (!defined('ABSPATH')) exit;

define('WPMO_PLUGIN_FILE', __FILE__);
define('WPMO_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WPMO_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-github-updater.php';
new WPMO_GitHub_Updater(__FILE__);

require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-settings.php';
require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-transport.php';
require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-offloader.php';
require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-bulk.php';
require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-admin.php';

/** Installed version, read from the header above (the only place to change it). */
function wpmo_version() {
    static $version = null;
    if ($version === null) {
        $version = get_file_data(WPMO_PLUGIN_FILE, ['Version' => 'Version'])['Version'];
    }
    return $version;
}

add_action('plugins_loaded', function () {
    load_plugin_textdomain('wp-media-offloader', false, dirname(plugin_basename(WPMO_PLUGIN_FILE)) . '/languages');

    WPMO_Offloader::instance()->init();
    WPMO_Bulk::instance()->init();
    if (is_admin()) {
        WPMO_Admin::instance()->init();
    }
    if (defined('WP_CLI') && WP_CLI) {
        require_once WPMO_PLUGIN_DIR . 'includes/class-wpmo-cli.php';
        WP_CLI::add_command('wpmo', 'WPMO_CLI');
    }
});

register_activation_hook(__FILE__, function () {
    wpmo_migrate_from_old_name();
    if (get_option(WPMO_Settings::OPTION) === false) {
        add_option(WPMO_Settings::OPTION, WPMO_Settings::defaults(), '', 'yes');
    }
    WPMO_Bulk::schedule();
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(WPMO_Bulk::CRON_HOOK);
});

/**
 * Earlier test builds used the prefix pmo_ (plugin "palet-media-offload").
 * Carry their settings and per-attachment status over once.
 */
function wpmo_migrate_from_old_name() {
    global $wpdb;
    $old = get_option('pmo_settings');
    if (is_array($old) && get_option(WPMO_Settings::OPTION) === false) {
        add_option(WPMO_Settings::OPTION, $old, '', 'yes');
    }
    $wpdb->query(
        "UPDATE {$wpdb->postmeta} SET meta_key = CONCAT('_wpmo_', SUBSTRING(meta_key, 6))
         WHERE meta_key IN ('_pmo_offloaded','_pmo_files','_pmo_status','_pmo_error','_pmo_attempts')"
    );
    wp_clear_scheduled_hook('pmo_process_queue');
}
