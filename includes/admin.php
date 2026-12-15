<?php
/**
 * wp-admin: Settings > CuePress.
 *
 * This is the human side of the same workflow the API provides:
 * generate the agent token, see pending templates, approve / apply /
 * roll back a template, and manage GitHub self-updates. Applying from
 * here uses the same backup + apply code path as the API.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', 'cuepress_admin_menu');

function cuepress_admin_menu() {
    add_options_page(
        'CuePress',
        'CuePress',
        'manage_options',
        'netswagger-agent',
        'cuepress_admin_page'
    );
}

function cuepress_admin_page() {
    if (!current_user_can('manage_options')) {
        wp_die('You do not have permission to view this page.');
    }

    $message = '';
    // Token generation / GitHub settings / template actions, all nonce-checked.
    if (isset($_POST['cuepress_action']) && check_admin_referer('cuepress_admin')) {
        $action = sanitize_key($_POST['cuepress_action']);
        if ('generate_token' === $action) {
            $token = cuepress_generate_token();
            set_transient('cuepress_token_once', $token, 300);
            $message = 'New agent token generated. Copy it now, it will not be shown again.';
        } elseif ('generate_preview_token' === $action) {
            $token = cuepress_generate_preview_token();
            set_transient('cuepress_preview_token_once', $token, 300);
            $message = 'New agent preview token generated. Copy it now, it will not be shown again. It only views NetSwagger draft templates, it does not grant wp-admin or editing.';
        } elseif ('clear_preview_token' === $action) {
            delete_option('cuepress_preview_token_hash');
            cuepress_audit('preview_token_revoked', array());
            $message = 'Agent preview token revoked. Old preview URLs with that token will no longer work.';
        } elseif ('save_github' === $action) {
            update_option('cuepress_github_repo', sanitize_text_field($_POST['cuepress_github_repo']));
            update_option('cuepress_github_branch', sanitize_text_field($_POST['cuepress_github_branch']));
            if (isset($_POST['cuepress_github_token']) && '' !== $_POST['cuepress_github_token']) {
                update_option('cuepress_github_token', sanitize_text_field($_POST['cuepress_github_token']));
            }
            update_option('cuepress_auto_update', isset($_POST['cuepress_auto_update']) ? '1' : '0');
            $message = 'GitHub settings saved.';
        } elseif ('check_update' === $action) {
            $result = cuepress_check_for_update(false);
            $message = is_wp_error($result) ? 'Update check failed: ' . $result->get_error_message() : 'Latest commit: ' . substr($result['latest_sha'], 0, 7) . '. ' . $result['note'];
        } elseif ('update_now' === $action) {
            $result = cuepress_check_for_update(true);
            $message = is_wp_error($result) ? 'Update failed: ' . $result->get_error_message() : 'Plugin updated to the latest commit.';
        } elseif (in_array($action, array('apply_template', 'rollback_template'), true)) {
            $template_id = (int) $_POST['template_id'];
            $template = get_post($template_id);
            if ($template && 'elementor_library' === $template->post_type) {
                $draft_source = function_exists('cuepress_draft_source') ? cuepress_draft_source($template) : array('type' => 'page', 'id' => (int) get_post_meta($template_id, '_cuepress_source_page_id', true));
                $source_id = $draft_source['id'];
                if ('apply_template' === $action) {
                    update_post_meta($template_id, '_cuepress_backup_elementor_data', wp_slash(wp_json_encode(cuepress_get_elementor_data($source_id))));
                    update_post_meta($template_id, '_cuepress_backup_page_settings', cuepress_get_page_settings($source_id));
                    update_post_meta($template_id, '_cuepress_backup_at', current_time('mysql'));
                    $saved = cuepress_set_elementor_data($source_id, cuepress_get_elementor_data($template_id), cuepress_get_page_settings($template_id));
                    if (is_wp_error($saved)) {
                        $message = 'Apply failed: ' . $saved->get_error_message();
                    } else {
                        update_post_meta($template_id, '_cuepress_status', 'applied');
                        update_post_meta($template_id, '_cuepress_applied_at', current_time('mysql'));
                        cuepress_audit('template_applied_admin', array('template_id' => $template_id, 'page_id' => $source_id));
                        $message = 'Template applied to the live page. A rollback backup is stored on the template.';
                    }
                } else {
                    $backup = get_post_meta($template_id, '_cuepress_backup_elementor_data', true);
                    $data = json_decode($backup, true);
                    if (is_array($data)) {
                        cuepress_set_elementor_data($source_id, $data, null);
                        $backup_settings = get_post_meta($template_id, '_cuepress_backup_page_settings', true);
                        if (is_array($backup_settings)) {
                            update_post_meta($source_id, '_elementor_page_settings', $backup_settings);
                            cuepress_regenerate_css($source_id);
                        }
                        update_post_meta($template_id, '_cuepress_status', 'rolled_back');
                        cuepress_audit('template_rolled_back_admin', array('template_id' => $template_id, 'page_id' => $source_id));
                        $message = 'Live page rolled back to its pre-apply version.';
                    } else {
                        $message = 'No rollback backup is stored on this template.';
                    }
                }
            }
        }
    }

    $token_once = get_transient('cuepress_token_once');
    if ($token_once) {
        delete_transient('cuepress_token_once');
    }
    $preview_token_once = get_transient('cuepress_preview_token_once');
    if ($preview_token_once) {
        delete_transient('cuepress_preview_token_once');
    }
    $templates = get_posts(array(
        'post_type'      => 'elementor_library',
        'posts_per_page' => 50,
        'post_status'    => 'any',
        'meta_query'     => array(
            'relation' => 'OR',
            array('key' => '_cuepress_source_page_id', 'compare' => 'EXISTS'),
            array('key' => '_cuepress_source_library_id', 'compare' => 'EXISTS'),
        ),
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ));
    ?>
    <div class="wrap">
        <h1>CuePress</h1>
        <p>Maintenance bridge for Elementor sites. Muse works in templates, never directly on live pages, and applies a template only after approval. The live page keeps its ID, slug, URL and status.</p>
        <?php if ($message) : ?><div class="notice notice-success"><p><?php echo esc_html($message); ?></p></div><?php endif; ?>
        <?php if ($token_once) : ?>
            <div class="notice notice-warning"><p><strong>Agent token (copy now, shown once):</strong></p><p><code style="word-break:break-all;"><?php echo esc_html($token_once); ?></code></p><p>Give this token and this site URL to Muse. It is stored on this site only as a hash.</p></div>
        <?php endif; ?>

        <h2>Agent connection</h2>
        <p>Token configured: <strong><?php echo cuepress_has_token() ? 'Yes' : 'No'; ?></strong> &nbsp;|&nbsp; REST base: <code><?php echo esc_html(rest_url(CUEPRESS_REST_NS)); ?></code></p>
        <p>Auth header: <code>Authorization: Bearer &lt;token&gt;</code> or <code>X-CuePress-Token: &lt;token&gt;</code></p>
        <form method="post"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="generate_token" /><input type="submit" class="button button-primary" value="<?php echo cuepress_has_token() ? 'Regenerate token (old token stops working)' : 'Generate agent token'; ?>" /></form>

        <h2>Agent-only draft preview</h2>
        <p>Preview token configured: <strong><?php echo cuepress_has_preview_token() ? 'Yes' : 'No'; ?></strong></p>
        <p>Use it only as <code>?elementor_library=&lt;draft-slug&gt;&amp;agent_preview=&lt;token&gt;</code> on a NetSwagger draft template. It views that draft without a WordPress login, so Muse can screenshot it. It does not grant wp-admin, editing, applying, or uploading, it only views CuePress drafts, preview responses are noindex with no-referrer, and you can revoke it at any time below. Do not use the example token from chat, generate a fresh one here or via the API.</p>
        <?php if ($preview_token_once) : ?>
            <div class="notice notice-warning"><p><strong>Agent preview token (copy now, shown once):</strong></p><p><code style="word-break:break-all;"><?php echo esc_html($preview_token_once); ?></code></p><p>Give this token to Muse only for preview screenshots. It is stored on this site only as a hash.</p></div>
        <?php endif; ?>
        <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="generate_preview_token" /><input type="submit" class="button button-primary" value="<?php echo cuepress_has_preview_token() ? 'Regenerate preview token (old preview URLs stop working)' : 'Generate preview token'; ?>" /></form>
        <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="clear_preview_token" /><input type="submit" class="button" value="Revoke preview token" /></form>

        <h2>Self-update from GitHub</h2>
        <p>Push to GitHub, then this site pulls the same code. No Vercel, no middle server. The plugin checks twice daily when auto-update is on, and Muse can also trigger <code>POST /cuepress/v1/update</code> with the agent token right after a push.</p>
        <form method="post">
            <?php wp_nonce_field('cuepress_admin'); ?>
            <table class="form-table">
                <tr><th>GitHub repo</th><td><input type="text" name="cuepress_github_repo" value="<?php echo esc_attr(cuepress_github_repo()); ?>" class="regular-text" /></td></tr>
                <tr><th>Branch</th><td><input type="text" name="cuepress_github_branch" value="<?php echo esc_attr(cuepress_github_branch()); ?>" class="regular-text" /></td></tr>
                <tr><th>GitHub token</th><td><input type="password" name="cuepress_github_token" value="" class="regular-text" placeholder="Leave blank to keep the saved token" /><p class="description">Needed for a private repo. Use a fine-grained token with contents:read only.</p></td></tr>
                <tr><th>Auto-update</th><td><label><input type="checkbox" name="cuepress_auto_update" value="1" <?php checked('1', get_option('cuepress_auto_update', '1')); ?> /> Install new commits automatically on the twice-daily check</label></td></tr>
            </table>
            <input type="hidden" name="cuepress_action" value="save_github" /><input type="submit" class="button" value="Save GitHub settings" />
        </form>
        <p>Installed commit: <code><?php echo esc_html(substr(get_option('cuepress_installed_sha', ''), 0, 7) ?: 'not recorded yet'); ?></code> &nbsp;|&nbsp; Last check: <?php echo esc_html(get_option('cuepress_last_update_check', 'never')); ?></p>
        <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="check_update" /><input type="submit" class="button" value="Check for update" /></form>
        <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="update_now" /><input type="submit" class="button button-primary" value="Update now" /></form>

        <h2>Template workspaces</h2>
        <?php if (!$templates) : ?><p>No NetSwagger templates yet.</p><?php else : ?>
        <table class="widefat striped"><thead><tr><th>Template</th><th>Source page</th><th>Status</th><th>Preview</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($templates as $t) : $s = cuepress_template_summary($t); ?>
            <tr>
                <td><?php echo esc_html($s['title']); ?><br /><code><?php echo esc_html($s['slug']); ?></code></td>
                <td><?php echo esc_html($s['source_page'] ?: ($s['source_library'] ?: $s['source_page_id'])); ?></td>
                <td><?php echo esc_html($s['status']); ?></td>
                <td><a href="<?php echo esc_url($s['preview_url']); ?>" target="_blank">Template preview</a></td>
                <td>
                    <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="apply_template" /><input type="hidden" name="template_id" value="<?php echo (int) $t->ID; ?>" /><input type="submit" class="button" value="Apply to live page" onclick="return confirm('Apply this template to the live page? A rollback backup will be stored first.');" /></form>
                    <form method="post" style="display:inline;"><?php wp_nonce_field('cuepress_admin'); ?><input type="hidden" name="cuepress_action" value="rollback_template" /><input type="hidden" name="template_id" value="<?php echo (int) $t->ID; ?>" /><input type="submit" class="button" value="Rollback" /></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>

        <h2>Recent activity</h2>
        <?php $log = array_slice(cuepress_get_audit_log(), 0, 50); ?>
        <?php if (!$log) : ?><p>No activity yet.</p><?php else : ?>
        <table class="widefat striped"><thead><tr><th>Time</th><th>Action</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($log as $entry) : ?><tr><td><?php echo esc_html($entry['time']); ?></td><td><?php echo esc_html($entry['action']); ?></td><td><code><?php echo esc_html(wp_json_encode($entry['data'])); ?></code></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
    </div>
    <?php
}
