<?php
/**
 * Self-update from GitHub.
 *
 * Flow the user asked for:
 *   1. Push plugin changes to GitHub (benniethedev/cuepress, main).
 *   2. This plugin notices the new commit SHA, or Muse / wp-admin tells
 *      it to check, and it pulls the same code onto the WordPress site.
 *   3. No Vercel, no middle server. The site talks to GitHub directly.
 *
 * Safety: the current plugin folder is copied to
 * wp-content/uploads/cuepress-backups/ before any overwrite. If the new code
 * is missing its main file, the backup is restored and the update is
 * reported as failed. Plugin options (including the agent token) live in
 * the database, not in plugin files, so an update never wipes settings.
 *
 * For a private repo, set a fine-grained GitHub token with contents:read
 * only, on the Settings page. Without it, GitHub returns 404 for a private
 * repo and the check reports that plainly instead of silently doing nothing.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('cuepress_update_check', 'cuepress_cron_update_check');

function cuepress_cron_update_check() {
    if ('1' !== get_option('cuepress_auto_update', '1')) {
        return;
    }
    $result = cuepress_check_for_update(true);
    if (is_wp_error($result)) {
        cuepress_audit('update_failed', array('error' => $result->get_error_message()));
    }
}

function cuepress_github_headers() {
    $headers = array(
        'Accept'     => 'application/vnd.github+json',
        'User-Agent' => 'CuePress',
    );
    $token = get_option('cuepress_github_token', '');
    if (is_string($token) && '' !== $token) {
        $headers['Authorization'] = 'Bearer ' . $token;
    }
    return $headers;
}

function cuepress_github_repo() {
    $repo = get_option('cuepress_github_repo', 'benniethedev/cuepress');
    return is_string($repo) && '' !== $repo ? trim($repo, '/ ') : 'benniethedev/cuepress';
}

function cuepress_github_branch() {
    $branch = get_option('cuepress_github_branch', 'main');
    return is_string($branch) && '' !== $branch ? $branch : 'main';
}

function cuepress_github_latest_sha() {
    $url = 'https://api.github.com/repos/' . cuepress_github_repo() . '/commits/' . cuepress_github_branch();
    $response = wp_remote_get($url, array('headers' => cuepress_github_headers(), 'timeout' => 15));
    if (is_wp_error($response)) {
        return $response;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if (404 === $code) {
        return new WP_Error('cuepress_github_404', 'GitHub returned 404 for this repo/branch. For a private repo, add a contents:read token on the Settings page.');
    }
    if (200 !== $code || empty($body['sha'])) {
        return new WP_Error('cuepress_github_error', 'GitHub commit lookup failed (HTTP ' . $code . ').');
    }
    return $body['sha'];
}

/**
 * Check for a new commit. If $apply is true and the SHA changed, install it.
 *
 * v1.0.1 trap, fixed in v1.0.2: an empty installed SHA used to be recorded
 * as the latest SHA without installing, so a site still running v1.0.0
 * falsely looked up to date on v1.0.1. An empty installed SHA is now
 * treated as unknown, never as up to date: a check only reports it, and
 * an apply actually installs.
 */
function cuepress_check_for_update($apply = false) {
    $latest = cuepress_github_latest_sha();
    if (is_wp_error($latest)) {
        return $latest;
    }
    $installed = get_option('cuepress_installed_sha', '');
    update_option('cuepress_latest_sha', $latest);
    update_option('cuepress_last_update_check', current_time('mysql'));
    if ('' === $installed) {
        if (!$apply) {
            return array('updated' => false, 'installed_sha' => '', 'latest_sha' => $latest, 'note' => 'Installed commit is not recorded (for example after a manual upload). Run an update to install the latest commit and record it, or check the plugin version in health.');
        }
        $installed_result = cuepress_install_from_github($latest);
        if (is_wp_error($installed_result)) {
            return $installed_result;
        }
        return array('updated' => true, 'installed_sha' => $latest, 'latest_sha' => $latest, 'backup' => $installed_result);
    }
    if ($latest === $installed) {
        return array('updated' => false, 'installed_sha' => $installed, 'latest_sha' => $latest, 'note' => 'Already on the latest commit.');
    }
    if (!$apply) {
        return array('updated' => false, 'installed_sha' => $installed, 'latest_sha' => $latest, 'note' => 'Update available. Call again with apply, or use the Update button in wp-admin.');
    }
    $installed_result = cuepress_install_from_github($latest);
    if (is_wp_error($installed_result)) {
        return $installed_result;
    }
    return array('updated' => true, 'installed_sha' => $latest, 'latest_sha' => $latest, 'backup' => $installed_result);
}

