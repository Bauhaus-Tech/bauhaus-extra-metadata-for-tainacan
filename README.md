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

### Sequential ID

A read-only, automatic identifier for cataloguing items, composed as prefix + zero-padded number + suffix (e.g. `AB00042XZ`). You configure the prefix, suffix, digit count, start number and numbering strategy; catalogers never type the value. Numbers are assigned server-side on the item's first real save, under a per-sequence advisory lock (concurrent saves never collide), and are sticky: re-saving or re-importing an item never changes its number.

Two strategies are offered:

- **Always increment** — the next number is always one past the highest ever issued. Deleted numbers are never reused.
- **Fill gaps** — numbers freed by *permanently deleted* items go back into a free list and are reused smallest-first. This is the strategy detailed below.

### Finding duplicate identifiers

The type accepts imported/hand-set values verbatim, so it is possible for two items to end up holding the same identifier (e.g. importing a value that already exists). The plugin therefore ships an always-on duplicate audit:

- **Item edit form** — while editing an item whose Sequential ID is also held by another item, a warning appears under the field.
- **Metadatum editor** — when editing an existing Sequential ID metadatum that has duplicated values among its items, a warning shows the number of affected values.
- **REST** — `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/duplicates` returns `{ count, duplicates: { value: [item_ids] } }`; with `?value=AB0001&exclude_item=<item_id>` it returns how many other items hold that exact value.
- **WP-CLI** — `wp bemft audit-sequential-ids [--format=json]` audits every Sequential ID metadatum on the site and lists each duplicated value with its item IDs.

### Duplicate policy

Because imports and hand-set values are accepted verbatim, each Sequential ID metadatum also has a **Duplicates** option that decides what happens when a saved or imported value is already held by another item:

| Policy | Behavior |
|---|---|
| **Allow** (default) | Values are accepted as typed — identical to previous releases. Use the audit above to find any duplicates afterwards. |
| **Reject** | The save/import fails validation for that value (shown as a normal per-row error in the CSV importer). Re-saving an unchanged item never trips this: the check excludes the item's own stored value. |
| **Replace on collision** (`reassign`) | The item keeps its number if it is unique, but when its value is *duplicated* (typically an import artifact — several items imported with the same ID), the item is renumbered with the next available number on its next save/import run, under the same lock as regular assignment. Works with both numbering strategies: fresh numbers past the high-water mark for always-increment; free-list entries first for fill-gaps. |

The enforcement runs server-side — Allow/Reject in the type's `validate()`, Replace in the assigner's locked assignment step — so it covers every write path: admin form, REST API and CSV import.

Use-case guide:

- **Importing items whose IDs already exist elsewhere** → set *Reject* before importing to catch every colliding row instead of silently duplicating.
- **Repairing data that already contains duplicates** → set *Reassign* and re-save/re-import the affected items; each duplicated copy receives a fresh number while unique values are left untouched.
- **Just letting catalogers work** → keep *Allow* and rely on the audit badges/CLI to spot problems after the fact.

## Fill gaps: every scenario from day 1 onward

This section answers "what exactly happens if…" for the fill-gaps strategy.

### How the state works (one paragraph)

For each fill-gaps metadatum the plugin keeps two pieces of state (WordPress options, not autoloaded):

1. a **high-water mark** — the highest number ever handed out; and
2. a **free list** — numbers freed by permanent deletions, sorted ascending, deduplicated, capped at 10,000 entries (smallest kept).

Assigning a number means: pop the smallest entry from the free list, double-check it really is unused in the database (one indexed lookup), otherwise take high-water + 1. That check makes the system self-healing: even if the free list drifts from reality, a drifted entry is discarded instead of causing a duplicate. When a Tainacan item is permanently deleted, its number(s) are parsed back out and merged into the free list. The very first assignment (or preview) performs a one-time scan of existing values to derive both pieces of state — this is what makes pre-existing items and upgrades work.

### Day 1 — enabled on an empty collection

| Scenario | Outcome |
|---|---|
| First item is saved | One-time scan finds nothing; high-water is seeded just below the start number, so the item receives exactly the **start number** (e.g. `AB00001`). |
| Preview endpoint called before anything is saved | Shows the start number. Previews never persist anything — they are best-effort suggestions. |
| Abandoned auto-drafts / drafts that never get saved | Never consume a number. Trash and auto-draft statuses are skipped; the number is assigned on the first *real* save (publish/draft/private/pending/future). |
| Item is saved twice, or re-imported | No change. Idempotent: only items with no value yet get one. |

### Day 2 — normal operation

| Scenario | Outcome |
|---|---|
| Items `AB00001`–`AB00010` exist; item #5 is permanently deleted | `5` enters the free list. Next saved item gets `AB00005`; the one after gets `AB00011` (fresh past the high-water mark). |
| Items 2, 7 and 9 are deleted (in that order) | Free list `[2, 7, 9]`. The next three assignments get 2, 7, 9 — smallest first regardless of deletion order — then fresh numbers again. |
| An item is moved to trash | Nothing is freed. A trashed item keeps its value, and the number stays reserved (values on trashed posts still count as "in use"). Restoring changes nothing. Only *permanent* deletion (emptying the trash, "Delete Permanently") frees the number. |
| Two saves race (admin + importer) | Serialized by a MySQL advisory lock per sequence; each item gets a distinct number. Bulk imports cost O(1) per row. |
| A value is written out-of-band **above** the high-water mark (e.g. an import brings `AB00500` while the sequence is at 20) | Harmless: before handing out any number, assignment checks it against stored values, so when the counter reaches 500 it detects the intruder and skips straight to 501 — permanently advancing the mark. No duplicate is ever issued, and both strategies are protected. (Values whose format doesn't match the configured prefix/suffix can't be detected — see the caveats above.) |
| Preview while someone else saves | The preview may be stale by the time you save — by design it's a suggestion; the authoritative number is assigned on save. |
| Number grows beyond the digit count (`AB99999`) | Graceful overflow: the value simply grows wider (`AB100000`); nothing truncates and parsing handles any width. |
| A deleted item had multiple values for the metadatum | Every parseable value is pooled once (duplicates collapse). |
| Something else deletes posts (attachments, revisions, non-item types) | Ignored — the delete hook only reacts to Tainacan item post types. |
| The metadatum itself is deleted (or retyped) before its items are deleted | No bookkeeping happens; those values are simply gone with the items. |

