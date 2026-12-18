=== Bauhaus Extra Metadata for Tainacan ===
Contributors: bauhaustech, marvila
Tags: tainacan, metadata, sequential, id, numbering
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic, read-only Sequential IDs for Tainacan items, with increment or gap-filling strategies and duplicate auditing.

== Description ==

This add-on extends the metadata types available in [Tainacan](https://tainacan.org/). Version 1.0.0 includes **Sequential ID**, an automatic identifier for cataloguing items. Configure a prefix, suffix, minimum digit count, and starting number to produce IDs such as `AB00001XZ`.

Two numbering strategies are offered:

* *Always increment* — never reuses a number, even after deletions.
* *Fill gaps* — reuses the numbers freed by permanently deleted items, smallest first. An internal free list tracks available numbers.

Every candidate number is checked against stored values before being issued, so values written out-of-band (imports, hand edits) above the counter are skipped instead of duplicated later.

The item editor displays the ID in a read-only field that cataloguers can copy. An unnumbered item can show a preview before saving. The server assigns the final ID on the item's first save outside auto-draft or trash. An existing ID is replaced on save only when **Replace on collision** is active and another item holds the same identifier. Duplicate warnings appear in the editors, and the REST API and `wp bemft audit-sequential-ids` provide reports.

An independent add-on developed by Bauhaus Tech.

= Features =

* Sequential ID: automatic, read-only item numbering with a configurable prefix, suffix, digit count and start number.
* Two numbering strategies, with a stored counter and free list.
* Per-field duplicate policies for saved and imported identifiers.
* Duplicate audit: editor warning badges, REST endpoint and WP-CLI command.
* Graceful overflow: numbers wider than the digit count simply grow (`AB99999` → `AB100000`).

== Installation ==

1. Make sure Tainacan is installed and active.
2. Upload the `bauhaus-extra-metadata-for-tainacan` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins → Add New → Upload Plugin**.
3. Activate the plugin through the "Plugins" menu in WordPress.
4. Edit a Tainacan collection, add a metadatum, and choose **Sequential ID** as its type.

== Frequently Asked Questions ==

= What happens if two items end up with the same identifier? =

The plugin checks a generated ID against stored values before assigning it. **Allow** accepts an ID supplied through an import or the REST API, and the audit reports duplicates. **Reject** refuses a colliding value during metadata validation. **Replace on collision** checks the stored ID on item save and assigns the next available ID if another item holds it.

= Does it work with CSV import? =

Items imported without an ID receive one on save. Use **Reject** to flag colliding CSV values during validation. With **Replace on collision**, a duplicate stored ID is replaced when the importer saves the item after writing its metadata. Saving the affected item in Tainacan also runs the replacement check.

= I deleted items — do their numbers come back? =

With the *fill gaps* strategy, yes: permanently deleted items' numbers are reused smallest-first. Trashed items keep their numbers reserved until the trash is emptied. With *always increment*, numbers are never reused.

= How do I audit duplicate IDs with WP-CLI? =

Run `wp bemft audit-sequential-ids` from your WordPress installation with Tainacan and this add-on active. The read-only audit scans every Sequential ID field on the selected site. It reports the field ID, each duplicated value, and the matching item post IDs. Use `--format=json` for JSON output or `wp help bemft audit-sequential-ids` for options and examples. A site with no Sequential ID fields prints an informational message in either format.

== Screenshots ==

1. An assigned Sequential ID appears in a read-only field in Tainacan's item editor.
2. Configure the ID format, numbering strategy, and duplicate policy in the metadata settings.
3. A new item shows a preview of the next available ID before it is saved.

== Changelog ==

= 1.0.0 =
* Initial release of the Sequential ID metadata type with a read-only item editor field, configurable ID format, and automatic assignment.
* Supports always-increment and gap-filling numbering, with a persisted list of IDs available for reuse.
* Adds allow, reject, and replace-on-collision duplicate policies and duplicate auditing in the editor, REST API, and WP-CLI.
