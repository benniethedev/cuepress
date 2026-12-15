<p align="center"><img src="assets/logo.webp" width="160" alt="CuePress logo"></p>

# CuePress

**AI agents rehearse WordPress changes. You give the cue.**

CuePress is a WordPress plugin + MCP endpoint that lets an AI agent edit
Elementor pages **without ever touching the live page**. The agent works on a
draft copy, you preview the exact result, and nothing goes live until a human
approves it. Every apply snapshots the previous version, so rollback is one
call.

Other WordPress MCP tools hand the agent your admin account, raw PHP
execution, or direct writes to live pages. CuePress is built for client sites:
scoped per-site token (stored only as a SHA-256 hash), draft workspace,
preview links, explicit confirm-to-apply, audit log, one-call rollback.

<p align="center"><img src="assets/demo.gif" width="960" alt="CuePress demo: agent edits a draft, human previews and approves, change goes live, one-call rollback"></p>

## The workflow

1. **A client asks for a change.** Example: a client product page,
   edits to the pump and Admin Set sections, plus a new Mobile App container.
2. **Muse copies the live page into an Elementor template.**
   `POST /wp-json/cuepress/v1/templates/from-page`
   with `page_id` and a `request` label. The live page is untouched.
3. **Muse edits the template JSON** (`POST /templates/{id}/json`), uploads
   any images/assets (`POST /assets`, base64 or file upload), and checks
   the diff (`GET /templates/{id}/diff`).
4. **The client previews it logged in.** Template preview:
   `?elementor_library=<template-slug>`. Full-page preview (same header,
   footer, and page template as the live page):
   `POST /templates/{id}/preview-page` returns a draft preview link.
   Draft previews are not indexed and are not in navigation.
5. **After approval, the template is applied to the live page.**
   `POST /templates/{id}/apply` with `confirm_apply: true`, or the Apply
   button under Settings > CuePress in wp-admin. Applying keeps
   the live page's ID, slug, URL, and status, stores the previous version
   on the template for rollback, regenerates Elementor CSS, and clears cache.
6. **Rollback, if needed:** `POST /templates/{id}/rollback`, or Rollback in
   wp-admin.

There is deliberately **no endpoint that writes to a live page directly**.
Publishing is always the template-apply step, explicit and audited.

## Install on a WordPress site

1. Download this repo as a zip, or clone it into `wp-content/plugins/`
   so the folder is named `cuepress` and contains
   `cuepress.php` at its root.
2. Activate it in wp-admin > Plugins.
3. Go to Settings > CuePress and generate an agent token.
   Copy it once. It is stored on the site only as a SHA-256 hash.
4. Give Muse the site URL and that token. Auth header on every agent
   request: `Authorization: Bearer <token>`
   (or `X-CuePress-Token: <token>`).

## Agent-only draft preview (v1.0.3)

Draft templates are normally logged-in only, which means Muse cannot screenshot them without a WordPress login. A separate preview token fixes that, without making drafts public:

- Generate it with `POST /cuepress/v1/preview-token` (agent token required) or in Settings > CuePress. It is returned once and stored only as a SHA-256 hash.
- Use it as `?elementor_library=<draft-slug>&agent_preview=<token>` for a library draft, or as `?page_id=<preview-page-id>&agent_preview=<token>` for a draft preview page. It only views CuePress drafts and CuePress preview pages, it does not grant wp-admin, editing, applying, or uploading. Note v1.0.5: library templates visited directly by an anonymous browser redirect to the homepage, so for screenshots use the page-clone preview from `POST /templates/{id}/preview-page`, which now also builds a draft page for library drafts.
- Preview responses are noindex/nofollow with no-referrer, so the token cannot leak via a Learn More click, and every preview view is audited.
- Revoke it with `DELETE /cuepress/v1/preview-token` or in wp-admin. Do not reuse a token shown in chat; generate a fresh one.

## REST endpoints

Base: `/wp-json/cuepress/v1/`

