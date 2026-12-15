<?php
/**
 * Agent token auth + audit log.
 *
 * The token is never stored in plain text. Only its SHA-256 hash lives in
 * the options table. The plain token is shown once, in wp-admin, when it is
 * generated. Treat it like a password: give it to Muse, never commit it.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Generate a new agent token, store only its hash, return the plain token.
 */
function cuepress_generate_token() {
    $token = bin2hex(random_bytes(32));
    update_option('cuepress_token_hash', hash('sha256', $token));
    cuepress_audit('token_generated', array());
    return $token;
}

function cuepress_has_token() {
    $hash = get_option('cuepress_token_hash', '');
    return is_string($hash) && '' !== $hash;
}

/**
 * Agent-only draft preview token, v1.0.3.
 *
 * This is a SEPARATE token from the agent Bearer token, with a much
 * narrower scope: it only lets an anonymous browser view a NetSwagger
 * draft template, so Muse can screenshot a draft without a WordPress
 * login. It does not grant wp-admin, editing, applying, or plugin
 * upload. It is stored only as a SHA-256 hash, like the agent token.
 * The plain token is returned once when generated, and must be kept
 * out of chat, files, and memory except for the transient browser
 * request that actually opens the preview.
 */
function cuepress_generate_preview_token() {
    $token = bin2hex(random_bytes(32));
    update_option('cuepress_preview_token_hash', hash('sha256', $token));
    cuepress_audit('preview_token_generated', array());
    return $token;
}

function cuepress_has_preview_token() {
    $hash = get_option('cuepress_preview_token_hash', '');
    return is_string($hash) && '' !== $hash;
}

function cuepress_agent_preview_valid() {
    if (!isset($_GET['agent_preview']) || !is_string($_GET['agent_preview'])) {
        return false;
    }
    $stored = get_option('cuepress_preview_token_hash', '');
    if (!is_string($stored) || '' === $stored) {
        return false;
    }
    $token = trim($_GET['agent_preview']);
    if ('' === $token) {
        return false;
    }
    return hash_equals($stored, hash('sha256', $token));
}

function cuepress_is_cuepress_draft($post_id) {
    return '' !== get_post_meta($post_id, '_cuepress_source_page_id', true)
        || '' !== get_post_meta($post_id, '_cuepress_source_library_id', true);
}

/**
 * Extract a Bearer / X-CuePress-Token token from a REST request.
 */
function cuepress_request_token($request) {
    $auth = $request->get_header('authorization');
    if (is_string($auth) && 0 === stripos($auth, 'Bearer ')) {
        return trim(substr($auth, 7));
    }
    $header = $request->get_header('x-netswagger-token');
    if (is_string($header) && '' !== $header) {
        return trim($header);
    }
    return '';
}

/**
 * REST permission callback for agent routes.
 */
function cuepress_agent_permission($request) {
    $stored = get_option('cuepress_token_hash', '');
    if (!is_string($stored) || '' === $stored) {
        return new WP_Error('cuepress_no_token', 'No agent token has been generated on this site yet. Generate one under Settings > CuePress.', array('status' => 401));
    }
    $token = cuepress_request_token($request);
    if ('' === $token || !hash_equals($stored, hash('sha256', $token))) {
        return new WP_Error('cuepress_forbidden', 'Invalid agent token.', array('status' => 403));
    }
    return true;
}

/**
 * Append one audit entry. Capped at 300 entries so the option cannot grow
 * without bound. Templates also carry their own status/history in post meta.
 */
function cuepress_audit($action, $data = array()) {
    $log = get_option('cuepress_audit_log', array());
    if (!is_array($log)) {
        $log = array();
    }
    $log[] = array(
        'time'   => current_time('mysql'),
        'ts'     => time(),
        'action' => sanitize_key($action),
        'data'   => $data,
    );
    if (count($log) > 300) {
        $log = array_slice($log, -300);
    }
    update_option('cuepress_audit_log', $log);
}

function cuepress_get_audit_log() {
    $log = get_option('cuepress_audit_log', array());
    return is_array($log) ? array_reverse($log) : array();
}
