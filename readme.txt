=== Axle Leftovers ===
Contributors: aryanjasala
Tags: cleanup, database, orphan tables, uninstall, options
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find what deleted plugins and themes left behind, see who owns each item and why, and clean it up with undo.

== Description ==

Deleting a plugin runs its uninstall.php, if it has one. Many plugins have none, or skip their tables, cron events, roles, uploads folders and meta. Themes do the same: after five themes, `wp_options` still carries the settings of all of them, and block themes leave the templates and styles you saved. Years later the site has tables nobody can name, autoloaded options from plugins nobody remembers, cron events firing into nothing, and roles in the user editor that do nothing.

Cleaners show these, but they guess the owner or charge for it, and every delete is permanent. So careful admins never clean.

Axle Leftovers shows the evidence for each owner, and never deletes on the first step. Everything goes to a trash first, with an export, and comes back exactly with one click.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

Part of Axle by AryanX, a family of plugins for running WordPress sites safely.

= Who owns this table? =

WordPress does not record which plugin created a table, option or cron event. Leftovers combines four sources and shows each one:

* **Certain**: Leftovers saw the plugin or theme create it, or saw the theme being deleted. Around every plugin activation it compares what exists before and after, and while it runs it records who creates new tables, options, cron events, roles, capabilities and meta keys.
* **Likely**: the name is in the code of the plugin or theme. Leftovers reads each plugin's and theme's PHP once and keeps the names it uses, even after it is deleted, also over FTP. A bundled list covers about 500 of the most installed plugins on WordPress.org, for plugins deleted before Leftovers was installed. If you allow it, you can download a full list of about 10,000 plugins, rebuilt every month.
* **Guess**: the name starts like a plugin's slug. Never enough on its own: you have to type the name to trash it.
* **Unknown**: nothing points anywhere. You have to type the name too.

Data of an installed plugin or theme, active or not, is never listed. Core tables, options, cron events, roles, capabilities and meta keys are never listed.

= Safe to clean =

* **Export first**: tables as SQL, everything else as JSON, in a protected folder you download from wp-admin.
* **Trash, not delete**: tables are renamed, rows and folders are moved, so a restore is exact. Cron events come back with their schedule, options with their autoload value.
* **One batch, one undo**: restore a whole batch or a single item from the Trash tab.
* **A reinstalled plugin gets its data back**: install a deleted plugin again and Leftovers stops the activation at a preview of what the trash holds, and restores it before the plugin creates empty tables under the same names. If the plugin already wrote its own, you see both and choose per item. Every restore has Undo.
* **Reference check**: before anything moves, Leftovers searches active plugins, the theme, must-use plugins and drop-ins for the name. A hit blocks the trash and names the file.
* Roles that users still have are never removed. The users are listed instead.
* With Axle Read-Only Mode freezing the site, trash, restore and purge are refused.
* The trash is purged after 30 days, or when you empty it.

= What it finds =

Tables, options and transients, cron events, post, user, term and comment meta keys, top-level uploads folders, roles, capabilities on roles, and the posts and terms of post types and taxonomies nothing registers any more. Each item shows rows, size and whether it is autoloaded, so you see what a deleted plugin still costs every page load.

For a deleted theme: its Customizer settings, its options, transients, cron events and meta keys, and on block themes the templates, template parts, global styles and custom CSS you saved. They are listed under the theme's name, with the same evidence, the same trash and the same restore. Nothing of the active theme, its parent or any installed theme is ever listed. Widgets that a theme switch left inactive are only reported.

For a deleted plugin's post types and taxonomies: the posts, with their meta, comments, revisions and term links, and the terms, that nothing registers any more. The events plugin is long gone and 4,000 `event` posts still sit in `wp_posts`, invisible in wp-admin. Leftovers lists them with counts per status, the dates and a few example titles, so you can tell what they are, and moves them to the trash in batches. A restore brings back the same IDs.

