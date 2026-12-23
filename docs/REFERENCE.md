# Reference

## Item types

| Type | Name | Move to trash | Restore |
| --- | --- | --- | --- |
| `table` | Full table name, with the prefix | SQL export (up to 200 MB), then `RENAME TABLE` to `{prefix}axlt_<id>` | Renamed back; refused when the name is taken |
| `option` | Option name; transients as `_transient_<name>` | Row exported (with a transient's timeout row), then deleted | Re-inserted with the same value and autoload |
| `cron` | Hook | Every event (time, arguments, schedule, interval) exported, then unscheduled | Rescheduled; a past next run becomes now plus the interval |
| `asaction` | Hook of Action Scheduler actions that are pending or failed, not claimed by a worker, and that no code handles | Actions, their log lines and group names exported to JSON lines in id ranges, then deleted. Finished actions stay | Re-inserted with their original IDs; refused when any ID exists again. Never listed while the hook has a callback or its owner is installed |
| `postmeta`, `usermeta`, `termmeta`, `commentmeta` | Meta key | Rows copied to a JSON-lines export in batches of 1,000, then deleted in batches | Re-inserted in batches with their original IDs; refused when rows with the key exist again |
| `folder` | Top-level uploads folder | File list exported, folder renamed into `uploads/axle-leftovers/trash/<id>/` | Moved back |
| `role` | Role | Definition exported, role removed; refused while users have it | Re-added |
| `cap` | Capability on roles | Roles and grants exported, capability removed from each | Re-added |
| `sitemeta` | Network option (multisite) | Like options | Like options |
| `template` | Theme folder name; every user template and template part tagged with the theme in `wp_theme` | Posts, their revisions, meta and term relationships exported to JSON lines, then deleted in batches | Re-inserted with their IDs, meta IDs and relationships; refused when any post ID exists again |
| `globalstyles` | Theme folder name; the global styles entry of the theme | Like `template` | Like `template` |
| `customcss` | Theme folder name; the Additional CSS post of the theme | Like `template` | Like `template` |
| `posttype` | Post type; every post of it in every status | Posts, their revisions, meta, comments, comment meta and term relationships exported to JSON lines, then deleted in batches | Re-inserted with their IDs, meta IDs and comment IDs; refused when any post ID exists again |
| `taxonomy` | Taxonomy; every term of it | Term taxonomy rows, their terms (a term row shared with another taxonomy stays), term meta and the relationships that point at them, exported then deleted in batches | Re-inserted with their IDs; refused when a term taxonomy ID is taken or a term ID holds another term; a link to a post that is gone is not restored |

Theme settings are the option `theme_mods_<folder>`. They are core's own while the theme is installed, and a leftover once it is not. Theme content is named by the theme folder and counts the posts behind it. A name that active code mentions does not block theme content, because the folder name appears in code for other reasons.

### Post types and taxonomies

Registration happens on `init`, and some types register only in wp-admin, in REST, in cron or on some pages, so one look at the registered types proves nothing. The observer notes, at the end of each request, which post types and taxonomies were registered and which kind of request it was (front, admin, rest, cron, ajax, cli), in one small autoloaded option `axle_leftovers_observed` that is written at most once an hour per type. A type is listed as unregistered when all of this is true:

- Nothing registers it on the request that runs the scan.
- Nothing registered it on any watched request in the last N days (7 by default, `observe_days` in Settings, or the `axle_leftovers_observe_days` filter). The evidence says "not registered in the last 7 days", never "never".
- Every watched kind of request (front and admin by default, `axle_leftovers_observe_kinds`) has been seen for the whole N days.

Until then a type is not listed. The screen says how many are being watched and when each can be listed (`wp axle-leftovers observe` shows the same). Core's post types and taxonomies, theme templates, global styles and custom CSS (their own item types), and any type an installed plugin or theme may own are never listed. The owner comes from the same evidence as other items: the type seen being registered by a plugin's or theme's code (Certain), or `register_post_type()` and `register_taxonomy()` names in a code signature (Likely).

Posts and terms need their name typed to move, whatever the evidence says, and the scan result is checked again against the live site right before the move. The reference check looks for a `register_post_type( 'name'` or `register_taxonomy( 'name'` call in active code, because a name such as `event` is quoted in half the plugins. A web request moves at most 100,000 rows per item (`axle_leftovers_content_max_rows`); use WP-CLI for more. Attachments whose parent is a post of the type are not moved: media stays.

Each item shows counts per status, the date range, how many meta rows, comments and term relationships come with the posts, and a few example titles (`axle_leftovers_sample_size`, `axle_leftovers_content_sample`).

Names only ever come from the scan results, are checked against the live site, and reach SQL through `%i` placeholders. Folders are confined to the uploads folder and links are never followed.

## Attribution

| Confidence | Source | Evidence shown |
| --- | --- | --- |
| Certain | A theme seen being deleted: its settings and content ("Left by the theme Old Theme, which was deleted"). First-seen ledger: snapshots around activation, runtime hooks (`added_option`, `dbdelta_create_queries`, `query`, `schedule_event`, role changes, `added_{type}_meta`) with a backtrace for new names only | "Created when Acme was activated on 2025-04-02", "Seen being created by Acme on ..." |
| Likely | A theme folder that is not installed and was never seen being deleted ("Named after the theme x, which is not installed"). The plugin's or theme's code signature in the ledger, or the bundled dataset | "Named in Acme's code", "Named in Acme's uninstall.php", "Starts with acme_, a prefix in Acme's code", "Dataset match: ..." |
| Guess | The name starts like a known slug (`contact_form_7_`, initials such as `cf_`) | "Prefix guess: starts with ..." |
| Unknown | Nothing | |

An item that any installed plugin (active or not), must-use plugin or theme may own is in use and never listed. Themes count as installed when they sit in the themes folder, even with a broken `style.css`, and the active theme and its parent always count.

### Themes

Leftovers reads a theme's PHP at every switch (the theme left and the theme switched to), before a delete, and in the scan, with the same `Signature` scanner it uses for plugins. Themes sit in the ledger as `theme:<folder>`, with the code signature kept after the files are gone. Options, transients, cron events and meta keys the theme's code named are attributed like a plugin's, and the runtime ledger records new ones created by theme code as Certain. A theme removed outside WordPress is recorded when the folder is found missing.

Widgets in `wp_inactive_widgets` or an `orphaned_widgets_*` sidebar are counted and shown as a note. They are never listed as items and never moved. A cron hook with a callback registered right now is in use too. Guess and Unknown items need their names typed to move.

The reference check searches the PHP of active plugins, the active theme and its parent, must-use plugins and drop-ins for the name as a quoted literal (and `}name` for tables). A hit blocks the trash and names the file.

### The bundled list

`data/signatures.json` holds the names and prefixes of about 500 of the most installed WordPress.org plugins, scanned with the same `Signature` class the plugin runs on installed plugins. Rebuild it at release time:

```sh
php bin/build-signatures.php --count=500 --cache=/tmp/axle-leftovers-zips
```

It downloads each plugin's latest zip once into the cache folder and keeps the file under 1 MB (dropping uninstall names, then meta keys, then the least installed plugins when it has to). Nothing is fetched on a site.

### The full list (opt-in)

About 10,000 plugins, built on GitHub and downloaded on request. The `Signatures` workflow (`.github/workflows/signatures.yml`, monthly and on demand) runs `bin/build-signatures.php --publish-dir=...` and commits the result to the orphan branch `signatures`: `signatures.json.gz`, `signatures.json.gz.sha256` and `state.json` (slug to version). A run reads the last `state.json` and signatures and downloads only plugins whose version changed or that are new. Each zip is scanned and deleted at once. A plugin that fails to download keeps its old data and is retried next run. `--max-minutes` stops starting downloads after a while and the next run carries on.

On a site, Settings > Signature list (or `wp axle-leftovers dataset download`) fetches the file from `raw.githubusercontent.com`, rejects it unless it is under the size limit, matches the checksum file, unpacks, and has the shape `{ version: 1, built, plugins: { slug: { name, t, o, c, m, r, u, p, n } } }`, then stores it in `uploads/axle-leftovers/dataset/`. It is merged with the bundled list: the downloaded entry wins for a slug in both, the bundled list fills the rest. Delete it (Settings > Delete downloaded list, `wp axle-leftovers dataset delete`, or the `axle-leftovers/delete-dataset` ability) to go back to the bundled list. A downloaded list stays in use when the setting is turned off, with no network calls. Both the setting and the download are off by default.

### The online lookup (opt-in)

For an Unknown item (or a Guess), Look it up sends one private search with the item's name to Veloria (veloria.dev, formerly wpdirectory.net), which searches the PHP of every plugin on WordPress.org. Exactly one matching plugin gives a Likely owner; two up to 20 give a Guess for the most installed plugin, with all candidates shown; none, or more than 20, gives no owner. Every result is cached for 30 days, lookups are 30 seconds apart (Veloria allows 10 requests a minute), and only names the scan listed can be looked up. It runs from the screen, WP-CLI or the ability, never on a page load.

## Hooks

### Filters

| Filter | Arguments | Default |
| --- | --- | --- |
| `axle_leftovers_capability` | `string $capability, bool $network` | `manage_options`, `manage_network` for network items |
| `axle_leftovers_network_sites` | `int[] $ids` | the sites a network sweep visits: every live site |
| `axle_leftovers_network_site_limit` | `int $limit` | 500; kept between 1 and 10000 |
| `axle_leftovers_core_items` | `array $items` | type => core names never listed |
| `axle_leftovers_protected_items` | `array $items` | the plugin's own tables, options, cron hooks and folder |
| `axle_leftovers_item_types` | `array $types` | type => label; remove a type to skip it |
| `axle_leftovers_protected_themes` | `string[] $stylesheets` | installed theme folders, the active theme and its parent; add folders to treat more themes as installed |
| `axle_leftovers_item_capability` | `string $cap, string $type` | `edit_theme_options` for `template` and `globalstyles`, `edit_css` for `customcss`, `promote_users` for `role` and `cap`, `edit_users` for `usermeta`, `delete_others_posts` for `posttype`, `manage_categories` for `taxonomy`, otherwise the plugin's capability; checked on top of it |
| `axle_leftovers_post_batch_size` | `int $size` | 500 (10 to 5000) posts or terms per query for theme, post type and taxonomy content |
| `axle_leftovers_observe_days` | `int $days` | 7 (1 to 365), from Settings: how long a post type or taxonomy must go unregistered |
| `axle_leftovers_observe_kinds` | `string[] $kinds` | `front`, `admin`; kinds of request that must have been watched the whole period (also `rest`, `cron`, `ajax`, `cli`) |
| `axle_leftovers_request_kind` | `string $kind` | the kind Leftovers files the current request under |
| `axle_leftovers_content_max_rows` | `int $rows` | 100000 (1000 and up, 0 for no limit): most rows one item may hold to move in a web request |
| `axle_leftovers_sample_size` | `int $size` | 5 (1 to 20) example titles per item |
| `axle_leftovers_content_sample` | `array $sample, string $type, string $name` | titles, dates (GMT) and statuses shown for a post type or taxonomy |
| `axle_leftovers_content_health_threshold` | `int $rows` | 1: posts and terms of unregistered types that make the Site Health test recommended |
| `axle_leftovers_owner` | `array $result, string $type, string $name` | owner, owner_name, confidence, evidence, in_use, in_use_by |
| `axle_leftovers_confidence_levels` | `array $levels` | certain, likely, guess, unknown labels |
| `axle_leftovers_shared_library_patterns` | `array $patterns` | type => regular expression: items of libraries many plugins bundle (Action Scheduler tables and options by default) that the runtime recorder never credits to one plugin |
| `axle_leftovers_signature` | `array $signature, string $slug, string $version` | names the plugin's or theme's code uses (`$slug` is `theme:<folder>` for a theme) |
| `axle_leftovers_dataset` | `array $plugins` | the bundled list merged with the downloaded full list |
| `axle_leftovers_lookup_enabled` | `bool $enabled` | true; the setting must be on too, so a filter can only turn the lookup off |
| `axle_leftovers_lookup_endpoint` | `string $endpoint` | `https://veloria.dev/api/v1/search/` (HTTPS only) |
| `axle_leftovers_lookup_term` | `string $term, string $type, string $name` | the escaped item name; the only thing a lookup sends |
| `axle_leftovers_lookup_min_interval` | `int $seconds` | 30 (1 to 3600) |
| `axle_leftovers_lookup_cache_days` | `int $days` | 30 (1 to 365) |
| `axle_leftovers_lookup_max_candidates` | `int $max` | 5 (1 to 20) |
| `axle_leftovers_lookup_max_matches` | `int $max` | 20 (1 to 200); a name in more plugins has no owner |
| `axle_leftovers_lookup_polls` | `int $polls` | 4 (1 to 10), each counts toward the service limit |
| `axle_leftovers_lookup_poll_interval` | `int $seconds` | 2 (0 to 10) |
| `axle_leftovers_dataset_download_enabled` | `bool $enabled` | true; the setting must be on too |
| `axle_leftovers_dataset_url` | `string $url` | `https://raw.githubusercontent.com/aryanjasala/axle-leftovers/signatures/signatures.json.gz` (HTTPS only; the checksum is this plus `.sha256`) |
| `axle_leftovers_dataset_max_bytes` | `int $bytes` | 15 MB (100 KB to 100 MB) |
| `axle_leftovers_scan_batch_size` | `int $rows` | 20000 (100 to 1000000) |
| `axle_leftovers_meta_batch_size` | `int $rows` | 1000 (10 to 10000) |
| `axle_leftovers_action_batch_size` | `int $rows` | 500 (50 to 5000), Action Scheduler actions copied, deleted or restored per query |
| `axle_leftovers_delete_preview` | `array $preview, string $plugin` | The preview shown before a plugin is deleted: slug, counts, bytes, total, items |
| `axle_leftovers_delete_trash_confidences` | `string[] $levels, string $slug` | `certain`: what a delete with "move its data to the trash" moves without asking again |
| `axle_leftovers_export_max_bytes` | `int $bytes` | 200 MB, from Settings |
| `axle_leftovers_keep_exports` | `bool $keep` | false, from Settings |
| `axle_leftovers_retention_days` | `int $days` | 30 (1 to 3650), from Settings |
| `axle_leftovers_reference_check_paths` | `string[] $paths` | active plugins, theme, mu-plugins, drop-ins |
| `axle_leftovers_list_unowned_transients` | `bool $list, string $name` | false: transients nobody owns are left out of the scan, because they expire on their own and fill the scan state on big sites |
| `axle_leftovers_can_trash` | `bool\|WP_Error $allowed, array $item` | true; runs after the safety checks, which still apply |
| `axle_leftovers_require_typed_confirmation` | `bool $required, string $confidence` | true for guess and unknown (cannot be turned off for those); posts and terms always need it, whatever this returns |
| `axle_leftovers_uninstall_trash_policy` | `string $policy` | `purge`, or `restore` |
| `axle_leftovers_notice_message` | `string $message, string $slug, array $counts` | "Acme left 2 tables and 12 options." or "Old Theme left 1 option and 14 template changes." (`$slug` is `theme:<folder>` for a theme) |
| `axle_leftovers_track_meta_keys` | `bool $track, string $meta_type` | true, from Settings |
| `axle_leftovers_messages` | `array $messages` | every refusal and error; a template must keep its placeholders |
| `axle_leftovers_reinstall_mode` | `string $mode, string $slug` | `ask`, or `off` when Settings > Reinstalls is off. `ask` stops an activation on the screen at a preview (and WP-CLI with the commands to run), `restore` brings back what clashes with nothing, with no question, `off` does nothing |
| `axle_leftovers_reinstall_hide_value` | `bool $hide, string $name` | true for names that look like a key, secret, token, password, salt, licence or auth: the preview shows a length, not the value |
| `axle_leftovers_reinstall_preview_length` | `int $length` | 160 (20 to 2000) characters of a value in the preview |
| `axle_leftovers_reinstall_log_size` | `int $size` | 20 (1 to 200) restores kept for Undo |

Example: never touch anything named `legacy_*`.

```php
add_filter( 'axle_leftovers_can_trash', function ( $allowed, $item ) {
	return 0 === strpos( $item['name'], 'legacy_' ) ? new WP_Error( 'keep', 'Legacy data stays.' ) : $allowed;
}, 10, 2 );
```

### Actions

| Action | Arguments |
| --- | --- |
| `axle_leftovers_scan_started` | `bool $rescan_signatures` |
| `axle_leftovers_scan_finished` | `array[] $items` |
| `axle_leftovers_network_scan_started` | `int[] $ids` (a network sweep starts) |
| `axle_leftovers_network_site_scanned` | `int $id, array $summary` (one site's scan is done: label, owners, unknown count) |
| `axle_leftovers_network_scan_finished` | `array $owners` (every site is scanned) |
| `axle_leftovers_network_before_trash` | `string $owner, int[] $ids` |
| `axle_leftovers_network_trashed` | `string $owner, array $results` (per site: status, batch, count, message) |
| `axle_leftovers_network_restored` | `string $owner, array $results` |
| `axle_leftovers_delete_planned` | `string $slug, int $user` (a plugin is being deleted with the choice to move its data to the trash) |
| `axle_leftovers_delete_trashed` | `string $slug, string $batch, int $count` (that data was moved) |
| `axle_leftovers_plugin_recorded` | `array $entry, bool $is_new` |
| `axle_leftovers_plugin_removed` | `array $entry, string $how` (admin, cli, outside); also for themes, with `theme:<folder>` as the slug |
| `axle_leftovers_theme_switched` | `string $new, string $old` (theme folders) |
| `axle_leftovers_theme_removed` | `string $stylesheet, array\|null $entry` (a theme deleted from wp-admin or WP-CLI) |
| `axle_leftovers_settings_saved` | `array $new, array $old` |
| `axle_leftovers_observation_recorded` | `string $kind, array $state` (the observation record was written: a first sighting, or a refresh after an hour) |
| `axle_leftovers_item_first_seen` | `string $type, string $name, string $owner, string $evidence` |
| `axle_leftovers_exported` | `string $batch, string $file, array $item` |
| `axle_leftovers_before_trash` | `array[] $items, string $batch` |
| `axle_leftovers_trashed` | `string $batch, array[] $rows` |
| `axle_leftovers_trash_failed` | `array $item, WP_Error $error, string $batch` (the batch was rolled back) |
| `axle_leftovers_before_restore` | `array[] $rows, string $batch` |
| `axle_leftovers_restored` | `array[] $rows, string $batch` |
| `axle_leftovers_restore_failed` | `array $row, WP_Error $error` |
| `axle_leftovers_purged` | `array[] $rows` |
| `axle_leftovers_lookup_done` | `array $result, string $type, string $name` (also when nothing matched) |
| `axle_leftovers_dataset_downloaded` | `array $meta` (built, count, fetched_gmt, size, sha256) |
| `axle_leftovers_dataset_removed` | (the downloaded list was deleted) |
| `axle_leftovers_reinstall_detected` | `string $slug, array $counts, string $context` (a plugin is about to be activated and the trash holds data it left; context is screen, cli or other) |
| `axle_leftovers_reinstall_restored` | `array $entry` (id, slug, gmt, user, source, restored, swapped). The items also fire `axle_leftovers_restored`, and the data put in the trash first fires `axle_leftovers_trashed`, with the same arguments as always |
| `axle_leftovers_reinstall_undone` | `array $entry` |
| `axle_leftovers_reinstall_decided` | `string $slug, string $state` (skipped, handled, dismissed, or empty when forgotten) |

Example: log every trash in your own audit log.

```php
add_action( 'axle_leftovers_trashed', function ( $batch, $rows ) {
	my_audit_log( 'Leftovers batch ' . $batch, wp_list_pluck( $rows, 'name' ) );
}, 10, 2 );
```

### JavaScript (`wp.hooks`)

| Hook | Type | Arguments |
| --- | --- | --- |
| `axleLeftovers.confirmMessage` | filter | `message, { items }` |
| `axleLeftovers.trashed` | action | `{ batch, items }` |
| `axleLeftovers.restored` | action | `{ restored, failed }` |
| `axleLeftovers.reinstalled` | action | `{ id }` (after a reinstall restore, with its Undo ID) |

```js
wp.hooks.addFilter( 'axleLeftovers.confirmMessage', 'my-plugin', ( message, { items } ) => `${ message }\n\nTake a backup first?` );
```

### For other plugins

```php
$who = \AryanX\Axle\Leftovers\owner_of( 'option', 'acme_settings' );
// array( 'owner' => 'acme', 'owner_name' => 'Acme', 'confidence' => 'likely', 'evidence' => array( ... ), 'in_use' => false, 'in_use_by' => '' )
```

## Abilities (WordPress 6.9+)

| Ability | Annotations | Input |
| --- | --- | --- |
| `axle-leftovers/list-leftovers` | readonly | `plugin`, `theme`, `kind` (plugin, theme, mu-plugin), `type`, `confidence` |
| `axle-leftovers/get-item` | readonly | `type`, `name`; for `posttype` and `taxonomy` the result has a `summary` with status counts, dates, meta, comments, relationships and example titles |
| `axle-leftovers/list-trash` | readonly | |
| `axle-leftovers/trash-items` | destructive | `items` (type, name), `confirm_names` |
| `axle-leftovers/restore-items` | idempotent, not destructive | `batch` or `items` (trash IDs) |
| `axle-leftovers/purge-trash` | destructive, idempotent | `older_than`, `batch` |
| `axle-leftovers/rescan` | not readonly | `rescan_signatures` |
| `axle-leftovers/lookup-item` | not readonly, idempotent | `type`, `name`, `refresh` |
| `axle-leftovers/get-observation` | readonly | |
| `axle-leftovers/get-settings` | readonly | |
| `axle-leftovers/update-settings` | not readonly, idempotent | any of the settings |
| `axle-leftovers/download-dataset` | not readonly, idempotent | |
| `axle-leftovers/delete-dataset` | destructive, idempotent | |
| `axle-leftovers/preview-reinstall` | readonly | `plugin` (empty: installed plugins with data in the trash) |
| `axle-leftovers/restore-reinstall` | not readonly, not destructive | `plugin`, `items` (trash item ID => `restore` or `use_old`); returns an `undo` ID in `entry.id` |
| `axle-leftovers/undo-reinstall` | not readonly, not destructive | `id` |

Permission: the `axle_leftovers_capability` capability, plus the capability of each item's type (see `axle_leftovers_item_capability`) and the network capability for network items. A user without them does not see those items and cannot trash or restore them. Items carry `owner_kind` (plugin, theme or mu-plugin).

## REST

`axle-leftovers/v1`: `GET /items` (`plugin`, `theme`, `kind`, `type`, `confidence`), `GET /trash`, `POST /trash` (`items`, `confirm_names`), `DELETE /trash` (`older_than`, `batch`), `POST /restore` (`batch`, `items`), `POST /scan`, `GET /content` (`type`, `name`: one post type or taxonomy item with its summary), `GET /preview` (`plugins[]`: what installed plugins wrote, before a delete; needs `delete_plugins` too), `GET /reinstall` (`plugin`), `POST /reinstall/restore` (`plugin`, `items`), `POST /reinstall/undo` (`id`), `GET /observation`, `GET /notice`. Same capability.

## WP-CLI

| Command | What it does |
| --- | --- |
| `wp axle-leftovers list [--plugin=] [--theme=] [--kind=] [--type=] [--confidence=] [--format=]` | Listed leftovers (`--type=posttype` or `--type=taxonomy` for content); `--plugin=` (empty) for unknown items, `--theme=<folder>` for one deleted theme, `--kind=plugin\|theme` |
| `wp axle-leftovers show <type> <name> [--format=]` | One item with its evidence |
| `wp axle-leftovers observe [<type> <name>] [--format=]` | Which kinds of request were watched, since when, and when the first unregistered type can be listed; with a type and a name, where that one stands (registered, recent, watching, unregistered) |
| `wp axle-leftovers scan [--rescan-signatures]` | Scan now |
| `wp axle-leftovers preview <plugin> [--format=]` | What an installed plugin wrote that still exists, before it is deleted |
| `wp axle-leftovers export <type> <name>... [--output=]` | Export without trashing |
| `wp axle-leftovers trash <type> <name>... [--plugin=<slug>] [--theme=<folder>] [--yes]` | Move to the trash; typed names confirm Guess and Unknown items; `--theme=` moves everything a deleted theme left |
| `wp axle-leftovers network scan\|list\|trash <owner>\|restore <owner> [--sites=] [--yes] [--format=]` | Multisite: scan every site, list what each owner left and where, move it to every site's trash, put it back |
| `wp axle-leftovers restore <batch-id\|item-id>` | Restore a batch or one item |
| `wp axle-leftovers trash list [--format=]` | The trash |
| `wp axle-leftovers trash purge [--older-than=<days>] [--yes]` | Delete for good |
| `wp axle-leftovers ledger list [--format=]` / `ledger show <slug>` | Plugins seen |
| `wp axle-leftovers lookup <type> <name> [--refresh] [--format=]` | Online lookup of an Unknown item (needs the setting) |
| `wp axle-leftovers settings [list\|get <key>\|set <key> <value>]` | The settings |
| `wp axle-leftovers dataset download\|status\|delete` | The full signature list (download needs the setting) |
| `wp axle-leftovers reinstall list\|preview <plugin>\|restore <plugin> [--use-old=<names>]\|skip <plugin>\|undo <id>` | A reinstalled plugin's data: what the trash holds, restore it (what clashes stays unless named in `--use-old`), start fresh, or undo |

## Site Health

- Recommended: options left by deleted plugins add more than 100 KB of autoloaded data to every request.
- Recommended: an installed plugin has data waiting in the trash that nobody has looked at (it may have started from scratch).
- Recommended: posts or terms belong to post types and taxonomies nothing registers any more.

## Data and privacy

- Table `{prefix}axle_leftovers_ledger`: plugins and themes (as `theme:<folder>`) seen, their version, removal, sources and code signature.
- Table `{prefix}axle_leftovers_seen`: item type, name, owner, first seen, evidence. One row per distinct name.
- Table `{prefix}axle_leftovers_trash`: one row per trashed item: batch, type, name, owner, confidence, payload, locations, size, export, user, dates, status.
- Option `axle_leftovers_reinstall` (not autoloaded): decisions per plugin (skipped, handled, dismissed) and the last restores with their Undo data. The user who restored is anonymised by the eraser and listed by the exporter.
- Option `axle_leftovers_observed`: when each kind of request was first and last seen, and when each post type and taxonomy was last seen registered (autoloaded, a few KB).
- Options `axle_leftovers_settings`, `axle_leftovers_scan` (cached results, not autoloaded), `axle_leftovers_lookups` (cached online lookups, not autoloaded), `axle_leftovers_dataset_meta` (date and count of the downloaded list, not autoloaded), `axle_leftovers_db_version`.
- User meta `axle_leftovers_steps_dismissed`: set when a user hides the Get started card. It holds no personal data and is removed on uninstall.
- Folder `uploads/axle-leftovers/` with `exports/`, `trash/` and `dataset/`, with deny rules.
- Cron `axle_leftovers_daily` (purge and rescan) and `axle_leftovers_scan_step` (background scan steps).

Deleting Leftovers while the trash holds items deletes them for good, so the Plugins screen shows a warning under its row while the trash is not empty.

The privacy exporter lists the items a user trashed, and trashed post type batches that hold posts they wrote or comments they left (matched by user ID, or by a one-way hash of the comment email stored in the trash row). The eraser purges trashed batches that hold the user's meta, posts or comments, and removes the user from trash records. Uninstall purges the trash (or restores it, with the filter), then removes the tables, options, cron events, transients and folder.

## A reinstalled plugin gets its data back

When a plugin whose items are in the trash is activated again, Leftovers acts on `activate_plugin`, before the plugin's code and activation hook run. Activation would create empty tables and options under the same names, and a restore is refused after that.

- On the screen the activation stops at a preview (`Tools > Leftovers`, with `reinstall=<slug>`). Each item is free (restores as it was), a clash (the plugin already wrote its own; both sides are shown), identical, taken (stays in the trash) or gone. Free items are checked. A clash keeps what the plugin wrote unless you pick the old data for that item, and then the current data goes to the trash first. Buttons: Restore selected and activate, Activate without restoring.
- In WP-CLI the activation stops with the commands to run. `wp axle-leftovers reinstall restore <plugin>` then `wp plugin activate <plugin>`.
- On AJAX, REST and cron requests, and with the `restore` mode, only what clashes with nothing is restored.
- If the plugin is active already (it started from scratch), By owner and the Plugins screen offer the same preview. Clashes of tables and options can be chosen item by item. Other clashes stay in the trash.
- Every restore is logged and has Undo (a link on the notice, on By owner and on the Plugins screen, or `reinstall undo <id>`): what came back goes into the trash again, and what it replaced comes back. Trashed posts of a removed post type: the media attached to them stayed in the Media Library with a missing parent until the posts are restored.

## Network sweep (multisite)

Delete a plugin from the network and every site that used it keeps its own tables and options. In Network Admin, Settings > Leftovers > All sites:

1. **Scan all sites** visits the sites one after another in time-boxed steps (press Continue scanning until every site is done). Each site keeps its own scan, and the sweep keeps only a small summary of each: the owners, how many items, how big.
2. The table lists every owner with the sites it left items on and a link to each site's own Leftovers screen.
3. **Move to trash everywhere** exports the owner's items on each site and moves them to that site's own trash, one batch per site. Items that need a typed name (anything but Certain, and posts and terms) are held back on that site, and the result says how many. A site that fails does not stop the others.
4. **Restore everywhere** puts the batches of the last sweep back. A site's admin can also restore its own batch from Tools > Leftovers > Trash.

A site that never saw the plugin still names what it left: the sweep copies the main site's ledger entries for removed plugins into each site before scanning it. Capabilities are checked per item on each site, so a network admin sees everything and nobody else can reach the sweep. The sweep's summary is one network option that is removed at uninstall. WP-CLI: `wp axle-leftovers network scan|list|trash <owner>|restore <owner>`.

## Limits in 1.0

- Theme content restore refuses when a post ID exists again, and does not merge with edits made to the same theme since.
- Attachments whose parent is a post of a removed post type are not moved, and keep a parent ID that points at nothing.
- A post type that registers only on a request nobody makes (a rare admin screen) can be listed by mistake after the watch period; the live check and the typed name are the safety net, and the export makes it undoable.
- A term link to a post that is gone, or to a term of an unregistered taxonomy that is gone, is not restored.
- Moving a very large item in a web request is refused above the row limit; WP-CLI has none, and runs the same batches.
- Columns plugins added to core tables are not listed.
- A capability granted to single users (not through a role) is not removed.
- The dataset lists every name a plugin's code mentions, including names it reads from other plugins (importers), so a dataset match is Likely, not Certain.
- Folder moves need the trash folder on the same file system as uploads.
- A reinstall restore reads the trash by plugin folder name: a plugin that comes back under another folder is not matched. Themes are not covered.
- The network sweep covers site tables, options, cron events, meta, roles, folders and the rest that a site's own scan lists. Network-wide items stay on the network screen's By owner tab, and the sweep visits at most 500 sites a run unless the filter raises it.
- Only tables and options can be chosen item by item when they clash. Cron events, roles, capabilities, meta, folders, posts and terms that exist again stay in the trash.