### Enabling the plugin when items already exist

| Scenario | Outcome |
|---|---|
| Collection already has items whose values look like your format (e.g. imported `AB00001`, `AB00003`, `AB00004` — no #2) | The first assignment scans the existing values once: high-water = 4, free list = `[2]`. New items get `AB00002`, then `AB00005`. Existing items keep their values forever. |
| Upgrading from v1.0.0 (which scanned on every save) | Identical: the same one-time seeding rebuilds the state, and gaps created under the old implementation keep being reused. Behavior is preserved. |
| Pre-existing values that **don't match** the configured prefix/suffix/format (junk, wrong prefix, hand-typed text) | They are invisible to the sequence: they neither reserve their number nor enter the free list. ⚠️ If such a stray value effectively "occupies" number 5, a new item can legitimately receive 5 too — the two values coexist. Align prefix/suffix/digits/start *before* creating the metadatum, or fix stray values afterwards. |
| Values numerically **below the start number** | Never reserved and never pooled; the sequence treats them as outside its range. |
| Items exist but have **no** value for this metadatum yet | Seeding derives state from the values that do exist; unnumbered items receive numbers normally on their next save. |

### Edge cases around configuration changes

| Scenario | Outcome |
|---|---|
| **Start number raised** mid-life (1 → 50) | Old values below 50 are outside the range going forward; fresh numbers continue from max(50, high-water + 1). Already-assigned values are never touched. |
| **Start number lowered** mid-life (10 → 1) | Numbers 1–9 were never issued, so they're not in the free list — the sequence jumps straight to high-water + 1 and skips them (v1.0.0 would have found them). To reclaim them, reset the sequence state (see recovery below). |
| **Strategy switched** increment → fill-gaps | Works immediately; deletions start feeding the free list. Numbers "burned" during the increment era stay burned until you reset the state. |
| **Strategy switched** fill-gaps → increment | Free list is ignored; numbering becomes monotonic from high-water + 1. Harmless leftover pool data. |
| Prefix/suffix/digits changed after values were written | Same caveat as mismatched pre-existing values above: old values no longer parse, so their numbers appear free. Reset the sequence state after such a change if consistency matters. |

### Self-healing, limits and recovery

| Scenario | Outcome |
|---|---|
| Free list says #3 is free, but a value "00003" exists anyway (written out-of-band, partial backup restore, manual DB edit) | Before reusing any popped number the assigner verifies it against the database; the stale entry is dropped and the next candidate (or a fresh number) is used. **No duplicate can be produced from a drifted list**, and the list heals as those entries are popped. |
| Free list option is lost/deleted | Assignments fall back to high-water + 1 — correct but conservative: holes below the mark stop being reused until the state is reset. |
| More than 10,000 numbers are freed at once (mass cleanup) | The list keeps the 10,000 smallest; larger ones are dropped and never reused. Correctness is unaffected — fresh numbers continue past the high-water mark. |
| An assignment throws mid-save (DB error etc.) | The failure is logged (WP_DEBUG), the item is left unnumbered, and assignment is retried on its next save. In the rare case the counter advanced but the value wasn't stored, the orphaned slot becomes an ordinary hole that a state reset will recover. |

**Resetting (re-seeding) a sequence:** delete the two options `bemft_seqid_hw_<metadatum_id>` and `bemft_seqid_pool_<metadatum_id>` (e.g. via WP-CLI `wp option delete …`). On the next assignment the plugin rescans reality and rebuilds both — recomputing the true high-water mark and pooling every hole below it. Do it in a quiet moment (no concurrent item saves) since seeding assumes it holds the lock uncontended.

## Performance

Measured on a local WordPress + Tainacan install (local MySQL). The numbers below are the *numbering overhead per item save* — the total save cost is dominated by Tainacan itself (~70–80 ms in this environment, unaffected by sequence size).

Numbering overhead per assignment by number of stored values:

| Stored values | Scan-based (≤ v1.0.0 fill-gaps) | Free list (current) | Speedup |
|---:|---:|---:|---:|
| 500 | 0.46 ms | 0.13 ms | ~3× |
| 5,000 | 3.19 ms | 0.16 ms | ~20× |
| 20,000 | 13.03 ms | 0.18 ms | ~72× |
| 50,000 | 31.45 ms | 0.15 ms | ~200× |

What this means:

- **Always increment** was already O(1); it now also probes each candidate against stored values (one indexed lookup) so out-of-band values above the counter are skipped instead of reissued.
- **Fill gaps** no longer scans every stored value on each assignment. Assignment pops from a persisted free list and validates one candidate with an exact-match lookup: constant time and constant memory regardless of archive size.
- **Bulk imports** previously paid O(n²): importing 10,000 items accumulated ≈31 s of pure gap-scanning. With the free list the same import pays flat cost per row (≈1.6 s total).
- These are local-database figures. On production setups where the database lives across a network, the old scan's cost grows much faster (every stored value travels to PHP on every save), so real-world gains are larger.
- Below a few hundred values the difference is sub-millisecond either way; the point is that numbering never degrades as the archive grows.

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