function cuepress_install_from_github($sha) {
    $zip_url = 'https://api.github.com/repos/' . cuepress_github_repo() . '/zipball/' . cuepress_github_branch();
    $response = wp_remote_get($zip_url, array('headers' => cuepress_github_headers(), 'timeout' => 60));
    if (is_wp_error($response)) {
        return $response;
    }
    if (200 !== (int) wp_remote_retrieve_response_code($response)) {
        return new WP_Error('cuepress_download_failed', 'GitHub zip download failed (HTTP ' . wp_remote_retrieve_response_code($response) . ').');
    }
    $zip_file = wp_tempnam('cuepress-update.zip');
    if (!$zip_file || false === file_put_contents($zip_file, wp_remote_retrieve_body($response))) {
        return new WP_Error('cuepress_download_failed', 'Could not write the update zip to a temp file.');
    }
    return cuepress_install_from_zip($zip_file, $sha, 'plugin_updated');
}

/**
 * Install a plugin zip: backup, verify the main file, copy, restore on
 * failure. Shared by the GitHub installer and the direct agent upload, so
 * both routes have the same safety checks. The caller owns the zip file;
 * this function deletes it after extraction.
 */
function cuepress_install_from_zip($zip_file, $sha, $audit_action) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    WP_Filesystem();
    global $wp_filesystem;

    $uploads = wp_upload_dir();
    $label = is_string($sha) && '' !== $sha ? substr($sha, 0, 7) : 'direct';
    $backup_dir = trailingslashit($uploads['basedir']) . 'cuepress-backups/' . gmdate('Y-m-d-His') . '-' . $label;
    wp_mkdir_p($backup_dir);
    // v1.0.3 fix: copy_dir is a standalone function in wp-admin/includes/file.php,
    // not a method on WP_Filesystem_Direct. The v1.0.2 code called
    // $wp_filesystem->copy_dir() and threw a fatal 500 on the first direct
    // upload, before any overwrite, so the old plugin stayed intact.
    if (true !== copy_dir(CUEPRESS_DIR, $backup_dir)) {
        @unlink($zip_file);
        return new WP_Error('cuepress_backup_failed', 'Could not back up the current plugin folder. Update aborted, nothing changed.');
    }

    $extract_dir = wp_tempnam('cuepress-extract');
    if (file_exists($extract_dir)) {
        @unlink($extract_dir);
    }
    wp_mkdir_p($extract_dir);
    $unzipped = unzip_file($zip_file, $extract_dir);
    @unlink($zip_file);
    if (is_wp_error($unzipped)) {
        return $unzipped;
    }
    $root = null;
    if (file_exists($extract_dir . '/cuepress.php')) {
        $root = $extract_dir;
    } else {
        $entries = array_diff(scandir($extract_dir), array('.', '..'));
        foreach ($entries as $entry) {
            if (is_dir($extract_dir . '/' . $entry) && file_exists($extract_dir . '/' . $entry . '/cuepress.php')) {
                $root = $extract_dir . '/' . $entry;
                break;
            }
        }
    }
    if (!$root) {
        return new WP_Error('cuepress_bad_zip', 'Zip does not contain cuepress.php at its root. Update aborted, current plugin untouched.');
    }
    if (true !== copy_dir($root, CUEPRESS_DIR)) {
        copy_dir($backup_dir, CUEPRESS_DIR);
        return new WP_Error('cuepress_install_failed', 'Copying the update failed. The backup was restored.');
    }
    if (!file_exists(CUEPRESS_DIR . 'cuepress.php')) {
        copy_dir($backup_dir, CUEPRESS_DIR);
        return new WP_Error('cuepress_install_failed', 'New plugin file missing after copy. The backup was restored.');
    }
    $wp_filesystem->delete($extract_dir, true, 'd');
    if (is_string($sha) && '' !== $sha) {
        update_option('cuepress_installed_sha', $sha);
    }
    cuepress_audit($audit_action, array('sha' => $sha, 'backup' => $backup_dir));
    return $backup_dir;
}
