<?php
/**
 * REST API: cuepress/v1
 *
 * Design rule, enforced here and nowhere else by convention:
 * there is NO endpoint that writes to a live page directly. The agent can
 * only create and edit Elementor templates, upload assets, and, with an
 * explicit confirm flag, apply an approved template to its source page.
 * Applying keeps the live page's ID, slug, URL and status, and stores a
 * rollback backup first. Publishing is therefore always a deliberate,
 * audited, reversible step, never a side effect of editing.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'cuepress_register_routes');

function cuepress_register_routes() {
    $agent = 'cuepress_agent_permission';

    register_rest_route(CUEPRESS_REST_NS, '/health', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_health',
        'permission_callback' => '__return_true',
    ));

    register_rest_route(CUEPRESS_REST_NS, '/pages', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_list_pages',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/pages/(?P<id>\d+)', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_get_page',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_list_templates',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/from-page', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_template_from_page',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/from-library', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_template_from_library',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_get_template',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)/json', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_update_template_json',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)/diff', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_template_diff',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)/preview-page', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_template_preview_page',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)/apply', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_apply_template',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/templates/(?P<id>\d+)/rollback', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_rollback_template',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/assets', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_upload_asset',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/audit', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_audit',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/update', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_update',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/plugin-upload', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_plugin_upload',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/preview-token', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_preview_token_generate',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/preview-token', array(
        'methods'             => 'DELETE',
        'callback'            => 'cuepress_api_preview_token_revoke',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/site', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_site',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/site/analytics', array(
        'methods'             => 'GET',
        'callback'            => 'cuepress_api_get_analytics',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/site/analytics', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_api_set_analytics',
        'permission_callback' => $agent,
    ));

    register_rest_route(CUEPRESS_REST_NS, '/mcp', array(
        'methods'             => 'POST',
        'callback'            => 'cuepress_mcp_handle',
        'permission_callback' => $agent,
    ));
}

function cuepress_api_health() {
    return array(
        'ok'              => true,
        'plugin'          => CUEPRESS_SLUG,
        'version'         => CUEPRESS_VERSION,
        'wordpress'       => get_bloginfo('version'),
        'elementor'       => cuepress_is_elementor_active(),
        'site_url'        => home_url('/'),
        'installed_sha'   => get_option('cuepress_installed_sha', ''),
        'auto_update'     => '1' === get_option('cuepress_auto_update', '1'),
        'token_configured' => cuepress_has_token(),
        'preview_token_configured' => cuepress_has_preview_token(),
        'analytics_configured' => '' !== cuepress_ga_id(),
    );
}

function cuepress_api_preview_token_generate() {
    // Returns the plain token once. It is stored only as a hash.
    // Use it only as ?agent_preview=<token> on a NetSwagger draft
    // template preview URL, and never put it in chat, files, or memory.
    $token = cuepress_generate_preview_token();
    return array(
        'ok'               => true,
        'preview_token'    => $token,
        'note'             => 'Draft-only preview token. It views NetSwagger draft templates only, does not grant wp-admin or editing, and can be revoked with DELETE /preview-token or in Settings > CuePress.',
    );
}

function cuepress_api_preview_token_revoke() {
    delete_option('cuepress_preview_token_hash');
    cuepress_audit('preview_token_revoked', array());
    return array('ok' => true);
}

function cuepress_api_list_pages($request) {
    $pages = get_posts(array(
        'post_type'      => 'page',
        'posts_per_page' => 100,
        'post_status'    => array('publish', 'draft', 'private'),
        's'              => $request->get_param('search') ? sanitize_text_field($request->get_param('search')) : '',
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ));
    $out = array();
    foreach ($pages as $page) {
        $data = cuepress_get_elementor_data($page->ID);
        $pending = get_posts(array(
            'post_type'      => 'elementor_library',
            'posts_per_page' => -1,
            'post_status'    => 'any',
            'meta_query'     => array(
                array('key' => '_cuepress_source_page_id', 'value' => $page->ID, 'compare' => '='),
                array('key' => '_cuepress_status', 'value' => 'pending', 'compare' => '='),
            ),
            'fields'         => 'ids',
        ));
        $out[] = array(
            'id'               => $page->ID,
            'title'            => $page->post_title,
            'slug'             => $page->post_name,
            'status'           => $page->post_status,
            'modified'         => $page->post_modified,
            'permalink'        => get_permalink($page->ID),
            'has_elementor'    => !empty($data),
            'element_count'    => count(cuepress_flatten_elementor_data($data)),
            'pending_templates' => count($pending),
        );
    }
    return array('pages' => $out);
}

function cuepress_api_get_page($request) {
    $page = get_post((int) $request->get_param('id'));
    if (!$page || 'page' !== $page->post_type) {
        return new WP_Error('cuepress_not_found', 'Page not found.', array('status' => 404));
    }
    $data = cuepress_get_elementor_data($page->ID);
    $out = array(
        'id'            => $page->ID,
        'title'         => $page->post_title,
        'slug'          => $page->post_name,
        'status'        => $page->post_status,
        'permalink'     => get_permalink($page->ID),
        'page_settings' => cuepress_get_page_settings($page->ID),
    );
    if ($request->get_param('summary')) {
        $out['elements'] = array_values(cuepress_flatten_elementor_data($data));
    } else {
        $out['elementor_data'] = $data;
    }
    return $out;
}

function cuepress_api_list_templates() {
    $templates = get_posts(array(
        'post_type'      => 'elementor_library',
        'posts_per_page' => 100,
        'post_status'    => 'any',
        'meta_query'     => array(
            'relation' => 'OR',
            array('key' => '_cuepress_source_page_id', 'compare' => 'EXISTS'),
            array('key' => '_cuepress_source_library_id', 'compare' => 'EXISTS'),
        ),
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ));
    $out = array();
    foreach ($templates as $template) {
        $out[] = cuepress_template_summary($template);
    }
    return array('templates' => $out);
}

function cuepress_get_cuepress_template($id) {
    $post = get_post((int) $id);
    if (!$post || 'elementor_library' !== $post->post_type) {
        return null;
    }
    $has_page = '' !== get_post_meta($post->ID, '_cuepress_source_page_id', true);
    $has_library = '' !== get_post_meta($post->ID, '_cuepress_source_library_id', true);
    if (!$has_page && !$has_library) {
        return null;
    }
    return $post;
}

/**
 * Where a draft template came from: a live page, or an existing
 * Elementor library template. Returns array('type' => 'page'|'library',
 * 'id' => int, 'post' => WP_Post|null). Library drafts are how pre-existing
 * templates, such as a client's awards carousel, become editable without
 * ever writing to the original template directly.
 */
