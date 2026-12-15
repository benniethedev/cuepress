<?php
/**
 * Elementor helpers: read / validate / write _elementor_data, diff trees,
 * regenerate Elementor CSS, and build preview links.
 *
 * Elementor stores page content as a JSON string in the _elementor_data
 * post meta. We always store that same format (a JSON string, not a PHP
 * array serialised by WordPress), so Elementor keeps reading it normally.
 */

if (!defined('ABSPATH')) {
    exit;
}

function cuepress_is_elementor_active() {
    return class_exists('\Elementor\Plugin');
}

/**
 * Return the Elementor tree for a post as a PHP array (empty array if none).
 */
function cuepress_get_elementor_data($post_id) {
    $raw = get_post_meta($post_id, '_elementor_data', true);
    if (is_array($raw)) {
        return $raw;
    }
    if (is_string($raw) && '' !== $raw) {
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }
    return array();
}

function cuepress_get_page_settings($post_id) {
    $settings = get_post_meta($post_id, '_elementor_page_settings', true);
    return is_array($settings) ? $settings : array();
}

/**
 * Validate an Elementor tree. Structure only: every node needs a unique
 * string id, a known elType, an array of settings, and an array of children.
 * Content inside settings (HTML, text, image data) is the client's own copy
 * and is not stripped here; the agent is expected to use only approved copy.
 */
function cuepress_validate_elementor_data($data) {
    if (!is_array($data)) {
        return new WP_Error('cuepress_bad_json', 'Elementor data must be a JSON array of elements.', array('status' => 400));
    }
    $ids = array();
    $allowed_types = array('section', 'column', 'widget', 'container');
    $walk = function ($nodes) use (&$walk, &$ids, $allowed_types) {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                return new WP_Error('cuepress_bad_json', 'Every Elementor element must be an object.', array('status' => 400));
            }
            if (empty($node['id']) || !is_string($node['id'])) {
                return new WP_Error('cuepress_bad_json', 'Every Elementor element needs a string id.', array('status' => 400));
            }
            if (isset($ids[$node['id']])) {
                return new WP_Error('cuepress_bad_json', 'Duplicate Elementor element id: ' . $node['id'], array('status' => 400));
            }
            $ids[$node['id']] = true;
            if (empty($node['elType']) || !in_array($node['elType'], $allowed_types, true)) {
                return new WP_Error('cuepress_bad_json', 'Elementor element ' . $node['id'] . ' has an unknown elType.', array('status' => 400));
            }
            if (isset($node['settings']) && !is_array($node['settings'])) {
                return new WP_Error('cuepress_bad_json', 'Elementor element ' . $node['id'] . ' settings must be an object.', array('status' => 400));
            }
            if (isset($node['elements'])) {
                if (!is_array($node['elements'])) {
                    return new WP_Error('cuepress_bad_json', 'Elementor element ' . $node['id'] . ' elements must be an array.', array('status' => 400));
                }
                $err = $walk($node['elements']);
                if (is_wp_error($err)) {
                    return $err;
                }
            }
        }
        return true;
    };
    $result = $walk($data);
    return is_wp_error($result) ? $result : true;
}

/**
 * Write an Elementor tree + optional page settings, then regenerate CSS.
 *
 * wp_slash is required here, and is the fix for a real v1.0.0 bug found
 * live on a client site: WordPress unslashes meta values on save, so a plain
 * wp_json_encode string loses its escaped quotes and becomes invalid
 * JSON. Any widget whose HTML contained an attribute (class=, href=,
 * style=) therefore read back as an empty template. wp_slash preserves
 * the escapes through the unslash step. After saving, verify the data
 * reads back; a silent empty template is never acceptable.
 */
function cuepress_set_elementor_data($post_id, $data, $page_settings = null) {
    $valid = cuepress_validate_elementor_data($data);
    if (is_wp_error($valid)) {
        return $valid;
    }
    update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data)));
    update_post_meta($post_id, '_elementor_edit_mode', 'builder');
    if (is_array($page_settings)) {
        update_post_meta($post_id, '_elementor_page_settings', $page_settings);
    }
    cuepress_regenerate_css($post_id);
    if (!empty($data)) {
        $read_back = cuepress_get_elementor_data($post_id);
        if (empty($read_back)) {
            return new WP_Error('cuepress_save_failed', 'Elementor data did not read back after saving. The template was not changed.', array('status' => 500));
        }
    }
    return true;
}

