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

An independent add-on by Bauhaus Tech that extends the metadata types available in [Tainacan](https://tainacan.org/). Version 1.0.0 includes **Sequential ID**.

Configure a prefix, suffix, minimum digit count, and starting number to produce identifiers such as `AB00001XZ`. The server assigns the identifier on the item's first save as a draft, published, private, pending, or scheduled item. The item editor displays a read-only field that cataloguers can select and copy. An item awaiting assignment can show a preview. The preview reserves no number, so the final ID can differ if another item is saved first.

The prefix and suffix each accept up to 64 Unicode code points. Letters, accents, numbers, punctuation, symbols and ordinary spaces are allowed. Angle brackets and ampersands appear as literal text. Spaces can sit next to the number, as in `Nº 00042 A`. The prefix cannot start with a space and the suffix cannot end with one. The plugin rejects control characters, line breaks and invisible formatting characters. If an older field has invalid settings, correct them to resume numbering.

= Numbering strategies =

* **Always increment** starts at the counter plus one, or the configured starting number if it is higher. Permanent deletions leave the counter in place.
* **Fill gaps** reuses the smallest available number from the free list. Permanent item deletions can return numbers to the list, which holds up to 10,000 entries. Trashed items keep their IDs.

Add Sequential ID as a top-level field. Each ID belongs to an item, so Tainacan rejects it as a child of Compound metadata. Set the padding width to 1–64 digits and the start to a whole number from 0 through the server's `PHP_INT_MAX`. For older settings, the plugin limits padding to this range and uses 1 for an invalid start. Existing IDs stay unchanged.

If the counter is invalid or has reached the integer limit, **Fill gaps** can still use eligible numbers from the free list. When no number is available, the item saves, the editor identifies the affected fields, and the preview returns HTTP 409. Check the counter before retrying.

Each field has its own sequence. Both strategies check formatted candidates against stored IDs before assignment, and numbers wider than the configured digit count grow to fit. On first assignment, the plugin uses existing matching IDs to initialize the counter and, for **Fill gaps**, to recover available numbers.

= Duplicate policy =

* **Allow** (default) stores IDs supplied by imports or the REST API.
* **Reject** refuses a value during metadata validation if another item holds it. The check excludes the item being edited.
* **Replace on collision** checks the first stored ID when the item is saved. If another item holds that ID, the plugin assigns the next available one and preserves any additional values in the field.

The item editor displays a warning under a duplicated ID. The metadata settings show the number of duplicated values for the field.

= WP-CLI audit =

Run the command from the WordPress installation with Tainacan and the add-on active. Use WP-CLI's `--path` option to point to another installation, or `--url` to target a site in a multisite network.

    wp bemft audit-sequential-ids
    wp bemft audit-sequential-ids --format=json
    wp help bemft audit-sequential-ids

The audit is read-only and scans stored values for every Sequential ID field on the selected site, including IDs retained by trashed items. It reports one row per duplicated value in a field. The default `table` format shows those rows and a summary. Warnings for affected fields go to standard error.

`--format=json` uses the same columns. `metadatum` is the numeric field ID, `value` is the duplicated identifier, and `items` is a comma-separated string of matching item post IDs. Plain integer identifiers such as `42` can appear as JSON numbers. For example, a report can look like this.

    [
      {"metadatum": 42, "value": "AB00001XZ", "items": "104, 119"}
    ]

With Sequential ID fields and no duplicates, JSON output is `[]`. A site with no Sequential ID fields prints `No Sequential ID metadata found.` in either format.

= REST API =

Use the WordPress REST root and the numeric ID of a Sequential ID field.

* `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/preview` returns the integer candidate as `next_number` and the formatted ID as `next`. The preview is read-only.
* `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/duplicates` returns the number of duplicated values in `count` and their matching item IDs in `duplicates`. An empty result has `duplicates: []`.
* Add `?count_only=1` to the duplicates request to get only `count`, the number of duplicated values shown in the field settings.
* Add `?value=AB00001XZ&exclude_item=104` to the duplicates request to check one value. The response includes the queried `value` and `other_items`, the count of matching stored rows after excluding item `104`. The exclusion is optional.

Both routes require read access to the field. For collection fields, you must also be able to read the collection and edit its items. For repository-level fields, you need Tainacan’s `tnc_rep_edit_metadata` capability. Duplicate reports and counts include only items you can read in collections where the field is visible to you.

== Installation ==

1. Make sure Tainacan is installed and active.
2. Upload the `bauhaus-extra-metadata-for-tainacan` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins → Add New → Upload Plugin**.
3. Activate the plugin through the "Plugins" menu in WordPress.
4. Edit a Tainacan collection, add a metadatum, and choose **Sequential ID** as its type.

== Frequently Asked Questions ==

= How do I import Sequential IDs from a CSV? =

Activate the add-on on the destination site, create a **Sequential ID** field in the destination collection, and map the CSV column to that field. The importer's automatic **Create metadatum** option treats the exported `sequential_id` column type as ordinary **Text**. For a migration, copy the ID format, starting number, numbering strategy, and duplicate policy from the source field.

To generate IDs for new items, leave the ID column unmapped or leave individual cells blank. Those items receive an ID on save.

With **Allow** (default), the importer keeps supplied IDs, including duplicates. **Reject** logs an error and skips the colliding value. The rest of the row can still import. With **Replace on collision**, the plugin assigns a new ID when the importer saves the item after writing its metadata.

= How do I export Sequential IDs? =

Tainacan's CSV and XLSX exporters include the stored IDs when you export without a metadata mapper. If you select a mapper such as Dublin Core, map the **Sequential ID** field to the element you want to export, such as `dc:identifier`.

When opening a CSV in a spreadsheet, import the ID column as text to preserve leading zeros in values such as `00007`. Tainacan's CSV and XLSX exporters write the literal value `0` as a blank cell.

= I deleted items — do their numbers come back? =

With the *fill gaps* strategy, yes: permanently deleted items' numbers are reused smallest-first. Trashed items keep their numbers reserved until the trash is emptied. With *always increment*, numbers are never reused.

= How do I rebuild a sequence? =

Pause writes to the field's items before deleting its two WordPress options. Use the Sequential ID field ID in each option name. These commands show a reset for field `42`.

    wp option delete bemft_seqid_hw_42
    wp option delete bemft_seqid_pool_42

The next assignment seeds the counter from the IDs currently stored. With **Fill gaps**, it also recovers up to 10,000 gaps. A reset can make previously issued numbers available again if their values have been deleted.

== Screenshots ==

1. An assigned Sequential ID appears in a read-only field in Tainacan's item editor.
2. Configure the ID format, numbering strategy, and duplicate policy in the metadata settings.
3. A new item shows a preview of the next available ID before it is saved.

== Changelog ==

= 1.0.0 =
* Initial release of the Sequential ID metadata type with a read-only item editor field, configurable ID format, and automatic assignment.
* Supports always-increment and gap-filling numbering, with a persisted list of IDs available for reuse.
* Adds allow, reject, and replace-on-collision duplicate policies and duplicate auditing in the editor, REST API, and WP-CLI.
