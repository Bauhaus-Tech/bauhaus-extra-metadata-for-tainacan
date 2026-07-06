=== Bauhaus Extra Metadata for Tainacan ===
Contributors: bauhaustech, marvila
Tags: tainacan, metadata, html, rich-text, editor
Requires at least: 5.5
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds extra metadata types to Tainacan, starting with a Formatted Text type that supports bold, italic, lists and links.

== Description ==

This add-on extends [Tainacan](https://tainacan.org/) with additional metadata types for your collections.

The first type it provides is a **Formatted Text metadata type**: a metadata field edited through a constrained rich-text (TinyMCE) editor offering exactly four kinds of formatting — **bold**, *italic*, ordered/unordered **lists**, and **links**. It is meant for descriptive fields that need light formatting without exposing curators to raw HTML or to the full power of a page editor.

Links are the key reason this type exists. Tainacan's built-in *Text* and *Text area* metadata deliberately strip anchor (`<a>`) tags when a value is saved, so you cannot store a link with custom text. This type preserves links by storing them in a safe, sanitized form and restoring them when the value is displayed.

This is an independent add-on developed by Bauhaus Tech. It is **not affiliated with, endorsed by, or part of** the Tainacan project.

= Features =

* A new **Formatted Text** metadata type available wherever you add metadata to a collection.
* Constrained editor: bold, italic, bullet and numbered lists, links (and nothing else).
* Full link support with custom link text, including on multiple-value and imported metadata.
* Server-side sanitization: stored and displayed values are always passed through a strict allowlist, so the field cannot be used to inject unsafe markup.
* Graceful fallback to a plain text field if the WordPress editor is unavailable.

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

= 1.0.0 =
* Initial release. Adds the Formatted Text metadata type with a constrained editor (bold, italic, lists, links) and full link support that survives Tainacan's metadata sanitization.