For Action Scheduler: pending and failed actions whose hook nothing handles any more, from a plugin deleted a year ago. Leftovers lists them by hook with their owner, exports the actions with their logs, removes them in id ranges and restores them with their original IDs. Hooks with a callback, actions a worker holds and finished actions are never touched.

Before you delete a plugin: the Plugins screen says what the plugin wrote that still exists ("3 tables and 41 options, 4.2 MB") and offers "Delete and move its data to the trash". The data moves after WordPress ran the plugin's own uninstall, as one batch you can restore.

On multisite, each site lists its own leftovers. Network options, user meta and the main site's tables are listed in Network Admin.

= WP-CLI =

* `wp axle-leftovers list [--plugin=] [--theme=] [--kind=] [--type=] [--confidence=] [--format=]`
* `wp axle-leftovers show <type> <name>`
* `wp axle-leftovers scan [--rescan-signatures]`
* `wp axle-leftovers preview <plugin>`
* `wp axle-leftovers export <type> <name>... [--output=]`
* `wp axle-leftovers trash <type> <name>... [--plugin=<slug>] [--theme=<folder>] [--yes]`
* `wp axle-leftovers restore <batch-id|item-id>`
* `wp axle-leftovers trash list` and `wp axle-leftovers trash purge [--older-than=<days>] [--yes]`
* `wp axle-leftovers ledger list` and `wp axle-leftovers ledger show <slug>`
* `wp axle-leftovers reinstall list|preview <plugin>|restore <plugin>|skip <plugin>|undo <id>`
* `wp axle-leftovers observe [<type> <name>]`
* `wp axle-leftovers settings [list|get <key>|set <key> <value>]`

= For developers =

