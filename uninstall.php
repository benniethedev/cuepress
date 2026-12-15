<?php
/**
 * Uninstall: remove plugin options and the update cron.
 * Templates created by the plugin are user content and are NOT deleted,
 * so a client page workspace is never wiped by uninstalling the bridge.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('cuepress_token_hash');
delete_option('cuepress_preview_token_hash');
delete_option('cuepress_github_repo');
delete_option('cuepress_github_branch');
delete_option('cuepress_github_token');
delete_option('cuepress_auto_update');
delete_option('cuepress_installed_sha');
delete_option('cuepress_latest_sha');
delete_option('cuepress_last_update_check');
delete_option('cuepress_audit_log');
$timestamp = wp_next_scheduled('cuepress_update_check');
if ($timestamp) {
    wp_unschedule_event($timestamp, 'cuepress_update_check');
}
