# W-001 — Review findings remediation (branch feat/gap-pool-o1-assignment)

## F2: non-scalar meta values must be skipped by free_numbers()

### RED (observed before implementation)
Command: `./bin/run-tests.sh --filter test_free_numbers_ignores_non_scalar_meta_values`
Result: ERROR — `ErrorException: Array to string conversion`
at includes/sequential/class-number-assigner.php:469 (the `(string) $value` cast),
via tests/NumberAssignerTest.php:181. Fails for exactly the intended reason:
non-scalar meta values are string-cast instead of ignored.

### GREEN (after minimal fix)
Fix: guard `is_string($value)` in free_numbers() loop (1 line).
Command: `./bin/run-tests.sh`
Result: OK (72 tests, 198 assertions) — full suite green.

## F3: sensitivity probes for the duplicate-prevention claim
Claim under test: "a value already stored on any item is never issued."
Two production sites enforce it; each is mutated once, temporarily.

### Probe 1 — neuter advance_past_taken() (increment path)
Mutation: advance_past_taken() body replaced with `return $candidate;`.
Full-suite run: FAILURES — 72 tests, 2 failures:
  1) test_increment_skips_out_of_band_values_above_the_mark ("Failed asserting that 10 is identical to 11")
  2) test_increment_preview_mirrors_the_skip_without_persisting ("8 vs 9")
Mutation did NOT survive. Restored from byte-identical backup copy;
full suite re-run: OK (72 tests, 198 assertions).

### Probe 2 — disable the fresh-number probe in gap_next_number()
Mutation: fresh branch replaced with unconditional `break`.
Full-suite run: FAILURES — 72 tests, 1 failure:
  test_gap_filling_skips_taken_fresh_numbers_and_advances_the_mark
Mutation did NOT survive. Restored from backup copy; full suite re-run: OK (72 tests, 198 assertions).

## LIVE-TEST FINDING L1: delete bookkeeping never matched real Tainacan items

Live site centrodememoria.local: Tainacan registers item post types PER
COLLECTION (tnc_col_{id}_item), not the assumed global 'tainacan-item'.
on_item_deleted() therefore no-opped on every real permanent deletion
(observed: pool stayed empty after wp_delete_post of an item holding GAP-001).

### RED (before implementation)
Command: ./bin/run-tests.sh --filter test_delete_bookkeeping_recognizes
Result: Error: Call to undefined method
Number_Assigner::is_tainacan_item_post_type() — behavior absent, as expected.

### GREEN (after fix)
Fix: is_tainacan_item_post_type() recognizes tnc_col_{id}_item via
Entities\Collection::$db_identifier_prefix/sufix (+ canonical slug fallback);
on_item_deleted() uses it.
Command: ./bin/run-tests.sh
Result: OK (73 tests, 203 assertions).
Live re-verification follows below.

## LIVE TEST SESSION — centrodememoria.local (local Tainacan site)

Runtime-path proof on a real WordPress + Tainacan install (branch deployed):

1. Route registration: GET preview/duplicates unauthenticated -> 401 (registered,
   authz enforced), never 404.
2. WP-CLI audit command executes; initially reported none (wrong meta key,
   fixed: _metadata_type -> metadata_type) then audits real data.
3. Gap lifecycle on dedicated metadatum: GAP-001/002 assigned; permanent
   delete wrote pool=[1]; next item reused GAP-001; fresh GAP-003 after.
4. Probe-before-assign live: out-of-band GAP-004 written directly to postmeta;
   next assignment skipped to GAP-005, hw advanced to 5.
5. Authenticated REST (Application Passwords enabled locally via temporary
   mu-plugin): /users/me 200 as admin; duplicates endpoints return payloads;
   repo-level metadatum correctly requires edit_posts (anon -> 401).
6. Duplicate detection live: planted DUP-TEST on two items -> endpoint returned
   {"count":1,"duplicates":{"DUP-TEST":[<id1>,<id2>]}}.

### L1 fix verified live (before/after)
Before fix: pool stayed empty after permanent item deletion (post-type mismatch).
After fix (is_tainacan_item_post_type): pool=[1], reuse of GAP-001 observed.

### Incidents during session (not caused by plugin code)
- Site-wide 500 while another plugin under active user editing had a fatal
  parse error; temporarily removed its symlink to restore service, restored
  symlink afterwards. User informed.
- Fixture counter deletion triggered one-time re-seeding on the user's
  repository-level metadatum — re-seeded correctly from stored values (hw=15).

### Cleanup
All BEMFT* fixture posts/options deleted; all test application passwords
deleted; temporary mu-plugin removed; site front page 200 after cleanup.

### Deployment note
Site now symlinks wp-content/plugins/bauhaus-extra-metadata-for-tainacan to the
dev repo (user request; old copied version removed). Future commits are live
immediately.

## PERFORMANCE MEASUREMENT (live site, local MySQL)

Method: real inserts through Tainacan for end-to-end timing; bulk-populated
postmeta rows for scale sweep of the removed cost (used_numbers scan) vs the
new steady-state ops (pool option read + one exact-match number_in_use probe).

End-to-end insert time (Tainacan save + assignment), new code:
  ~70-80 ms/insert, flat from item 1 to 250 (save dominated by Tainacan itself).

Numbering overhead per assignment by stored-value count:
  n_values   OLD scan    NEW pool+probe
      500     0.46 ms      0.130 ms
     2000     1.31 ms      0.145 ms
     5000     3.19 ms      0.164 ms
    20000    13.03 ms      0.181 ms
    50000    31.45 ms      0.152 ms

Old scales linearly (~0.63 us/value); new is flat. At 50k values the numbering
step is ~200x faster and adds <0.2% to a ~75 ms item save instead of ~40%.
Bulk import of N items pays sum of scans (O(n^2)): ~31 s of pure scan at
N=10k vs ~1.6 s total with the free list. Memory: old loaded every value into
PHP per assignment; new is constant. Caveat: local DB; networked production
DBs pay row transfer per scan value, so relative gains grow there.

## W-002 (branch remove/formatted-text-metadata-type): type removal

### RED — registry contract flipped first
Command: ./bin/run-tests.sh --filter test_plugin_registers_only
Result: FAILURES — assertSame expected ['bauhaus-extra-metadata-sequential-id'],
actual contains 'bauhaus-extra-metadata-formatted-text' too. Removal not yet done.

### GREEN — registration and code removed
Removed: registry entry + use import + shortcode hook (class-plugin.php),
metadata-types/class-formatted-text.php, class-link-encoder.php,
formatted-text js/css assets, FormattedTextTypeTest, LinkEncoderTest.
RegistryTest now asserts the exact registry contents
(['bauhaus-extra-metadata-sequential-id']).
Command: ./bin/run-tests.sh
Result: OK (55 tests, 145 assertions).
