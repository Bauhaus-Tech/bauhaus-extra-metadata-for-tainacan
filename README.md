# Bauhaus Extra Metadata for Tainacan

An independent add-on by Bauhaus Tech that extends the metadata types available in [Tainacan](https://tainacan.org/). Version 1.0.0 includes **Sequential ID**.

## Installation

Requires WordPress 6.5 or later, PHP 7.4 or later, and an active Tainacan installation. Version 1.0.0 was tested with WordPress 7.2.

1. Upload the plugin ZIP under **Plugins → Add New → Upload Plugin** and activate it.
2. Open a Tainacan collection's **Metadata** settings and add a **Sequential ID** field.
3. Choose the ID format, numbering strategy, and duplicate policy.

## Sequential ID

Sequential ID builds an identifier from a prefix, a zero-padded number, and a suffix, such as `AB00042XZ`. The prefix, suffix, minimum digit count, and starting number are configurable. The server assigns the ID on the item's first save as a draft, published, private, pending, or scheduled item.

The prefix and suffix each accept up to 64 Unicode code points. Letters, accents, numbers, punctuation, symbols and ordinary spaces are allowed. Angle brackets and ampersands appear as literal text. Spaces can sit next to the number, as in `Nº 00042 A`. The prefix cannot start with a space and the suffix cannot end with one. The plugin rejects control characters, line breaks and invisible formatting characters. If an older field has invalid settings, correct them to resume numbering.

Add Sequential ID as a top-level field. Each ID belongs to an item, so Tainacan rejects it as a child of Compound metadata. Set the padding width to 1–64 digits and the start to a whole number from 0 through the server's `PHP_INT_MAX`. For older settings, the plugin limits padding to this range and uses 1 for an invalid start. Existing IDs stay unchanged.

If the counter is invalid or has reached the integer limit, **Fill gaps** can still use eligible numbers from the free list. When no number is available, the item saves, the editor identifies the affected fields, and the preview returns HTTP 409. Check the counter before retrying.

The item editor shows a read-only field that catalogers can select and copy. An item awaiting assignment shows a preview when the next ID is available. The preview reserves no number, so the assigned ID can differ if another item is saved first.

All Sequential ID fields share one second of lock waiting per item save. Once that time runs out, the plugin still tries each remaining field without waiting. If a lock is unavailable, the item saves and the editor lists the affected fields in one error message. Saving again retries assignment.

With `WP_DEBUG` enabled, the plugin logs one line per failed field. WordPress directs these entries to `wp-content/debug.log` when `WP_DEBUG_LOG` is true or to the path specified by `WP_DEBUG_LOG`. Otherwise, PHP uses its configured error log. The `[bauhaus-extra-metadata][sequential-id]` prefix is followed by JSON containing the event, item ID, metadata ID and name, cause, and retry information.

Each Sequential ID field has its own sequence and offers two numbering strategies.

- **Always increment** starts with the counter plus one, or the configured starting number if it is higher, and skips any candidates already in use. Permanent deletions leave the counter at its current value.
- **Fill gaps** reuses available numbers from a free list, smallest first. Permanent deletions can return numbers to the list. Trashed items retain their IDs.

### Duplicate policy

Each Sequential ID field has a **Duplicates** setting for values supplied by imports or the REST API.

| Policy | Behavior |
|---|---|
| **Allow** (default) | Stores the supplied identifier. Use the audit to find duplicate values. |
| **Reject** | Refuses a value during Tainacan metadata validation if another item holds it. The check excludes the item being edited. |
| **Replace on collision** (`reassign`) | On a Tainacan item save, checks the item's first stored ID. If another item holds that ID, the plugin replaces it with the next available ID and preserves any additional values in the field. |

To repair existing duplicates, choose **Replace on collision** and save the affected items.

### Finding duplicate identifiers

- The **item editor** displays a warning under an ID when another item holds that value.
- The **metadata settings** display the count of duplicated values for that field.
- The [WP-CLI audit](#wp-cli-audit) reports duplicates across the site. The [REST API](#rest-api) can report them for a single field.

## Import and export

### CSV import

1. Activate the add-on on the destination site and create a **Sequential ID** field in the destination collection. For a migration, copy the ID format, starting number, numbering strategy, and duplicate policy from the source field.
2. In Tainacan's CSV importer, map the ID column to that field. The importer's automatic **Create metadatum** option treats the exported `sequential_id` column type as ordinary **Text**.
3. To generate IDs for new items, leave the ID column unmapped or leave individual cells blank. Those items receive an ID on save.

The [duplicate policy](#duplicate-policy) controls what happens if an imported ID is already in use. With **Reject**, Tainacan logs an error and skips the colliding value. The rest of the row can still import. With **Replace on collision**, the plugin assigns a new ID when the importer saves the item after writing its metadata.

### CSV and XLSX export

Tainacan's CSV and XLSX exporters include the stored IDs when you export without a metadata mapper. If you select a mapper such as Dublin Core, map the **Sequential ID** field to the element you want to export, such as `dc:identifier`.

When opening a CSV in a spreadsheet, import the ID column as text to preserve leading zeros in values such as `00007`. Tainacan's CSV and XLSX exporters write the literal value `0` as a blank cell.

## WP-CLI audit

Run the command from the WordPress installation with Tainacan and the add-on active. Use WP-CLI's `--path` option to point to another installation, or `--url` to target a site in a multisite network.

~~~bash
wp bemft audit-sequential-ids
wp bemft audit-sequential-ids --format=json
wp help bemft audit-sequential-ids
~~~

The audit is read-only and scans stored values for every Sequential ID field on the selected site, including IDs retained by trashed items. It reports one row per duplicated value in a field. The default `table` format shows those rows and a summary. Warnings for affected fields go to standard error.

`--format=json` uses the same columns. `metadatum` is the numeric field ID, `value` is the duplicated identifier, and `items` is a comma-separated string of matching item post IDs. Plain integer identifiers such as `42` can appear as JSON numbers. For example, a report can look like this.

~~~json
[
  {"metadatum": 42, "value": "AB00001XZ", "items": "104, 119"}
]
~~~

With Sequential ID fields and no duplicates, JSON output is `[]`. A site with no Sequential ID fields prints `No Sequential ID metadata found.` in either format.

## REST API

Use the WordPress REST root and the numeric ID of a Sequential ID field.

| Request | Response |
|---|---|
| `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/preview` | `next_number` contains the integer candidate and `next` contains the formatted ID. The preview is read-only. |
| `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/duplicates` | `count` is the number of duplicated values, and `duplicates` maps the values to matching item IDs. An empty result has `duplicates: []`. |
| `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/duplicates?count_only=1` | Only `count`, the number of duplicated values shown in the field settings. |
| `GET /bauhaus-extra-metadata/v1/sequential-id/<id>/duplicates?value=AB00001XZ&exclude_item=104` | `value` is the queried ID and `other_items` is the count of matching stored rows after excluding item `104`. The exclusion is optional. |

Both routes require read access to the field. For collection fields, you must also be able to read the collection and edit its items. For repository-level fields, you need Tainacan’s `tnc_rep_edit_metadata` capability. Duplicate reports and counts include only items you can read in collections where the field is visible to you.

## How fill gaps works

For each field using **Fill gaps**, the plugin stores two WordPress options with autoload disabled.

1. A **high-water mark** for the largest number reached by the sequence.
2. A **free list** of reusable numbers, sorted and deduplicated. It holds up to the 10,000 smallest available entries.

Assignment first tries the smallest eligible free number, then continues from the high-water mark when the free list is exhausted. Both strategies check each formatted candidate against stored values. If a free-list entry is already in use, assignment discards it and tries the next candidate.

On the first assignment, the plugin scans existing values to initialize the state. A preview before that first assignment can compute the same state in memory. The first save persists it. Permanent item deletions return parseable numbers within the configured range to the free list.

### Starting a sequence

| Scenario | Outcome |
|---|---|
| First item is saved in an empty collection | The initial scan sets the counter just below the starting number. The item receives the starting number. |
| An auto-draft is abandoned | The sequence leaves the next number available. |
| An item with an existing ID is saved again | The ID stays the same unless **Replace on collision** is active and the ID is duplicated. |

### Everyday use

| Scenario | Outcome |
|---|---|
| Items `AB00001`–`AB00010` exist; item #5 is permanently deleted | `5` enters the free list. Next saved item gets `AB00005`; the one after gets `AB00011` (fresh past the high-water mark). |
| Items 2, 7 and 9 are deleted (in that order) | Free list `[2, 7, 9]`. The next three assignments get 2, 7, 9 — smallest first regardless of deletion order — then fresh numbers again. |
| An item is moved to trash | The item keeps its ID until permanent deletion. Restoring it retains the existing ID. |
| Two saves compete for the next ID | A MySQL advisory lock serializes assignment for the field. If the lock is unavailable, the item saves without a new ID. The plugin retries assignment on the next eligible save. |
| An import adds `AB00500` while the counter is at 20 | Both strategies check candidates against stored values. When the counter reaches 500, the assigner skips the occupied ID and tries the next number. |
| Number grows beyond the digit count (`AB99999`) | The ID grows to fit the number, such as `AB100000`. |
| A deleted item had multiple values for the metadatum | Every parseable value is pooled once (duplicates collapse). |
| Another kind of post is deleted | The free list tracks permanent deletions of Tainacan items for fields that still use **Fill gaps**. |

### Enabling the plugin when items already exist

| Scenario | Outcome |
|---|---|
| The field contains `AB00001`, `AB00003`, and `AB00004` before initialization | The initial scan seeds the counter at 4 and the free list with 2. The next two assignments are `AB00002` and `AB00005`. |
| Upgrading from an earlier scan-based development build | One-time seeding rebuilds the state and recovers gaps created under the earlier implementation. |
| A stored value uses a different prefix or suffix, or its middle contains characters other than digits | Seeding and deletion bookkeeping count values that match the current prefix and suffix with a numeric middle. Duplicate audits still examine all nonempty stored values. |
| A stored number is below the start number | It is outside the current sequence range. |
| Items already exist with the field empty | They receive IDs on their next eligible save. |

### Edge cases around configuration changes

| Scenario | Outcome |
|---|---|
| Start number raised from 1 to 50 | Subsequent assignments skip free numbers below 50. Fresh numbers start at the greater of 50 and the counter plus one. |
| Start number lowered from 10 to 1 | Assignment can use any eligible numbers already in the pool. Resetting the sequence can recover additional gaps below the counter. |
| Changing from **Always increment** to **Fill gaps** | Permanent deletions start feeding the free list. Resetting the sequence can recover earlier gaps. |
| Changing from **Fill gaps** to **Always increment** | Assignment uses the counter and ignores the free list. |
| Prefix, suffix, or digit count changed | Future IDs use the updated format. A changed prefix or suffix can exclude earlier IDs from seeding or deletion bookkeeping. Changing padding changes formatting, while parsing accepts padded values that fit in a PHP integer. |

### Self-healing, limits and recovery

| Scenario | Outcome |
|---|---|
| The free list contains a number that an item already holds | The stored-value check drops that entry and tries the next candidate. |
| The free-list option was deleted and the counter remains | Assignment uses fresh numbers from the counter and collects gaps created by future permanent deletions. |
| More than 10,000 numbers are available at once | The free list keeps the 10,000 smallest entries. |
| Assignment throws during a save | The plugin logs the error when `WP_DEBUG` is enabled. An item left without an ID gets another chance on its next save. |

To rebuild a sequence, pause writes to the field's items and delete its two WordPress options. Use the Sequential ID **field ID** in the option names. The following commands show the reset for field `42`.

~~~bash
wp option delete bemft_seqid_hw_42
wp option delete bemft_seqid_pool_42
~~~

The next assignment seeds the counter from the IDs currently stored. With **Fill gaps**, it also recovers up to 10,000 gaps. A reset can make previously issued numbers available again if their values have been deleted.

## Performance

Measured on a local WordPress + Tainacan install (local MySQL). The numbers below are the *numbering overhead per item save* — the total save cost is dominated by Tainacan itself (~70–80 ms in this environment, unaffected by sequence size).

Numbering overhead per assignment by number of stored values:

| Stored values | Scan-based development build | Free list | Speedup |
|---:|---:|---:|---:|
| 500 | 0.46 ms | 0.13 ms | ~3× |
| 5,000 | 3.19 ms | 0.16 ms | ~20× |
| 20,000 | 13.03 ms | 0.18 ms | ~72× |
| 50,000 | 31.45 ms | 0.15 ms | ~200× |

After initialization, **Always increment** reads the counter and **Fill gaps** reads the counter and capped free list. Both query stored values for each candidate. The benchmark measures those operations on the local test database. Performance depends on the database and the number of occupied candidates skipped during assignment.

## Development

On `plugins_loaded`, the add-on registers the PHP metadata type with Tainacan's metadata type helper. The add-on registers its admin script and translations before the helper enqueues the component. The script uses Vue 3 templates and requires no JavaScript build step.

Early development builds included a **Formatted Text** type. If you used those builds, Tainacan marks existing fields of that type as unsupported, and stored `[bauhaus_tnc_link]` tokens render as raw text until migrated.

```bash
composer install     # install dev dependencies (PHPUnit)
bin/run-tests.sh      # run the unit tests
bin/build-zip.sh      # build the distributable zip (build/<slug> + <slug>-<version>.zip)
bin/plugin-check.sh   # run the WordPress Plugin Check against the built plugin
```

WordPress.org banners, icons, and screenshots are in `.wordpress-org/`, which maps to the top-level SVN `assets/` directory. The screenshot captions live in `readme.txt`. The installable ZIP contains the plugin runtime files and `readme.txt`.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
