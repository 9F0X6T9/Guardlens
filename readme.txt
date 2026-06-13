=== Guardlens ===
Contributors: NinjaWP Studio Team
Tags: site health, monitoring, auto-heal, performance, security
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An autonomous site health guardian that runs entirely locally with zero cloud dependencies. Your site never sleeps.

== Description ==

Guardlens is a lightweight, autonomous WordPress health guardian that lives entirely on your server. It learns your site's behavior patterns, predicts failures before they happen, and auto-heals issues without human intervention.

**Zero Cloud Dependencies**
Guardlens' AI brain uses a local JSON flat-file database stored in `wp-content/guardlens-brain/`. No data leaves your server. No subscription fees. No vendor lock-in.

**How It Works**
Every 15 minutes, Guardlens compares your site's current metrics against learned baselines. If deviation exceeds a threshold, it calculates prediction confidence. If confidence is above 75%, it executes healing actions autonomously.

**Features**

* **Local AI Brain** - Learns site behavior patterns from real usage data
* **Auto-Healing** - Fixes issues automatically without human intervention
* **Ghost Mode** - Silently fixes issues during low-traffic hours
* **Time Machine** - One-click restore to any previous brain state
* **Whisper Alerts** - Subtle admin bar color changes instead of email spam
* **Plugin Crystal Ball** - Warns before activating potentially conflicting plugins
* **Self-Autopsy** - Built-in failsafe disables Guardlens if it causes problems
* **Database Cleaning** - Removes transients, orphaned meta, and spam
* **Permission Fixing** - Auto-corrects file permissions
* **Cron Recovery** - Resets and re-schedules failed cron jobs
* **Snapshot System** - Automatic backups of site state with rotation

**Auto-Heal Actions**

* Disables conflicting plugins and notifies admin
* Cleans database bloat (transients, orphaned meta, spam)
* Resets WordPress cron array and re-schedules core hooks
* Auto-corrects wp-content permissions (755 dirs, 644 files)
* Temporarily increases memory limit with automatic backup
* Restores from local snapshots when updates break the site

**Security**

* All brain files protected via .htaccess deny
* JSON data sanitized with wp_json_encode only
* No eval(), no exec(), no remote requests
* manage_options capability required for all actions
* Nonce verification on all manual triggers

**Performance**

* Cron-based checks every 15 minutes
* Admin dashboard loads only on Guardlens page
* File locking prevents JSON corruption
* Auto-prunes logs older than 30 days
* Snapshot rotation keeps only last 5 (max 50MB each)

== Installation ==

1. Upload the `guardlens` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Navigate to Tools > Guardlens to view the dashboard
4. Guardlens will automatically begin learning your site's patterns

On activation, Guardlens:
* Creates the guardlens-brain directory in wp-content
* Writes initial baseline data
* Schedules 15-minute health checks
* Creates the first snapshot
* Shows a welcome notice with your initial health score

== Frequently Asked Questions ==

= Does Guardlens send data to external servers? =

No. Guardlens runs entirely on your server. Zero cloud dependencies. Zero external API calls.

= How does the AI work without machine learning libraries? =

Guardlens uses a self-improving local model based on outcome tracking. Every action is logged with success or failure. The brain adjusts its confidence thresholds based on historical success rates.

= What happens if Guardlens causes a problem? =

The Self-Autopsy failsafe detects if Guardlens itself is causing issues and automatically disables the plugin while restoring the last known good state.

= Can I disable auto-healing? =

Yes. Enable "Ghost Mode" to make Guardlens log issues and perform silent fixes only during low-traffic hours, without sending admin alerts.

= How much disk space does Guardlens use? =

Under 50KB for the plugin itself. Snapshots are rotated (max 5, 50MB each).

= Is Guardlens compatible with my caching plugin? =

Yes. Guardlens is compatible with all major caching plugins and respects their configurations.

== Screenshots ==

1. Guardlens Dashboard showing brain status, health score, and action log
2. Whisper Alerts displaying as subtle admin bar color indicators
3. Time Machine snapshot management interface

== Changelog ==

= 1.0.1 =
* Rebranded from Sentinel to Guardlens
* Fixed plugin metadata and version consistency
* Updated text domain and all references
* Improved WordPress plugin directory compliance
* Local AI brain with JSON storage
* Auto-heal for database, permissions, cron, memory, plugins
* Ghost Mode for silent operation
* Time Machine snapshot system
* Whisper Alerts admin bar indicators
* Self-Autopsy failsafe mechanism

== Upgrade Notice ==

= 1.0.1 =
Rebranded to Guardlens. Install and activate to begin monitoring.

== Credits ==

Built with WordPress native functions only. No external dependencies.
