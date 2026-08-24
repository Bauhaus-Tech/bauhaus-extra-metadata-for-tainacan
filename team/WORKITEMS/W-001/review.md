# W-001 Code Review — branch feat/gap-pool-o1-assignment (main...HEAD)

Scope: O(1) fill-gaps free list, duplicate audit (REST/badges/CLI), reject +
reassign duplicate policies, probe-before-assign, docs. ~1,800 changed lines.

## Findings

### MAJOR
- F1: `Preview_Endpoint` and `Duplicates_Endpoint` duplicated
  `fetch_sequential_metadatum()` + permission logic (~25 lines each) —
  divergence risk in authz-relevant code. Also fetched the metadatum twice per
  request (permission check + handler).
  → FIXED: extracted to `Sequential_Metadatum_Lookup::fetch_sequential()`
  (per-request memoized); both controllers delegate. Suite green after.

### MINOR
- F2: `Number_Assigner::free_numbers()` string-cast every meta value; nested/
  serialized values raised an Array-to-string warning.
  → FIXED via TDD: RED observed (ErrorException at the cast line), one-line
  `is_string` guard, GREEN, full suite green. See evidence.md.
- F3: coverage-gap tests lacked sensitivity evidence for the core claim
  ("a stored value is never issued").
  → RESOLVED with two controlled mutations (see evidence.md):
    Probe 1 (neuter advance_past_taken): killed by 2 increment-skip tests.
    Probe 2 (disable gap fresh-probe): killed by the gap-skip test.
  Both restored from byte-identical backups; suites green after restore.

## Passes
A Correctness — loop termination bounded (finite rows / strictly increasing
mark); reassign self-heals pooled collisions; seeding preserves v1.0.0 gaps.
B Security — all queries through $wpdb->prepare(); REST args validated and
sanitized; authz consistent across endpoints (collection edit_items, fallback
edit_posts); validate() fails open only on infra failure (documented).
C Performance — assignment O(1) amortized both strategies; audit scan is
on-demand; delete bookkeeping capped (10k pool).
D Standards — SOLID seams respected (store/state/options value objects);
no premature abstraction found beyond F1 duplication.
E Tests/evidence — 72 tests / 198 assertions green; runtime-path proof for WP-
coupled glue (endpoints, CLI, hooks) remains limited by the pure-PHP harness;
noted as known limitation rather than hidden.
F Clean handoff — commit author identity is the developer's; no AI/tool traces
in messages, comments, or committed config; no tooling dirs added.

## VERDICT
APPROVE_WITH_COMMENTS
Summary: Core numbering guarantees hold under review and are now backed by
mutation-verified tests. Two actionable findings (authz-logic duplication,
non-scalar meta cast) were fixed on-branch with TDD evidence; no blockers.
Standards check: TDD ✓ (RED/GREEN/probes recorded)  SOLID ✓  DRY/YAGNI ✓ (F1 fixed)
Security ✓  CleanHandoff ✓