/**
 * Best-effort Elementor CSS regeneration + cache clear. Never fatal: if
 * Elementor is not active, or its internal API changes, the data is still
 * saved and the next Elementor save / cache clear will rebuild the CSS.
 */
function cuepress_regenerate_css($post_id) {
    try {
        if (!cuepress_is_elementor_active()) {
            return;
        }
        $plugin = \Elementor\Plugin::$instance;
        if (isset($plugin->files_manager) && method_exists($plugin->files_manager, 'clear_cache')) {
            $plugin->files_manager->clear_cache();
        }
        if (class_exists('\Elementor\Core\Files\CSS\Post')) {
            $css = new \Elementor\Core\Files\CSS\Post($post_id);
            if (method_exists($css, 'update')) {
                $css->update();
            }
        }
    } catch (Throwable $e) {
        // CSS regeneration is best-effort; the saved data is still valid.
        return;
    }
}

/**
 * Flatten a tree to id => summary, for diffs and for cheap page summaries.
 */
function cuepress_flatten_elementor_data($data, $path = '') {
    $flat = array();
    foreach ((array) $data as $node) {
        if (!is_array($node) || empty($node['id'])) {
            continue;
        }
        $settings = isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : array();
        $text = '';
        foreach (array('editor', 'title', 'text', 'html', 'heading', 'label') as $key) {
            if (!empty($settings[$key]) && is_string($settings[$key])) {
                $text = $settings[$key];
                break;
            }
        }
        $flat[$node['id']] = array(
            'path'    => $path,
            'elType'  => isset($node['elType']) ? $node['elType'] : '',
            'widget'  => isset($node['widgetType']) ? $node['widgetType'] : '',
            'text'    => wp_strip_all_tags($text),
            'snippet' => mb_substr(wp_strip_all_tags($text), 0, 200),
        );
        if (!empty($node['elements']) && is_array($node['elements'])) {
            $child_path = $path ? $path . ' > ' . $node['id'] : $node['id'];
            $flat = array_merge($flat, cuepress_flatten_elementor_data($node['elements'], $child_path));
        }
    }
    return $flat;
}

/**
 * Diff two trees: added, removed, and changed (text) elements, by id.
 */
function cuepress_diff_elementor_data($before, $after) {
    $a = cuepress_flatten_elementor_data($before);
    $b = cuepress_flatten_elementor_data($after);
    $added = array();
    $removed = array();
    $changed = array();
    foreach ($b as $id => $node) {
        if (!isset($a[$id])) {
            $added[] = $node + array('id' => $id);
        } elseif ($a[$id]['snippet'] !== $node['snippet'] || $a[$id]['widget'] !== $node['widget']) {
            $changed[] = array(
                'id'     => $id,
                'widget' => $node['widget'],
                'before' => $a[$id]['snippet'],
                'after'  => $node['snippet'],
            );
        }
    }
    foreach ($a as $id => $node) {
        if (!isset($b[$id])) {
            $removed[] = $node + array('id' => $id);
        }
    }
    return array('added' => $added, 'removed' => $removed, 'changed' => $changed);
}

function cuepress_template_preview_url($template) {
    return add_query_arg('elementor_library', $template->post_name, home_url('/'));
}

/**
 * Agent-only draft preview, v1.0.3.
 *
 * When ?agent_preview=<token> is present and matches the stored hash,
 * a single Elementor library query is allowed to include pending/draft
 * posts, so the draft template renders without a WordPress login.
 * Scope is deliberately narrow:
 * - Only elementor_library single queries are affected, and only for
 *   the main query.
 * - Pending/draft posts that are NOT CuePress drafts are stripped
 *   in posts_results, so the token cannot be used to view other
 *   people's unpublished library templates.
 * - No capability is granted: no wp-admin, no editing, no apply, no
 *   upload. The token only changes which posts the main query can
 *   return for that one request.
 * - Preview responses send noindex/nofollow and no-referrer, so the
 *   token cannot leak to an external site via a Learn More click, and
 *   search engines are told not to index the preview.
 * - Every preview view is audited, without the token value.
 * The normal preview URL without agent_preview is unchanged, and
 * still requires a login.
 */
/**
 * v1.0.4 fix: agent_preview must be a registered public query var,
 * otherwise WordPress canonical redirect strips it on the first load,
 * the second load has no token, the pending draft becomes a 404, and
 * the site redirects that 404 to the homepage. The first browser
 * attempt proved this: audit logged agent_preview_view for template
 * 3894, yet the browser ended at the homepage with the parameters
 * removed. Registering the var and disabling canonical redirect for
 * valid previews stops that strip.
 */