function cuepress_draft_source($template) {
    $library_id = (int) get_post_meta($template->ID, '_cuepress_source_library_id', true);
    if ($library_id) {
        return array('type' => 'library', 'id' => $library_id, 'post' => get_post($library_id));
    }
    $page_id = (int) get_post_meta($template->ID, '_cuepress_source_page_id', true);
    return array('type' => 'page', 'id' => $page_id, 'post' => $page_id ? get_post($page_id) : null);
}

function cuepress_api_template_from_page($request) {
    $page_id = (int) $request->get_param('page_id');
    $page = get_post($page_id);
    if (!$page || 'page' !== $page->post_type || 'trash' === $page->post_status) {
        return new WP_Error('cuepress_not_found', 'Source page not found.', array('status' => 404));
    }
    $label = $request->get_param('request') ? sanitize_text_field($request->get_param('request')) : '';
    $data = cuepress_get_elementor_data($page_id);
    $settings = cuepress_get_page_settings($page_id);

    $slug = sanitize_title($page->post_name . '-ns-draft-' . gmdate('Y-m-d'));
    $template_id = wp_insert_post(array(
        'post_type'   => 'elementor_library',
        'post_title'  => $page->post_title . ' - Draft ' . gmdate('Y-m-d'),
        'post_name'   => $slug,
        'post_status' => 'draft',
        'post_author' => get_current_user_id() ? get_current_user_id() : 1,
    ), true);
    if (is_wp_error($template_id)) {
        return $template_id;
    }
    // Draft posts can share a slug in WordPress, which made two client
    // templates share one preview URL. Force a unique slug per template.
    wp_update_post(array('ID' => $template_id, 'post_name' => $slug . '-' . $template_id));
    update_post_meta($template_id, '_elementor_template_type', 'page');
    update_post_meta($template_id, '_elementor_edit_mode', 'builder');
    $saved = cuepress_set_elementor_data($template_id, $data, $settings);
    if (is_wp_error($saved)) {
        wp_delete_post($template_id, true);
        return $saved;
    }
    update_post_meta($template_id, '_cuepress_source_page_id', $page_id);
    update_post_meta($template_id, '_cuepress_request_label', $label);
    update_post_meta($template_id, '_cuepress_status', 'pending');

    $template = get_post($template_id);
    cuepress_audit('template_created', array(
        'template_id' => $template_id,
        'page_id'     => $page_id,
        'request'     => $label,
    ));
    $summary = cuepress_template_summary($template);
    $summary['note'] = 'Live page untouched. Edit this template, then use preview-page for a full-page logged-in preview, and apply only after approval.';
    return $summary;
}

