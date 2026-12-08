<?php
/**
 * Removes the plugin's settings. Attachment status meta (_wpmo_*) is kept on
 * purpose: without it WordPress would not know which images live on the media
 * server, and reinstalling the plugin brings everything back.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

delete_option('wpmo_settings');
delete_option('wpmo_updater_settings');
delete_site_transient('wpmo_github_update_data');
wp_clear_scheduled_hook('wpmo_process_queue');