add_filter('query_vars', 'cuepress_agent_preview_query_vars');
function cuepress_agent_preview_query_vars($vars) {
    $vars[] = 'agent_preview';
    return $vars;
}

add_filter('redirect_canonical', 'cuepress_agent_preview_redirect_canonical', 10, 2);
function cuepress_agent_preview_redirect_canonical($redirect_url, $requested_url) {
    if (cuepress_agent_preview_valid()) {
        return false;
    }
    return $redirect_url;
}

add_action('pre_get_posts', 'cuepress_agent_preview_pre_get_posts');
function cuepress_agent_preview_pre_get_posts($query) {
    if (!cuepress_agent_preview_valid()) {
        return;
    }
    if (!$query->is_main_query()) {
        return;
    }
    // v1.0.5: library single views redirect to home for anonymous
    // browsers (Elementor library templates are not meant to be visited
    // directly), even when WordPress finds the post. Draft pages do not
    // get that redirect, so page-clone previews are the reliable
    // screenshot route. Allow both post types here.
    $post_type = $query->get('post_type');
    $is_library = $query->is_singular('elementor_library')
        || '' !== $query->get('elementor_library')
        || 'elementor_library' === $post_type;
    $is_page = $query->is_singular('page')
        || 'page' === $post_type
        || '' !== $query->get('page_id')
        || '' !== $query->get('pagename');
    if (!$is_library && !$is_page) {
        return;
    }
    $query->set('post_status', array('publish', 'pending', 'draft'));
}

add_filter('posts_results', 'cuepress_agent_preview_posts_results', 10, 2);
function cuepress_agent_preview_posts_results($posts, $query) {
    if (!cuepress_agent_preview_valid() || !$query->is_main_query()) {
        return $posts;
    }
    $out = array();
    foreach ((array) $posts as $post) {
        if (in_array($post->post_status, array('pending', 'draft', 'private'), true)) {
            // Allow NetSwagger draft templates, and draft pages created
            // as previews for a NetSwagger template (v1.0.5 page clones).
            // Strip any other unpublished post, library or page.
            $is_preview_page = '' !== get_post_meta($post->ID, '_cuepress_preview_for_template', true);
            if ('elementor_library' === $post->post_type && !cuepress_is_cuepress_draft($post->ID)) {
                continue;
            }
            if ('page' === $post->post_type && !$is_preview_page) {
                continue;
            }
        }
        $out[] = $post;
    }
    return $out;
}

add_action('send_headers', 'cuepress_agent_preview_headers');
function cuepress_agent_preview_headers() {
    if (!cuepress_agent_preview_valid()) {
        return;
    }
    header('X-Robots-Tag: noindex, nofollow', true);
    header('Referrer-Policy: no-referrer', true);
}

add_action('template_redirect', 'cuepress_agent_preview_template_redirect');
function cuepress_agent_preview_template_redirect() {
    if (!cuepress_agent_preview_valid() || !(is_singular('elementor_library') || is_singular('page'))) {
        return;
    }
    $post_id = get_queried_object_id();
    if ($post_id) {
        cuepress_audit('agent_preview_view', array('template_id' => $post_id));
    }
}

function cuepress_template_summary($template) {
    $source_id = (int) get_post_meta($template->ID, '_cuepress_source_page_id', true);
    $source = $source_id ? get_post($source_id) : null;
    $library_id = (int) get_post_meta($template->ID, '_cuepress_source_library_id', true);
    $library = $library_id ? get_post($library_id) : null;
    $source_type = $library_id ? 'library' : 'page';
    return array(
        'id'               => $template->ID,
        'title'            => $template->post_title,
        'slug'             => $template->post_name,
        'status'           => get_post_meta($template->ID, '_cuepress_status', true) ?: 'pending',
        'source_type'      => $source_type,
        'source_page_id'   => $source_id,
        'source_page'      => $source ? $source->post_title : null,
        'source_permalink' => $source ? get_permalink($source_id) : null,
        'source_library_id' => $library_id,
        'source_library'   => $library ? $library->post_title : null,
        'source_library_slug' => $library ? $library->post_name : null,
        'request'          => get_post_meta($template->ID, '_cuepress_request_label', true),
        'created'          => $template->post_date,
        'applied_at'       => get_post_meta($template->ID, '_cuepress_applied_at', true),
        'preview_url'      => cuepress_template_preview_url($template),
        'edit_url'         => admin_url('post.php?post=' . $template->ID . '&action=edit'),
    );
}
