<?php
/**
 * MCP protocol wrapper over the existing REST API.
 *
 * This is not a second admin system. It is a JSON-RPC 2.0 front end
 * (initialize, tools/list, tools/call, ping) that reuses the same
 * agent-token permission as every other route, and the same audited
 * functions underneath. An MCP client therefore gets the same
 * safeguards: no live page write without a template apply, no
 * site-wide analytics change without confirm: true.
 *
 * v1.1 scope: read tools, template tools, site tools, analytics tools.
 * Deliberately NOT included yet: user management, plugin/theme
 * installation beyond the existing plugin-upload route, database
 * access, and arbitrary option writes. Those stay human-gated until
 * they get their own confirm + audit + rollback design.
 */

if (!defined('ABSPATH')) {
    exit;
}

function cuepress_mcp_tools() {
    return array(
        array('name' => 'health', 'description' => 'Plugin, WordPress and Elementor versions, and whether tokens are configured.', 'inputSchema' => array('type' => 'object', 'properties' => array())),
        array('name' => 'list_pages', 'description' => 'List pages with Elementor element counts and pending templates.', 'inputSchema' => array('type' => 'object', 'properties' => array('search' => array('type' => 'string')))),
        array('name' => 'get_page', 'description' => 'Get a page, with summary elements or full Elementor data.', 'inputSchema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer'), 'summary' => array('type' => 'boolean')), 'required' => array('id'))),
        array('name' => 'list_templates', 'description' => 'List NetSwagger draft templates only, never original library templates directly.', 'inputSchema' => array('type' => 'object', 'properties' => array())),
        array('name' => 'get_template', 'description' => 'Get a NetSwagger draft template with Elementor data.', 'inputSchema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer')), 'required' => array('id'))),
        array('name' => 'get_site', 'description' => 'Site title, WordPress version, theme, plugins, and analytics configuration.', 'inputSchema' => array('type' => 'object', 'properties' => array())),
        array('name' => 'get_analytics', 'description' => 'Whether a GA4 measurement ID is configured for site-wide wp_head output.', 'inputSchema' => array('type' => 'object', 'properties' => array())),
        array('name' => 'set_analytics', 'description' => 'Set or clear the GA4 measurement ID site-wide. Requires confirm: true. Audited, previous value stored.', 'inputSchema' => array('type' => 'object', 'properties' => array('measurement_id' => array('type' => 'string'), 'confirm' => array('type' => 'boolean')), 'required' => array('confirm'))),
        array('name' => 'audit', 'description' => 'Recent audited agent actions, newest first.', 'inputSchema' => array('type' => 'object', 'properties' => array())),
    );
}

function cuepress_mcp_text($data) {
    return array(array('type' => 'text', 'text' => wp_json_encode($data)));
}

function cuepress_mcp_handle($request) {
    $body = $request->get_json_params();
    if (!is_array($body)) {
        $body = array();
    }
    $id = isset($body['id']) ? $body['id'] : null;
    $method = isset($body['method']) ? (string) $body['method'] : '';
    $params = isset($body['params']) && is_array($body['params']) ? $body['params'] : array();

    $result = null;
    $error = null;

    if ('initialize' === $method) {
        $result = array(
            'protocolVersion' => '2024-11-05',
            'capabilities'    => array('tools' => array()),
            'serverInfo'      => array('name' => 'cuepress', 'version' => CUEPRESS_VERSION),
        );
    } elseif ('notifications/initialized' === $method || 'ping' === $method) {
        $result = array();
    } elseif ('tools/list' === $method) {
        $result = array('tools' => cuepress_mcp_tools());
    } elseif ('tools/call' === $method) {
        $name = isset($params['name']) ? (string) $params['name'] : '';
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
        $call = cuepress_mcp_call($name, $args);
        if (is_wp_error($call)) {
            $result = array('content' => cuepress_mcp_text(array('error' => $call->get_error_message())), 'isError' => true);
        } else {
            $result = array('content' => cuepress_mcp_text($call), 'isError' => false);
        }
    } else {
        $error = array('code' => -32601, 'message' => 'Method not found: ' . $method);
    }

    $out = array('jsonrpc' => '2.0', 'id' => $id);
    if (null !== $error) {
        $out['error'] = $error;
    } else {
        $out['result'] = $result;
    }
    return $out;
}

function cuepress_mcp_call($name, $args) {
    switch ($name) {
        case 'health':
            return cuepress_api_health();
        case 'list_pages':
            $pages = get_posts(array(
                'post_type'      => 'page',
                'posts_per_page' => 100,
                'post_status'    => array('publish', 'draft', 'private'),
                's'              => isset($args['search']) ? sanitize_text_field($args['search']) : '',
                'orderby'        => 'modified',
                'order'          => 'DESC',
            ));
            $out = array();
            foreach ($pages as $page) {
                $data = cuepress_get_elementor_data($page->ID);
                $out[] = array(
                    'id'            => $page->ID,
                    'title'         => $page->post_title,
                    'slug'          => $page->post_name,
                    'status'        => $page->post_status,
                    'permalink'     => get_permalink($page->ID),
                    'has_elementor' => !empty($data),
                    'element_count' => count(cuepress_flatten_elementor_data($data)),
                );
            }
            return array('pages' => $out);
        case 'get_page':
            if (empty($args['id'])) {
                return new WP_Error('cuepress_bad_args', 'id is required.');
            }
            $page = get_post((int) $args['id']);
            if (!$page || 'page' !== $page->post_type) {
                return new WP_Error('cuepress_not_found', 'Page not found.');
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
            if (!empty($args['summary'])) {
                $out['elements'] = array_values(cuepress_flatten_elementor_data($data));
            } else {
                $out['elementor_data'] = $data;
            }
            return $out;
        case 'list_templates':
            return cuepress_api_list_templates();
        case 'get_template':
            if (empty($args['id'])) {
                return new WP_Error('cuepress_bad_args', 'id is required.');
            }
            $template = cuepress_get_cuepress_template((int) $args['id']);
            if (!$template) {
                return new WP_Error('cuepress_not_found', 'Template not found.');
            }
            $summary = cuepress_template_summary($template);
            $summary['elementor_data'] = cuepress_get_elementor_data($template->ID);
            $summary['page_settings'] = cuepress_get_page_settings($template->ID);
            return $summary;
        case 'get_site':
            return cuepress_api_site();
        case 'get_analytics':
            return cuepress_api_get_analytics();
        case 'set_analytics':
            if (empty($args['confirm'])) {
                return new WP_Error('cuepress_confirm', 'Setting site-wide analytics changes every page head. Send confirm: true only after approval.');
            }
            $req = new WP_REST_Request('POST', '/cuepress/v1/site/analytics');
            $req->set_param('confirm', true);
            if (array_key_exists('measurement_id', $args)) {
                $req->set_param('measurement_id', $args['measurement_id']);
            }
            return cuepress_api_set_analytics($req);
        case 'audit':
            return array('audit' => cuepress_get_audit_log());
        default:
            return new WP_Error('cuepress_unknown_tool', 'Unknown tool: ' . $name);
    }
}