| Method | Endpoint | What it does |
|---|---|---|
| GET | `/health` | No auth. Version, WordPress, Elementor status, update state. |
| GET | `/pages?search=` | List pages, Elementor status, pending template count. |
| GET | `/pages/{id}` | Page + Elementor data. Add `?summary=1` for a flattened element list instead of full JSON. |
| GET | `/templates` | CuePress templates and their source pages. |
| POST | `/templates/from-page` | Copy a page into a draft Elementor template. Body: `page_id`, `request`. |
| POST | `/templates/from-library` | Copy an existing Elementor library template into a draft. Body: `library_id` or `slug`, plus `request`. The original library template is untouched until the draft is applied back to it with `confirm_apply: true`, with a rollback backup stored first. |
| GET | `/templates/{id}` | Template + its Elementor data and page settings. |
| POST | `/templates/{id}/json` | Replace template JSON. Body: `elementor_data` (array, or `elementor_json` string), optional `page_settings`. Validates unique element ids and known elTypes. |
| GET | `/templates/{id}/diff` | Added / removed / changed elements vs the live page. |
| POST | `/templates/{id}/preview-page` | Build or refresh a draft full-page preview, return its preview link. |
| POST | `/templates/{id}/apply` | Apply to the live page. Requires `confirm_apply: true`. |
| POST | `/templates/{id}/rollback` | Restore the pre-apply version stored on the template. |
| POST | `/assets` | Upload an asset. Base64: `filename` + `data`. Or multipart `file`. Allowed: jpg, png, webp, gif, pdf, under 10 MB. Returns attachment id + URL to reference in Elementor JSON. |
| GET | `/audit` | Recent agent actions. |
| POST | `/update` | Check / install a GitHub update. Body: `check_only: true` to check only. |
| POST | `/plugin-upload` | Direct plugin upload by the agent. Base64: `filename` (a .zip) + `data`, optional `sha` to record as the installed commit. Same backup, verify, and restore-on-failure checks as the GitHub installer. This is full plugin code replacement, so keep the agent token secret. |
| GET | `/site` | Site title, WordPress version, theme, plugins, and analytics configuration. |
| GET | `/site/analytics` | Whether a GA4 measurement ID is configured for site-wide `wp_head` output. |
| POST | `/site/analytics` | Set or clear the GA4 measurement ID site-wide. Body: `measurement_id` (like `G-XXXXXXXXXX`, or empty to clear), `confirm: true`. Audited, previous value stored. This changes every page head immediately, so it is not a draft, unlike Elementor templates. |
| POST | `/mcp` | JSON-RPC 2.0 MCP endpoint over the same agent token. Methods: `initialize`, `tools/list`, `tools/call`, `ping`. Tools in v1.1: health, list_pages, get_page, list_templates, get_template, get_site, get_analytics, set_analytics, audit. |

## Self-update from GitHub (no Vercel)

This is the part that keeps the plugin itself current:

1. Push plugin changes to GitHub, branch `main`
   (repo default: `benniethedev/cuepress`).
2. The site notices the new commit SHA in one of three ways:
   - Twice-daily cron, when auto-update is on (default).
   - Muse calls `POST /cuepress/v1/update` with the agent token
     right after pushing, so the site updates immediately.
   - The Update now button under Settings > CuePress.
3. The plugin downloads the repo zipball from GitHub directly, backs up
   the current plugin folder to
   `wp-content/uploads/cuepress-backups/<timestamp>-<sha>/`, copies the new
   files over the plugin folder, and verifies the main plugin file exists.
   If the copy fails or the main file is missing, it restores the backup.
4. Plugin options, including the agent token, live in the database, so
   an update never wipes settings.

For a private repo, add a fine-grained GitHub token with
`contents:read` only, under Settings > CuePress. Without it,
GitHub returns 404 and the check reports that instead of silently
doing nothing.

If the installed commit is not recorded, for example after a manual
upload, a check reports it as unknown instead of falsely claiming the
site is up to date, and an update actually installs the latest commit.

Direct agent upload is an alternative to GitHub: after v1.0.2 is on the
site, Muse can send a new plugin zip to `POST /plugin-upload` with the
agent token, and the site installs it with the same backup and verify
checks. That is how the plugin stays upgradable by Muse without a
GitHub token and without another manual upload.

## Security notes

- The agent token is a password. Rotate it from Settings > CuePress
  if it ever leaks; the old token stops working immediately.
- The token grants template editing, asset upload, and template apply
  (with an explicit confirm flag), plus site-wide analytics changes
  (with an explicit confirm flag). It does not grant WordPress admin
  login, plugin/theme installation, or user management. The MCP
  endpoint does not expand that scope: it is the same tools, over
  JSON-RPC, with the same token and audit log.
- Templates are drafts in the Elementor library and preview links
  require a logged-in user. Do not publish a template itself as a page.
- Keep the GitHub token read-only. It is only used to read this repo.

## Requirements

WordPress 6.0+, PHP 7.4+, Elementor for Elementor-page work
(the API still lists pages and uploads assets without Elementor).
