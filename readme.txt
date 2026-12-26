=== WP Checkpoint ===
Contributors: belvast
Tags: backup, migration, restore, rollback, search replace
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0-dev
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backup, migration and safe updates. Restores are always free, every change can be undone.

== Description ==

(T103: write final description, FAQ, privacy notes and the "free forever" feature list.)

== Frequently Asked Questions ==

= Does WP Checkpoint send anything to another server? =

No. WP Checkpoint sends no request to any server but the site it runs on, has no telemetry, and loads nothing from elsewhere. Anything that would contact an outside service is off until you turn it on.

It does send requests to your own site, at the site's public address, so they may pass through your CDN, proxy or firewall and appear in your access log:

* to keep a backup or a restore going after you close the page that started it (a short request after each stretch of the job's work, only while a job is unfinished);
* to learn what a request on your server is allowed (memory, time) and whether the site can reach itself: when you open the Tools tab and no result from the last 12 hours is kept, and when you press "Re-check";
* to check that the storage directory cannot be downloaded from the web, when you press "Re-verify directory protection";
* at the end of a restore, to check that the restored site answers, at the address the site had before the restore.

With no unfinished job and nobody using its pages, WP Checkpoint sends nothing.

= Does WP Checkpoint change how plugins are updated automatically? =

Only its own automatic update, and only while a restore is in progress. WP Checkpoint uses the `auto_update_plugin` filter for itself alone: while a restore is queued, running or paused, or has failed and its work files have not been cleaned up yet (they are kept for 7 days, for a retry, and removed at WP Checkpoint's next housekeeping after that: when a job runs or its admin page is opened), it answers "do not update"; at any other time it passes WordPress's decision through unchanged. A restore puts the running copy of WP Checkpoint into the restored site, and an update in the middle would leave the plugin a different version partway through the restore. If WP Checkpoint cannot read its own job table, it cannot rule out a restore in progress, so it holds the update then too, and says so on its admin page. Other plugins, themes and WordPress itself are never affected, and a manual update is not blocked.

= Which WP-CLI do WP Checkpoint's commands need? =

WP-CLI 2.12 or newer. Under an older WP-CLI, `wp wpcheckpoint …` refuses to run, says which version it found, and asks you to run `wp cli update` (or to put a newer `wp-cli.phar` in place of the old one) and try again; other WP-CLI commands are not affected. A restore's swap runs only through WP-CLI, so if a restore holds the site when that happens, the refusal also says what comes next for it, from what WP Checkpoint has recorded: whether a visitor's request is to put the site back as it was once no run in WordPress (WP-CLI included) has worked on the restore for 10 minutes (and from what time), or whether the site stays held until a newer WP-CLI goes on with the restore. When that cannot be told, it says nothing about it rather than guess.

= Can I run WP-CLI commands while a restore is in progress? =

Do not run WP-CLI on the site while a restore swaps it in: from the moment the swap starts until it ends, its tables and directories may be half replaced. WordPress shows visitors a maintenance page then, but WP-CLI does not stop for it, so a system cron that runs `wp cron event run`, or any other command, would work on that half-replaced site. While a restore holds the site, WP Checkpoint refuses every WP-CLI command but its own (`wp wpcheckpoint …`, which finishes or puts back the restore) and `wp help`, and says why; `wp wpcheckpoint job list` shows the restore and what finishes it. It cannot stop a command run with `--skip-plugins`, or one on a site where WP Checkpoint is not active, nor what plugins loaded before it do as they load.

= Do visitors see a maintenance page on every page while a restore is in progress? =

On every page but two. While a restore swaps the site in, WP Checkpoint puts up WordPress's maintenance page, which visitors get instead of the site until the restore ends. WordPress itself does not show that page on two of its own pages: `wp-activate.php` (where new users of a network activate their account) and `wp-admin/upgrade.php` (the database update page). WordPress treats both as part of installing and skips its maintenance check for them, so they still answer while the restore holds the site.

= Can I restore on a site with a database drop-in (wp-content/db.php)? =

Yes, when WordPress still uses the database that `wp-config.php` names. A restore makes and renames its tables over a database connection of its own, opened with the settings of `wp-config.php`, while WordPress itself may be sent elsewhere by a drop-in. So before a restore makes anything, and each time a restore, an undo or a redo is about to change the site, it checks that its own connection reads what WordPress has just written. If it does not within a few seconds, it stops there with the site not changed, and says so; it can be retried (a database replica that was behind for a moment is read on the retry). A drop-in that only looks at the queries, such as a debugging plugin's, makes no difference. Two setups this check cannot tell, and on which you should not restore: a drop-in that keeps some of the site's tables in another database, and a `wp-config.php` that names a writable replica while the drop-in writes to the primary.

== Changelog ==

= 0.1.0 =
* Initial release.
