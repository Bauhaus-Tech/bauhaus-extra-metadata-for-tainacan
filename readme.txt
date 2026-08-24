=== Bauhaus Extra Metadata for Tainacan ===
Contributors: bauhaustech, marvila
Tags: tainacan, metadata, sequential, id, numbering
Requires at least: 5.5
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds a Sequential ID metadata type to Tainacan: automatic, concurrency-safe item numbering with increment or fill-gaps strategies and duplicate auditing.

== Description ==

This add-on extends [Tainacan](https://tainacan.org/) with a **Sequential ID metadata type**: a read-only, automatic identifier for cataloguing and auto-numbering items. You configure a prefix, suffix, number of digits, and a start number (e.g. `AB00001XZ`), and each new item receives the next number automatically.

Two numbering strategies are offered:

* *Always increment* — never reuses a number, even after deletions.
* *Fill gaps* — reuses the numbers freed by permanently deleted items (so if `AB0001` and `AB0004` are in use, the next assigned is `AB0002`, then `AB0003`, then `AB0005`). Freed numbers are kept in an internal free list, making assignment constant-time regardless of archive size; gaps created before the list existed are recovered automatically on first use.

Every candidate number is checked against stored values before being issued, so values written out-of-band (imports, hand edits) above the counter are skipped instead of duplicated later.

Numbers are assigned server-side under a lock, so concurrent saves never collide, and re-saving or re-importing an item never changes its number. A per-metadatum **Duplicates** policy decides what happens when a saved or imported value is already held by another item: accept it as typed (allow), refuse the save/import (reject), or replace it with the next free number (replace on collision). An always-on audit — warning badges in the editors, a REST endpoint, and `wp bemft audit-sequential-ids` — reports any duplicated identifiers.

This is an independent add-on developed by Bauhaus Tech. It is **not affiliated with, endorsed by, or part of** the Tainacan project.

= Features =

* Sequential ID: automatic, read-only item numbering with a configurable prefix, suffix, digit count and start number.
* Two numbering strategies — always increment (never reuse) or fill gaps (reuse freed numbers) — assigned in constant time, concurrency-safely on save.
* Duplicate policies (allow / reject / replace on collision) enforced server-side on every write path: admin form, REST API and CSV import.
* Duplicate audit: editor warning badges, REST endpoint and WP-CLI command.
* Graceful overflow: numbers wider than the digit count simply grow (`AB99999` → `AB100000`).

== Installation ==

1. Make sure Tainacan is installed and active.
2. Upload the `bauhaus-extra-metadata-for-tainacan` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins → Add New → Upload Plugin**.
3. Activate the plugin through the "Plugins" menu in WordPress.
4. Edit a Tainacan collection, add a metadatum, and choose **Sequential ID** as its type.

== Frequently Asked Questions ==

= What happens if two items end up with the same identifier? =

The plugin prevents this by default wherever it can: every issued number is verified against stored values, and the per-metadatum Duplicates policy can reject colliding saves/imports or replace colliding values with the next free number. Values typed or imported while the "allow" policy is active are reported by the audit (editor badges, REST endpoint, `wp bemft audit-sequential-ids`).

= Does it work with CSV import? =

Yes. Items imported without a value receive their number automatically on save. If your CSV contains pre-existing identifiers, set the Duplicates policy to "reject" before importing to catch collisions row by row, or to "replace on collision" to have duplicates renumbered automatically.

= I deleted items — do their numbers come back? =

With the *fill gaps* strategy, yes: permanently deleted items' numbers are reused smallest-first. Trashed items keep their numbers reserved until the trash is emptied. With *always increment*, numbers are never reused.

== Changelog ==

= Unreleased =
* Removed the Formatted Text metadata type (no longer used). Existing metadata of that type will appear as unsupported in Tainacan; their stored `[bauhaus_tnc_link]` token values render as raw text unless migrated.
* Performance: fill-gaps numbering no longer scans every stored value on each assignment (O(n) per save, O(n²) across a bulk import). Freed numbers are now kept in a persisted, size-capped free list fed when items are permanently deleted, making assignment constant-time for both strategies; existing sequences are migrated once from their current values, so previously created gaps keep being reused. Measured: ~200x faster numbering at 50k values, flat cost regardless of archive size.
* Duplicate handling: every candidate number is checked against stored values before being issued, so out-of-band values (imports, hand edits) above the counter are skipped instead of reissued later. New per-metadatum "Duplicates" option: allow (default), reject colliding saves/imports, or replace on collision with the next free number. Always-on duplicate audit: warning badges in the item and metadatum editors, a REST endpoint, and `wp bemft audit-sequential-ids`.

= 1.0.0 =
* Initial release. Adds the Formatted Text metadata type with a constrained editor (bold, italic, lists, links) and full link support that survives Tainacan's metadata sanitization, and the Sequential ID metadata type for concurrency-safe automatic item numbering (prefix/suffix/digits/start, with increment or gap-filling strategies).