function cuepress_api_template_from_library($request) {
    $library_id = (int) $request->get_param('library_id');
    $slug = $request->get_param('slug') ? sanitize_title($request->get_param('slug')) : '';
    $source = null;
    if ($library_id) {
        $source = get_post($library_id);
    } elseif ('' !== $slug) {
        $found = get_posts(array(
            'post_type'      => 'elementor_library',
            'posts_per_page' => 1,
            'post_status'    => 'any',
            'name'           => $slug,
        ));
        $source = !empty($found) ? $found[0] : null;
    }
    if (!$source || 'elementor_library' !== $source->post_type || 'trash' === $source->post_status) {
        return new WP_Error('cuepress_not_found', 'Source library template not found. Send library_id, or slug, for an existing Elementor library template.', array('status' => 404));
    }
    if ('' !== get_post_meta($source->ID, '_cuepress_source_page_id', true) || '' !== get_post_meta($source->ID, '_cuepress_source_library_id', true)) {
        return new WP_Error('cuepress_already_draft', 'That template is already a NetSwagger draft. Edit it directly by its own id instead of copying it again.', array('status' => 400));
    }
    $label = $request->get_param('request') ? sanitize_text_field($request->get_param('request')) : '';
    $data = cuepress_get_elementor_data($source->ID);
    $settings = cuepress_get_page_settings($source->ID);
    $slug_base = sanitize_title($source->post_name . '-ns-draft-' . gmdate('Y-m-d'));
    $template_id = wp_insert_post(array(
        'post_type'   => 'elementor_library',
        'post_title'  => $source->post_title . ' - Draft ' . gmdate('Y-m-d'),
        'post_name'   => $slug_base,
        'post_status' => 'draft',
        'post_author' => get_current_user_id() ? get_current_user_id() : 1,
    ), true);
    if (is_wp_error($template_id)) {
        return $template_id;
    }
    // Same slug-uniqueness rule as from-page: draft posts can share a slug.
    wp_update_post(array('ID' => $template_id, 'post_name' => $slug_base . '-' . $template_id));
    $source_type = get_post_meta($source->ID, '_elementor_template_type', true);
    update_post_meta($template_id, '_elementor_template_type', $source_type ? $source_type : 'page');
    update_post_meta($template_id, '_elementor_edit_mode', 'builder');
    $saved = cuepress_set_elementor_data($template_id, $data, $settings);
    if (is_wp_error($saved)) {
        wp_delete_post($template_id, true);
        return $saved;
    }
    update_post_meta($template_id, '_cuepress_source_library_id', $source->ID);
    update_post_meta($template_id, '_cuepress_source_type', 'library');
    update_post_meta($template_id, '_cuepress_request_label', $label);
    update_post_meta($template_id, '_cuepress_status', 'pending');
    $template = get_post($template_id);
    cuepress_audit('template_created_from_library', array(
        'template_id' => $template_id,
        'library_id'  => $source->ID,
        'request'     => $label,
    ));
    $summary = cuepress_template_summary($template);
    $summary['note'] = 'Original library template untouched. Edit this draft, preview it logged in via its template preview URL, and apply only after approval.';
    return $summary;
}

function cuepress_api_get_template($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    $summary = cuepress_template_summary($template);
    $summary['elementor_data'] = cuepress_get_elementor_data($template->ID);
    $summary['page_settings'] = cuepress_get_page_settings($template->ID);
    return $summary;
}

