# Bauhaus Extra Metadata for Tainacan

Extra metadata types for [Tainacan](https://tainacan.org/), packaged as an independent add-on plugin.

> This is an independent add-on developed by Bauhaus Tech. It is **not affiliated with, endorsed by, or part of** the Tainacan project.

## Metadata types

### Formatted Text

A metadata type edited with a constrained WordPress TinyMCE editor. The toolbar exposes exactly four kinds of formatting:

- **bold**
- *italic*
- ordered / unordered **lists**
- **links** (with custom link text)

Everything the editor and the server keep is limited to: `a[href|target|rel|title]`, `p`, `br`, `b`/`strong`, `i`/`em`, `ul`, `ol`, `li`.

## Why links need special handling

Tainacan sanitizes every metadata value on save in `Repository::sanitize_value()`, which runs `wp_kses()` with the `post` allowlist **minus `<a>`**. That strips anchor tags from *all* metadata, which is why the built-in Text / Text area types cannot store a link with custom text.

To keep links, the Formatted Text type stores each `<a>` as a bracket token that survives `wp_kses()`:

```
[bauhaus_tnc_link h="<base64url(href)>"]visible text[/bauhaus_tnc_link]
```

- **Encode** happens server-side in the type's `validate()` (`Link_Encoder::encode()`), which runs on every write path — item form, REST, and CSV import — right before Tainacan sanitizes the value.
- **Decode** happens in `get_value_as_html()` (`Link_Encoder::decode()`) and, client-side, when loading a value into the editor. The token is also registered as a shortcode as a safety net.
- The `href` is base64url-encoded, so no URL — however exotic — can break the token or leak special characters, and the decode regex is unambiguous.

See the inline docs in `includes/class-link-encoder.php` for the full rationale and edge cases.

## How the type is registered

On `plugins_loaded`, the plugin calls Tainacan's already-instantiated metadata type helper singleton directly (it does **not** listen for the `tainacan-register-metadata-type` action — Tainacan fires that at plugin *include* time, before `plugins_loaded`, so a listener would be too late). The helper:

1. registers the PHP class (`Bauhaus\ExtraMetadataForTainacan\Metadata_Types\Formatted_Text`) with Tainacan's metadata repository, and
2. enqueues `assets/js/formatted-text-metadata-type.js` as a dependency of the Tainacan admin bundle.

That script registers a Vue 3 component on `window.tainacan_extra_components`, which Tainacan registers before its admin app boots. No build step is required — the component is hand-written JS using a Vue template string (Tainacan ships the Vue runtime compiler).

## Development

```bash
composer install     # install dev dependencies (PHPUnit)
bin/run-tests.sh      # run the unit tests
bin/build-zip.sh      # build the distributable zip (build/<slug> + <slug>-<version>.zip)
bin/plugin-check.sh   # run the WordPress Plugin Check against the built plugin
```

Requirements: WordPress ≥ 5.5, PHP ≥ 7.4, and an active Tainacan install.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
