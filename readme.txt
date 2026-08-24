=== Bauhaus Extra Metadata for Tainacan ===
Contributors: bauhaustech, marvila
Tags: tainacan, metadata, html, rich-text, editor
Requires at least: 5.5
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds extra metadata types to Tainacan: a Formatted Text type (bold, italic, lists, links) and a Sequential ID type for automatic item numbering.

== Description ==

This add-on extends [Tainacan](https://tainacan.org/) with additional metadata types for your collections.

The first type it provides is a **Formatted Text metadata type**: a metadata field edited through a constrained rich-text (TinyMCE) editor offering exactly four kinds of formatting — **bold**, *italic*, ordered/unordered **lists**, and **links**. It is meant for descriptive fields that need light formatting without exposing curators to raw HTML or to the full power of a page editor.

Links are the key reason this type exists. Tainacan's built-in *Text* and *Text area* metadata deliberately strip anchor (`<a>`) tags when a value is saved, so you cannot store a link with custom text. This type preserves links by storing them in a safe, sanitized form and restoring them when the value is displayed.

It also provides a **Sequential ID metadata type**: a read-only, automatic identifier for cataloguing and auto-numbering items. You configure a prefix, suffix, number of digits, and a start number (e.g. `AB00001XZ`), and each new item receives the next number automatically. Two numbering strategies are offered: *always increment* (never reuses a number, even after deletions) and *fill gaps* (reuses the numbers freed by deleted items — so if `AB0001` and `AB0004` are in use, the next assigned is `AB0002`, then `AB0003`, then `AB0005`). Numbers are assigned server-side under a lock, so concurrent saves never collide, and re-saving or re-importing an item never changes its number.

This is an independent add-on developed by Bauhaus Tech. It is **not affiliated with, endorsed by, or part of** the Tainacan project.

= Features =

* A new **Formatted Text** metadata type available wherever you add metadata to a collection.
* Constrained editor: bold, italic, bullet and numbered lists, links (and nothing else).
* Full link support with custom link text, including on multiple-value and imported metadata.
* Server-side sanitization: stored and displayed values are always passed through a strict allowlist, so the field cannot be used to inject unsafe markup.
* Graceful fallback to a plain text field if the WordPress editor is unavailable.
* Sequential ID: automatic, read-only item numbering with a configurable prefix, suffix, digit count and start number.
* Two numbering strategies — always increment (never reuse) or fill gaps (reuse freed numbers) — assigned concurrency-safely on save.

== Installation ==

1. Make sure Tainacan is installed and active.
2. Upload the `bauhaus-extra-metadata-for-tainacan` folder to `/wp-content/plugins/`, or install the ZIP via **Plugins → Add New → Upload Plugin**.
3. Activate the plugin through the "Plugins" menu in WordPress.
4. Edit a Tainacan collection, add a metadatum, and choose **Formatted Text** as its type.

== Frequently Asked Questions ==

= Why do I need this for links? When Tainacan's own text field won't keep them? =

Tainacan sanitizes every metadata value on save and removes `<a>` tags in the process, for all metadata types. This plugin's Formatted Text type stores links in a token form that survives that sanitization and rebuilds the real link (validated and escaped) when the value is shown.

= Is the stored value valid HTML? =

Displayed output is always real, sanitized HTML. Internally, links are kept as a bracket token (a registered shortcode) until display. Every Tainacan-native way of reading the value — the public theme, faceted search, and CSV/spreadsheet export — decodes this automatically. Only code that reads the raw post meta directly would see the token form.

= Which HTML tags are allowed? =

`a` (with `href`, `target`, `rel`, `title`), `p`, `br`, `b`/`strong`, `i`/`em`, `ul`, `ol`, `li`. Everything else is stripped.

= Does it work with CSV import? =

Yes. Map a column to a Formatted Text metadatum as usual. Formatting and links in the imported HTML are preserved through the same sanitization path.

== Changelog ==

= Unreleased =
* Performance: fill-gaps numbering no longer scans every stored value on each assignment (O(n) per save, O(n²) across a bulk import). Freed numbers are now kept in a persisted, size-capped free list fed when items are permanently deleted, making assignment constant-time for both strategies; existing sequences are migrated once from their current values, so previously created gaps keep being reused. Measured: ~200x faster numbering at 50k values, flat cost regardless of archive size.
* Duplicate handling: every candidate number is checked against stored values before being issued, so out-of-band values (imports, hand edits) above the counter are skipped instead of reissued later. New per-metadatum "Duplicates" option: allow (default), reject colliding saves/imports, or replace on collision with the next free number. Always-on duplicate audit: warning badges in the item and metadatum editors, a REST endpoint, and `wp bemft audit-sequential-ids`.

= 1.0.0 =
* Initial release. Adds the Formatted Text metadata type with a constrained editor (bold, italic, lists, links) and full link support that survives Tainacan's metadata sanitization, and the Sequential ID metadata type for concurrency-safe automatic item numbering (prefix/suffix/digits/start, with increment or gap-filling strategies).
