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
