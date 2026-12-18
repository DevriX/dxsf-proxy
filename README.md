# DXSF Proxy

An internal DevriX tool. This WordPress plugin connects a client site to the DevriX Stability Framework, which monitors site stability and health. It is installed and set up by the DevriX team only; it is not meant for general use.

## Requirements

- WordPress 6.0 or newer
- PHP 7.4 or newer
- WP-Cron running, or a system cron calling `wp cron event run --due-now`

## Installation

1. Install and activate the plugin from the latest release.
2. Connect the site with the command shown for it in the Stability Framework dashboard.

The internal guide covers the details.

## WP-CLI

| Command | What it does |
|---------|--------------|
| `wp dxsf connect` | Connect the site (the full command comes from the dashboard) |
| `wp dxsf push` | Send the site report now |
| `wp dxsf status` | Connection status, the last and next report, and the file watch state |
| `wp dxsf files` | Check files now against git (or the baseline), store the result, alert on new findings; `--format=json` for the full result |
| `wp dxsf files baseline` | Record the hash baseline of the code files, for sites without git or proc_open |
| `wp dxsf files exclusions` | The exclusion patterns in effect and where each comes from |

## File watch

Every hour the proxy lists files that are not what the site's git has, essentially `git status`: modified, untracked, deleted, added and renamed files of the git work tree found above `wp-content` (or `ABSPATH`). Files that `.gitignore` hides are not seen. Where there is no `.git`, or `proc_open` is disabled (WP Engine, Pagely), it compares the code files (php and friends, js, html, .htaccess, .user.ini) with a hash baseline recorded with `wp dxsf files baseline` or the Record baseline button. PHP files under uploads are always reported as `php_in_uploads`.

The result goes to the core in the inventory (`files`). New findings are alerted once by email and Slack, and pushed to the core straight away; the same findings are not alerted again. An alert also goes out when the check starts failing after it worked.

Exclusions are glob patterns matched against the reported path (relative to the git work tree, or to the site root without git). `*` also matches `/`, so `dir/*` covers every subfolder; a pattern without a slash also matches the file name in any folder; a trailing `/` means everything below. `{content}` and `{uploads}` stand for those folders. They come from the settings page, from wp-config.php and from the `dxsf_proxy_file_watch_exclusions` filter, on top of the defaults (caches, logs, uploads, upgrade folders, advanced-cache.php, object-cache.php). PHP files under uploads ignore the defaults: only your own patterns silence them.

| wp-config.php constant | What it does |
|---------|--------------|
| `DXSF_FILE_WATCH_EXCLUDE` | Extra exclusion patterns, an array or one per line |
| `DXSF_FILE_WATCH_DEFAULT_EXCLUDES` | `false` turns the default exclusions off |
| `DXSF_FILE_WATCH_EMAILS` | Extra alert addresses, an array or comma separated |
| `DXSF_FILE_WATCH_SLACK_WEBHOOK` | Slack incoming webhook URL (https://hooks.slack.com/ only), overrides the setting |
| `DXSF_GIT_BINARY` | Absolute path to git when it is not on PATH |
| `DXSF_FILE_WATCH_DISABLED` | `true` turns the file watch off |

## Development

```bash
npm install
npm run build
./zip.sh dxsf-wordpress-proxy.zip
```

Release: publish the GitHub release with the asset `dxsf-wordpress-proxy.zip` in the same step as the version bump on `master`, since installed sites update from it.

## Changelog

### 3.2.0

- File watch: an hourly check for modified, untracked, deleted, added and renamed files against the site's git (`git status`), with a hash baseline for sites without git or proc_open, and PHP files under uploads always reported
- The inventory reports the file watch result in `files`
- Alerts on new findings by email and Slack incoming webhook, once per finding, plus one alert when the check starts failing; new findings also push the inventory to the core
- Exclusion patterns from the settings page, `DXSF_FILE_WATCH_EXCLUDE` and the `dxsf_proxy_file_watch_exclusions` filter, on top of defaults that `DXSF_FILE_WATCH_DEFAULT_EXCLUDES` or the settings can turn off
- WP-CLI: `wp dxsf files`, `wp dxsf files baseline`, `wp dxsf files exclusions`; `wp dxsf status` shows the file watch
- Settings page: File watch section with the findings, Run check now, Record baseline, exclusions, alert emails and Slack webhook

### 3.1.0

- The inventory reports which plugins, themes and core releases update on their own, and whether that comes from the Plugins or Themes screen or from code (a filter in a plugin, mu-plugin or the host), for the core's auto_updates check

### 3.0.1

- The release zip holds a `dxsf-wordpress-proxy` folder, the name 2.x installs have, so the update replaces the plugin in place
- Updates keep the folder the plugin is installed in
- The error log setting refuses stream wrappers and PHP or config files
- The monitoring settings are registered only for DevriX administrators
- Saving the connection and Send inventory now return to the settings page instead of a blank page

### 3.0.0

- Connection to Stability Framework v2, with signed requests in both directions
- WP-CLI commands
- Settings page reworked
- Requires WordPress 6.0 and PHP 7.4
- Hardening and coding standards fixes
