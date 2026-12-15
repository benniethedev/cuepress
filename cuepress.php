<?php
/**
 * Plugin Name:       CuePress
 * Plugin URI:        https://github.com/benniethedev/cuepress
 * Description:       A maintenance bridge for Elementor sites. Lets an approved AI agent work on client requests in an Elementor template workspace, upload assets, and apply the template to the live page only after approval. It never publishes a page directly, and it can update itself from its GitHub repo. v1.1 adds site-wide settings (Google Analytics in wp_head) and a JSON-RPC MCP endpoint over the same agent token.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            NetSwagger LLC
 * Author URI:        https://netswagger.com
 * License:           MIT
 * Text Domain:       cuepress
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CUEPRESS_VERSION', '1.1.0');
define('CUEPRESS_SLUG', 'cuepress');
define('CUEPRESS_FILE', __FILE__);
define('CUEPRESS_DIR', plugin_dir_path(__FILE__));
define('CUEPRESS_URL', plugin_dir_url(__FILE__));
define('CUEPRESS_REST_NS', 'cuepress/v1');

require_once CUEPRESS_DIR . 'includes/auth.php';
require_once CUEPRESS_DIR . 'includes/elementor.php';
require_once CUEPRESS_DIR . 'includes/site.php';
require_once CUEPRESS_DIR . 'includes/mcp.php';
require_once CUEPRESS_DIR . 'includes/api.php';
require_once CUEPRESS_DIR . 'includes/admin.php';
require_once CUEPRESS_DIR . 'includes/updater.php';

/**
 * Activation: defaults + twice-daily update check.
 */
function cuepress_activate() {
    if (false === get_option('cuepress_github_repo')) {
        update_option('cuepress_github_repo', 'benniethedev/cuepress');
    }
    if (false === get_option('cuepress_github_branch')) {
        update_option('cuepress_github_branch', 'main');
    }
    if (false === get_option('cuepress_auto_update')) {
        update_option('cuepress_auto_update', '1');
    }
    if (!wp_next_scheduled('cuepress_update_check')) {
        wp_schedule_event(time() + 3600, 'twicedaily', 'cuepress_update_check');
    }
}
register_activation_hook(__FILE__, 'cuepress_activate');

function cuepress_deactivate() {
    $timestamp = wp_next_scheduled('cuepress_update_check');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'cuepress_update_check');
    }
}
register_deactivation_hook(__FILE__, 'cuepress_deactivate');