function cuepress_api_update_template_json($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    if ('applied' === get_post_meta($template->ID, '_cuepress_status', true)) {
        return new WP_Error('cuepress_applied', 'This template was already applied. Create a new template from the live page for further changes.', array('status' => 400));
    }
    $data = $request->get_param('elementor_data');
    if (!is_array($data)) {
        // Accept a raw JSON string as well, for clients that send one.
        $raw = $request->get_param('elementor_json');
        if (is_string($raw) && '' !== $raw) {
            $data = json_decode($raw, true);
        }
    }
    if (!is_array($data)) {
        return new WP_Error('cuepress_bad_json', 'Send elementor_data as a JSON array.', array('status' => 400));
    }
    $settings = $request->get_param('page_settings');
    $saved = cuepress_set_elementor_data($template->ID, $data, is_array($settings) ? $settings : null);
    if (is_wp_error($saved)) {
        return $saved;
    }
    update_post_meta($template->ID, '_cuepress_status', 'pending');
    cuepress_audit('template_updated', array('template_id' => $template->ID));
    $summary = cuepress_template_summary($template);
    $summary['element_count'] = count(cuepress_flatten_elementor_data($data));
    return $summary;
}

function cuepress_api_template_diff($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    $source = cuepress_draft_source($template);
    return cuepress_diff_elementor_data(
        cuepress_get_elementor_data($source['id']),
        cuepress_get_elementor_data($template->ID)
    );
}

function cuepress_api_template_preview_page($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    $source = cuepress_draft_source($template);
    // v1.0.5: library drafts also get a draft page clone. A library
    // template visited directly by an anonymous browser redirects to
    // the homepage (Elementor library templates are not meant to be
    // visited as single posts), even when WordPress finds the post.
    // A normal draft page does not get that redirect, so the page
    // clone is the reliable agent-preview screenshot route. The
    // library template itself is still untouched until apply.
    $source_id = $source['id'];
    $source = $source['post'];
    if (!$source) {
        return new WP_Error('cuepress_not_found', 'Source not found.', array('status' => 404));
    }
    $existing = get_posts(array(
        'post_type'      => 'page',
        'posts_per_page' => 1,
        'post_status'    => 'draft',
        'meta_key'       => '_cuepress_preview_for_template',
        'meta_value'     => $template->ID,
        'fields'         => 'ids',
    ));
    $data = cuepress_get_elementor_data($template->ID);
    $settings = cuepress_get_page_settings($template->ID);
    if (!empty($existing)) {
        $clone_id = (int) $existing[0];
        wp_update_post(array('ID' => $clone_id, 'post_title' => $source->post_title . ' [Preview]'));
    } else {
        $clone_id = wp_insert_post(array(
            'post_type'   => 'page',
            'post_title'  => $source->post_title . ' [Preview]',
            'post_name'   => sanitize_title($source->post_name . '-ns-preview'),
            'post_status' => 'draft',
            'post_author' => 1,
        ), true);
        if (is_wp_error($clone_id)) {
            return $clone_id;
        }
        update_post_meta($clone_id, '_cuepress_preview_for_template', $template->ID);
        update_post_meta($clone_id, '_cuepress_preview_for_page', $source_id);
    }
    $saved = cuepress_set_elementor_data($clone_id, $data, $settings);
    if (is_wp_error($saved)) {
        return $saved;
    }
    // Match the source page's template file (canvas / full-width / default).
    $source_template = get_post_meta($source_id, '_wp_page_template', true);
    if ($source_template) {
        update_post_meta($clone_id, '_wp_page_template', $source_template);
    }
    cuepress_audit('preview_page_built', array('template_id' => $template->ID, 'preview_page_id' => $clone_id));
    return array(
        'preview_page_id' => $clone_id,
        'preview_url'     => get_preview_post_link($clone_id),
        'template_preview_url' => cuepress_template_preview_url($template),
        'agent_preview_page_url' => add_query_arg(array('page_id' => $clone_id), home_url('/')),
        'note'            => 'Draft preview page, status draft, not indexed and not in navigation. Logged-in preview is preview_url. Agent preview is agent_preview_page_url plus &agent_preview=<preview-token> (generate the token separately, do not put it in this response). Delete the preview page from wp-admin when the request is done.',
    );
}