Every default, list, limit and message has a filter, and every scan, trash, restore and purge fires an action, so an activity log can record each one. `AryanX\Axle\Leftovers\owner_of( $type, $name )` tells other plugins who owns an item. Read-only abilities for AI agents on WordPress 6.9 and later. The full list is in [the reference](https://github.com/aryanjasala/axle-leftovers/blob/main/docs/REFERENCE.md).

= Privacy =

Trashed rows and exports can hold personal data, such as form entries in a plugin's table, user settings in user meta, or the posts and comments of a removed post type, with commenters' names and email addresses. They stay in a folder the web server does not serve, are downloaded only by administrators, and are deleted with the trash after 30 days. The plugin adds suggested text to Settings > Privacy and takes part in Tools > Export Personal Data and Erase Personal Data: erasing a user deletes the trashed batches that hold their meta.

== Frequently Asked Questions ==

= Does it delete anything right away? =

No. Trashing renames tables and moves rows and folders. Only purging deletes, after the retention period or when you empty the trash.

= Does it move data when I delete a plugin? =

Only when you choose "Delete and move its data to the trash" on the delete step, or tick the box on the bulk delete page. Delete the plugin only, and nothing moves. Only Certain items move that way; posts and terms stay on the Leftovers screen because they need their names typed.

On a network, plugins are deleted from Network Admin, so the preview adds up every site and the choice moves the data of each site to that site's own trash. Restore it from the Leftovers screen of each site, or all at once with `wp axle-leftovers network restore <plugin>`.

= What if the owner is wrong? =

Each item shows its evidence, and Guess and Unknown items need the name typed before they move. Posts and terms always need the name typed. If something breaks after a trash, restore the batch from the Trash tab or with `wp axle-leftovers restore <batch>`.

= What happens when I uninstall Leftovers? =

Its own tables, settings and folder are removed. Items still in its trash are purged first, because their data lives in that folder and those tables. The Plugins screen shows a warning under the plugin while the trash is not empty, and deactivating asks first, with a Restore all button. The `axle_leftovers_uninstall_trash_policy` filter can switch uninstall to restoring instead.

= Does it clean up after themes too? =

Yes. When you switch or delete a theme, Leftovers reads its code and records it. What a deleted theme leaves is listed under its name: the `theme_mods_` option, options and transients its code used, cron events, meta keys, and on block themes the templates, template parts, global styles and custom CSS. Trashing them exports every post with its revisions, meta and term relationships, and restoring puts the same rows back with the same IDs. Widgets that are inactive after a theme switch are only reported, and never moved.

= How does it know a post type is gone? =

Post types register on `init`, and some register only in wp-admin, in REST or on some pages. So Leftovers watches which types register, and on which kind of request, and says "not registered in the last 7 days" instead of "never". A type is listed only after no code registered it for that long, and front end and wp-admin requests were both watched the whole time. The period is a setting (1 to 365 days). Types that nothing registers yet but that were not watched long enough are reported, with the day they can be listed. Run `wp axle-leftovers observe` to see where it stands.

= Is it safe to move 4,000 posts? =

Everything is exported to a file first, then moved in batches, and the trash keeps it for 30 days. Restore puts the posts, meta, comments and term links back with the same IDs, and refuses when an ID has been taken since. Attachments (media) are not moved. A web request moves at most 100,000 rows in one item; WP-CLI has no limit.

= I installed a plugin again after cleaning up. Is its data gone? =

No, if its leftovers are in the trash. When you activate it, Leftovers stops at a preview of the tables and options the trash holds and restores what you pick before the plugin runs. Without that, activation would create empty tables with the same names and a restore would be refused. If the plugin already started from scratch, By owner offers the same preview with both versions of each table and option side by side. Nothing the plugin wrote is replaced unless you choose the old data for that item, and then the current data goes to the trash first. Every restore has an Undo. In WP-CLI, activation stops with the commands to run (`wp axle-leftovers reinstall restore <plugin>`). Turn it off in Settings if you never want it.

= Does it send anything anywhere? =

Not unless you turn on one of two opt-in features in Settings, both off by default. The online lookup sends the name of one Unknown item to veloria.dev when you click Look it up. The full list download fetches a file from raw.githubusercontent.com and sends nothing from your site. See External services below.

= What does Look it up do? =

For an Unknown item it searches the code of every plugin on WordPress.org for the name, and lists the plugins that use it with their installs and a link. One plugin means Likely. A few plugins mean Guess, with the most installed first. A name found in more than 20 plugins is shared, so no owner is picked. Results are cached for 30 days. Items found this way still need the name typed to move to the trash when the result is a Guess.

= What is the full list? =

The top 10,000 plugins on WordPress.org by installs, scanned with the same scanner as installed plugins. A GitHub workflow rebuilds it every month and only re-reads plugins whose version changed. Download it from Settings, or with `wp axle-leftovers dataset download`. It is stored in uploads, checked against a published checksum, and merged with the bundled list, which stays the fallback.

= Is the export folder safe on nginx? =

It has `.htaccess` and `web.config` deny rules, which nginx ignores. The file names are random batch IDs, and the trash is purged after 30 days. On nginx, add `location ^~ /wp-content/uploads/axle-leftovers/ { deny all; }`.

= Can I clean up after a plugin deleted from the whole network? =

Yes. In Network Admin, open Settings > Leftovers > All sites and scan all sites. The table lists each owner with the sites it left items on. Move to trash everywhere moves them to each site's own trash, one batch per site, and Restore everywhere puts them back. Items that need a typed name stay where they are, so review those on the site's own Leftovers screen. WP-CLI: `wp axle-leftovers network scan`.

== Screenshots ==

1. By owner: what a deleted plugin or theme left, with the evidence, sizes, the autoload cost and the reference check.
2. Unknown owner is the last card of By owner. Moving an Unknown table to the trash needs its name typed.
3. The trash: one batch, each item's export, and Restore.
4. The ledger: every plugin seen, how it was removed, and the names its code uses.
5. The notice on the Plugins screen after a delete.
6. A deleted theme: its settings, options, templates and styles, listed under its name.
7. A plugin comes back: the trash holds its old data, and each table and option can be restored, kept as the plugin wrote it, or swapped, with Undo.

== External services ==

This plugin makes no external calls until you turn one of these on in Tools > Leftovers > Settings. Both are off by default. Neither runs on a page load or in the background. Both can be turned off in code with a filter.

= Online lookup: Veloria (veloria.dev) =

What it is: Veloria, a code search of every plugin on WordPress.org (veloria.dev, formerly wpdirectory.net).

What is sent: one search with the name of the Unknown item you chose (a table without its prefix, an option name, a cron hook and so on), as an escaped text pattern, marked as a private search. Your server's IP address and user agent go with it, as with any web request. Nothing else from your site is sent.

When: only when you click Look it up or run `wp axle-leftovers lookup`. At most one lookup every 30 seconds, and every result is cached for 30 days. The service allows 10 requests a minute.

What the service keeps: the search and its results, and server logs with IP address, path and time for a limited period.

Terms: https://veloria.dev/terms
Privacy: https://veloria.dev/privacy

Filters: `axle_leftovers_lookup_endpoint` changes the address, `axle_leftovers_lookup_enabled` returns false to turn the lookup off.

= Full signature list: GitHub (raw.githubusercontent.com) =

What it is: a file of the names and prefixes used by the top 10,000 plugins on WordPress.org, built every month by a GitHub Actions workflow in this plugin's repository (github.com/aryanjasala/axle-leftovers) and published to its `signatures` branch.

What is sent: nothing from your site. Your server asks for `signatures.json.gz` and `signatures.json.gz.sha256` from raw.githubusercontent.com, so GitHub sees your server's IP address and user agent.

When: only when you click Download the full list or run `wp axle-leftovers dataset download`. The file has a size limit, has to match its published checksum, and has to have the right shape, or it is discarded. It is stored in `wp-content/uploads/axle-leftovers/dataset` and merged with the bundled list. Delete it any time with Delete downloaded list in Settings, or `wp axle-leftovers dataset delete`. A list you downloaded stays in use if you turn the setting off, until you delete it.

Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
Privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

Filters: `axle_leftovers_dataset_url` changes the address (the checksum file must sit next to it), `axle_leftovers_dataset_download_enabled` returns false to turn the download off.

The bundled list in `data/signatures.json` is built at release time from public WordPress.org plugin zips by `bin/build-signatures.php`, and needs no call.

== Changelog ==

= 1.3.1 =
* Fix: stop writing once uninstall has run
* Fix: drop a deleted site's tables on multisite

= 1.3.0 =
* New: preview and trash a deleted plugin's data across a network
* Fix: keep backslashes in a term name recreated on restore
* Fix: exit with 1 when a restore or network sweep leaves items behind
* Fix: keep the reinstall offer off the Plugins screen
* Fix: read only the settings fields when saving settings
* Fix: check the nonce before the capability on screen forms
* Fix: keep summary lines out of csv, json, yaml and count output
* Fix: print IDs with --format=ids in list and trash list

= 1.2.0 =
* Fix: escape helper markup late and let notices be dismissed
* Fix: register only read-only abilities
* New: sweep every site of a network and trash per site
* New: clean up Action Scheduler actions nothing handles
* New: preview a plugin's data before deleting it
* Fix: do not nest the undo form inside a paragraph
* Fix: page table exports by primary key
* Fix: do not credit a shared library to its first loader
* Fix: refuse to purge a batch when none is given
* Fix: never list a trashed table as a leftover
* Fix: keep the scan state small
* Fix: drop trashed tables and purge at uninstall
* Fix: check item capability before an export download

= 1.1.0 =
* New: wrap long code values on small screens and prefix the UI asset handles

= 1.0.1 =
* Fix: support WordPress 7.2

= 1.0.0 =
* First release.
