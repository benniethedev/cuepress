<?php
/**
 * Site-wide settings, starting with Google Analytics.
 *
 * This is deliberately separate from Elementor templates. A GA tag is
 * site-wide, in <head>, not page content, so it does not belong in a
 * page draft, and it must not be applied through the template workflow.
 *
 * Safety model, same as apply:
 * - Reading is agent-token only.
 * - Writing requires confirm: true, is audited, and stores the previous
 *   value so it can be restored with the same endpoint.
 * - The measurement ID is validated as a GA4 ID (G- followed by letters
 *   and digits). Anything else is rejected, never output raw.
 * - The ID itself is not a secret: it is visible in page source once
 *   output, by design. The agent token is still the only credential.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_head', 'cuepress_output_ga', 1);

function cuepress_ga_id() {
    $id = get_option('cuepress_ga_measurement_id', '');
    return is_string($id) ? trim($id) : '';
}

function cuepress_ga_valid($id) {
    return is_string($id) && 1 === preg_match('/^G-[A-Z0-9]{6,}$/', trim($id));
}

function cuepress_output_ga() {
    if (is_admin()) {
        return;
    }
    $id = cuepress_ga_id();
    if ('' === $id || !cuepress_ga_valid($id)) {
        return;
    }
    $esc = esc_attr($id);
    echo "<!-- Google Analytics by CuePress -->\n";
    echo '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $esc . '"></script>' . "\n";
    echo "<script>\n";
    echo "window.dataLayer = window.dataLayer || [];\n";
    echo "function gtag(){dataLayer.push(arguments);}\n";
    echo "gtag('js', new Date());\n";
    echo "gtag('config', '" . esc_js($id) . "');\n";
    echo "</script>\n";
}

function cuepress_api_site() {
    $plugins = array();
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (function_exists('get_plugins')) {
        $all = get_plugins();
        $active = get_option('active_plugins', array());
        foreach ($all as $file => $data) {
            $plugins[] = array(
                'file'    => $file,
                'name'    => isset($data['Name']) ? $data['Name'] : $file,
                'version' => isset($data['Version']) ? $data['Version'] : '',
                'active'  => in_array($file, $active, true),
            );
        }
    }
    $theme = wp_get_theme();
    return array(
        'site_url'   => home_url('/'),
        'site_title' => get_bloginfo('name'),
        'wordpress'  => get_bloginfo('version'),
        'elementor'  => cuepress_is_elementor_active(),
        'theme'      => $theme ? $theme->get('Name') : '',
        'theme_version' => $theme ? $theme->get('Version') : '',
        'plugins'    => $plugins,
        'analytics'  => array(
            'configured'     => '' !== cuepress_ga_id(),
            'measurement_id' => cuepress_ga_id(),
        ),
    );
}

function cuepress_api_get_analytics() {
    return array(
        'configured'     => '' !== cuepress_ga_id(),
        'measurement_id' => cuepress_ga_id(),
        'note'           => 'GA4 tag is output in wp_head on the front end when configured. It is not part of any Elementor template.',
    );
}

function cuepress_api_set_analytics($request) {
    if (!$request->get_param('confirm')) {
        return new WP_Error('cuepress_confirm', 'Setting site-wide analytics changes every page head. Send confirm: true only after approval.', array('status' => 400));
    }
    $id = $request->get_param('measurement_id');
    $previous = cuepress_ga_id();
    if (null === $id || '' === $id) {
        delete_option('cuepress_ga_measurement_id');
        update_option('cuepress_ga_previous_id', $previous);
        cuepress_audit('analytics_cleared', array('previous_id' => $previous));
        return array('ok' => true, 'configured' => false, 'measurement_id' => '', 'previous_id' => $previous);
    }
    $id = trim((string) $id);
    if (!cuepress_ga_valid($id)) {
        return new WP_Error('cuepress_bad_ga_id', 'Send a GA4 measurement ID like G-XXXXXXXXXX.', array('status' => 400));
    }
    update_option('cuepress_ga_measurement_id', $id);
    update_option('cuepress_ga_previous_id', $previous);
    cuepress_audit('analytics_set', array('measurement_id' => $id, 'previous_id' => $previous));
    return array('ok' => true, 'configured' => true, 'measurement_id' => $id, 'previous_id' => $previous);
}