function cuepress_api_apply_template($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    if (!$request->get_param('confirm_apply')) {
        return new WP_Error('cuepress_confirm', 'Applying is irreversible without a rollback. Send confirm_apply: true only after the template has been approved.', array('status' => 400));
    }
    $source = cuepress_draft_source($template);
    $source_id = $source['id'];
    $source_post = $source['post'];
    if (!$source_post) {
        return new WP_Error('cuepress_not_found', 'Source not found.', array('status' => 404));
    }
    // Rollback backup first: the source's current data, on the draft.
    update_post_meta($template->ID, '_cuepress_backup_elementor_data', wp_slash(wp_json_encode(cuepress_get_elementor_data($source_id))));
    update_post_meta($template->ID, '_cuepress_backup_page_settings', cuepress_get_page_settings($source_id));
    update_post_meta($template->ID, '_cuepress_backup_at', current_time('mysql'));

    $data = cuepress_get_elementor_data($template->ID);
    $settings = cuepress_get_page_settings($template->ID);
    $saved = cuepress_set_elementor_data($source_id, $data, $settings);
    if (is_wp_error($saved)) {
        return $saved;
    }
    // Keep ID, slug, URL and status exactly as they were. Only the content
    // and page settings change.
    update_post_meta($template->ID, '_cuepress_status', 'applied');
    update_post_meta($template->ID, '_cuepress_applied_at', current_time('mysql'));
    cuepress_audit('template_applied', array(
        'template_id' => $template->ID,
        'source_type' => $source['type'],
        'source_id'   => $source_id,
        'approved_note' => $request->get_param('approved_note') ? sanitize_text_field($request->get_param('approved_note')) : '',
    ));
    if ('library' === $source['type']) {
        return array(
            'ok'           => true,
            'library_id'   => $source_id,
            'preview_url'  => cuepress_template_preview_url($source_post),
            'status'       => $source_post->post_status,
            'note'         => 'Library template content replaced from the approved draft. The previous version is stored on the draft for rollback.',
        );
    }
    return array(
        'ok'        => true,
        'page_id'   => $source_id,
        'permalink' => get_permalink($source_id),
        'status'    => $source_post->post_status,
        'note'      => 'Live page content replaced from the approved template. The previous version is stored on the template for rollback.',
    );
}

function cuepress_api_rollback_template($request) {
    $template = cuepress_get_cuepress_template($request->get_param('id'));
    if (!$template) {
        return new WP_Error('cuepress_not_found', 'Template not found.', array('status' => 404));
    }
    $backup = get_post_meta($template->ID, '_cuepress_backup_elementor_data', true);
    if ('' === $backup) {
        return new WP_Error('cuepress_no_backup', 'No rollback backup is stored on this template.', array('status' => 400));
    }
    $data = json_decode($backup, true);
    if (!is_array($data)) {
        return new WP_Error('cuepress_no_backup', 'Stored rollback backup is not valid JSON.', array('status' => 400));
    }
    $source = cuepress_draft_source($template);
    $source_id = $source['id'];
    // Pass null for page settings here so the template's settings do not
    // overwrite the source's; the originals are restored just below.
    $saved = cuepress_set_elementor_data($source_id, $data, null);
    $backup_settings = get_post_meta($template->ID, '_cuepress_backup_page_settings', true);
    if (is_array($backup_settings)) {
        update_post_meta($source_id, '_elementor_page_settings', $backup_settings);
        cuepress_regenerate_css($source_id);
    }
    if (is_wp_error($saved)) {
        return $saved;
    }
    update_post_meta($template->ID, '_cuepress_status', 'rolled_back');
    cuepress_audit('template_rolled_back', array('template_id' => $template->ID, 'source_type' => $source['type'], 'source_id' => $source_id));
    if ('library' === $source['type']) {
        return array('ok' => true, 'library_id' => $source_id, 'preview_url' => cuepress_template_preview_url($source['post']));
    }
    return array('ok' => true, 'page_id' => $source_id, 'permalink' => get_permalink($source_id));
}

function cuepress_api_upload_asset($request) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $filename = $request->get_param('filename') ? sanitize_file_name($request->get_param('filename')) : '';
    $data_b64 = $request->get_param('data');
    $files = $request->get_file_params();

    $allowed = array('jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf');
    if (!empty($files['file']['tmp_name']) && is_uploaded_file($files['file']['tmp_name'])) {
        $filename = sanitize_file_name($files['file']['name']);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            return new WP_Error('cuepress_bad_file', 'File type not allowed. Use jpg, png, webp, gif or pdf.', array('status' => 400));
        }
        $bits = file_get_contents($files['file']['tmp_name']);
        $upload = wp_upload_bits($filename, null, $bits);
    } elseif ('' !== $filename && is_string($data_b64) && '' !== $data_b64) {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            return new WP_Error('cuepress_bad_file', 'File type not allowed. Use jpg, png, webp, gif or pdf.', array('status' => 400));
        }
        $binary = base64_decode($data_b64, true);
        if (false === $binary || strlen($binary) > 10 * 1024 * 1024) {
            return new WP_Error('cuepress_bad_file', 'Asset data must be valid base64 and under 10 MB.', array('status' => 400));
        }
        $upload = wp_upload_bits($filename, null, $binary);
    } else {
        return new WP_Error('cuepress_bad_file', 'Send a file upload, or filename + base64 data.', array('status' => 400));
    }

    if (!empty($upload['error'])) {
        return new WP_Error('cuepress_upload_failed', $upload['error'], array('status' => 500));
    }
    $attachment_id = wp_insert_attachment(array(
        'post_mime_type' => $upload['type'],
        'post_title'     => sanitize_text_field(pathinfo($filename, PATHINFO_FILENAME)),
        'post_status'    => 'inherit',
    ), $upload['file']);
    if (is_wp_error($attachment_id)) {
        return $attachment_id;
    }
    $metadata = wp_generate_attachment_metadata($attachment_id, $upload['file']);
    wp_update_attachment_metadata($attachment_id, $metadata);
    if ($request->get_param('alt')) {
        update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($request->get_param('alt')));
    }
    cuepress_audit('asset_uploaded', array('attachment_id' => $attachment_id, 'filename' => $filename));
    return array(
        'id'       => $attachment_id,
        'url'      => $upload['url'],
        'filename' => $filename,
    );
}

function cuepress_api_audit() {
    return array('audit' => cuepress_get_audit_log());
}

function cuepress_api_update($request) {
    $check_only = (bool) $request->get_param('check_only');
    $result = cuepress_check_for_update(!$check_only);
    if (is_wp_error($result)) {
        return $result;
    }
    return $result;
}

/**
 * Direct plugin upload by the agent, added in v1.0.2 at the owner's request
 * so Muse can upgrade the plugin without a GitHub token and without a
 * manual wp-admin upload. Same backup / verify / restore checks as the
 * GitHub installer. This is full plugin code replacement, so the agent
 * token must be kept secret; it is gated by the same agent token as every
 * other write endpoint, and every upload is audited.
 */
function cuepress_api_plugin_upload($request) {
    $filename = $request->get_param('filename') ? sanitize_file_name($request->get_param('filename')) : '';
    $data_b64 = $request->get_param('data');
    $files = $request->get_file_params();
    $sha = $request->get_param('sha') ? sanitize_text_field($request->get_param('sha')) : '';

    if (!empty($files['file']['tmp_name']) && is_uploaded_file($files['file']['tmp_name'])) {
        $filename = sanitize_file_name($files['file']['name']);
        $bits = file_get_contents($files['file']['tmp_name']);
    } elseif ('' !== $filename && is_string($data_b64) && '' !== $data_b64) {
        $bits = base64_decode($data_b64, true);
    } else {
        return new WP_Error('cuepress_bad_file', 'Send a zip file upload, or filename + base64 data.', array('status' => 400));
    }
    if (false === $bits || strlen($bits) > 10 * 1024 * 1024) {
        return new WP_Error('cuepress_bad_file', 'Plugin zip must be valid data and under 10 MB.', array('status' => 400));
    }
    if ('zip' !== strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
        return new WP_Error('cuepress_bad_file', 'Plugin upload must be a .zip file.', array('status' => 400));
    }
    $zip_file = wp_tempnam('cuepress-upload.zip');
    if (!$zip_file || false === file_put_contents($zip_file, $bits)) {
        return new WP_Error('cuepress_upload_failed', 'Could not write the plugin zip to a temp file.');
    }
    $backup = cuepress_install_from_zip($zip_file, $sha, 'plugin_updated_direct');
    if (is_wp_error($backup)) {
        return $backup;
    }
    $version = '';
    $main = file_get_contents(CUEPRESS_DIR . 'cuepress.php');
    if (is_string($main) && preg_match('/^ \* Version:\s*(.+)$/m', $main, $m)) {
        $version = trim($m[1]);
    }
    return array(
        'ok'      => true,
        'version' => $version,
        'backup'  => $backup,
        'note'    => 'Plugin replaced from the agent upload. Verify version in health before further work.',
    );
}
