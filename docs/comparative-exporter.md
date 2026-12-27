# Comparative dataset export · Phases 3 and 4B

The read-only Artisan exporter supports the two research questions about controlled blocking and server augmentation. It reads one [comparative collection](comparative-collector.md), the shared [protocol](../experiment-runner/comparative-protocol.json), the persisted Laravel evidence and the matching browser artifacts. It does not launch a browser, contact providers, dispatch jobs, consume a queue or update research rows. It writes a local export only.

## Offline operation

Use the project root and the database containing the corresponding collection. Wait for the collector to exit, including any bounded worker. Keep the original manifest and per-run directories together. These PowerShell examples assume the batch names suggested in the collector guide. Substitute the actual batch ID.

```powershell
# After an engineering pilot
php artisan research:export-comparative infoteh-pilot-01

# After the future final collection
php artisan research:export-comparative infoteh-final-01
```

The command derives the role from the manifest. Never merge pilot and final rows. Exit 0 means a complete validated batch of the declared role. Exit 1 means a diagnostic export or a refusal. Inspect the command output and `validation-report.json` before using any table. Only a valid `comparative_final` batch sets `final_research_evidence` to true. A complete pilot remains engineering evidence.

The source is `storage/app/research/collections/<batch-id>/manifest.json`. The destination is the sibling `export/` directory. The exporter stages all seven files before publishing the directory. Identical repeats leave existing files untouched. If existing files differ, preserve and archive the entire prior export separately before exporting a newer snapshot, for example after a paused collection resumes. Never replace the source evidence. Active locks, unsafe paths, incompatible identities and unreadable inputs can block publication. A previous export may still exist after a refusal.

## Output and field guide

UTF-8 CSV uses a header, comma separator, quoted fields as needed and LF line endings. Ordering follows protocol positions, persisted event IDs within sessions, numeric attempt order and protocol condition order. Timestamps use ISO 8601 UTC. Flags are 1 or 0 in CSV and booleans in JSON. Missing values are empty CSV cells or JSON null. Array-valued cells use JSON. Machine-readable ratios are fractions with no presentation rounding. Only the Markdown summary rounds for display.

| File | Grain and interpretation |
|---|---|
| `runs.csv` | One row per attempted manifest slot, including interrupted launches. Identifies batch, mode, role, position, round, replication, condition, provider, architecture, blocking and run UUID. Fixed settings and Git revision describe the frozen design. Compare `slot_status`, Laravel `run_status`, `integrity`, `errors`, `incomplete` and `review` before interpreting counts or timings. An unregistered attempt has no observed run measurements. |
| `events.csv` | One row per identified canonical Laravel event. `event_id` is its UUID. Includes `event_name`, expected `provider_event_name`, occurrence, invocation and transport counts, exact UUID and destination checks, qualifying responses, strict completion, blocks, dispatch eligibility, status, attempt count, timing and channel membership. |
| `attempts.csv` | One row per persisted delivery attempt. Includes event and run keys, attempt number, start and finish, outcome, HTTP status, latency, initial queue wait, acknowledgment, Meta receipt and message counts, and a sanitized failure category. |
| `conditions.csv` | All eight protocol arms, even if empty. Contains expected, attempted and included sessions, completeness, pooled coverage, timing, failure and diagnostic totals, session distributions, references and percentage-point differences. |
| `dataset.json` | Batch metadata, fixed settings, validation and the four datasets with typed fields and nested evidence. |
| `validation-report.json` | Status, final inclusion flag, expected and observed totals, integrity errors, incomplete reasons, delivery outcomes and diagnostic warnings. Position prefixes refer to the one-based schedule. |
| `summary.md` | Human-readable configuration, validation, eight-condition coverage, timing, consistency, diagnostics and limitations. |

Every CSV also carries `dataset_status` and `final_research_evidence`. Database keys, target IDs, credentials, cookies, agent strings, IP addresses, raw request and response bodies, raw diagnostics and free-text transport errors are excluded. Keep research UUIDs and batch outputs local.

### Evidence rules

- `invocation_count` records application calls separately from network traffic. The browser must supply a network event transport from the selected provider with exact embedded ground-truth UUID, mapped event name, verified destination and observed HTTP 2xx. Both `finished` and `response_received_aborted` qualify for `browser_response`. Only the former qualifies for `strict_completion`. A 204 followed by abort retains its original outcome.
- `browser_transports` preserves ordered per-request lifecycle, HTTP status, duration and identity checks. Single-request convenience fields are blank when zero or multiple transports exist. `duplicate_count` counts excess linked network transports beyond one per event. Unlinked requests appear separately in `unmatched_transports` on the run. Unknown lifecycle categories are flagged and represented as unknown. Failed, blocked, pending-at-cutoff and unmatched requests, SDK loads, calls alone and HTTP errors cannot qualify.
- Run-level controlled blocks include loader blocks. Only a linked event request can contribute to event-level block counts. A blocked loader may prevent any transport from arising. SDK diagnostic counts such as Meta's error-log requests come from the run audit and are never assigned to individual events. Unexpected traffic triggers review.
- GA4 acknowledgment requires successful MP HTTP delivery. Meta requires HTTP 2xx, exactly one event received for its single-event request, and no provider error. The exporter checks the terminal dispatch and attempt evidence. A rejection remains measurable, including a Meta HTTP 200 with zero receipts. A missing or unresolved dispatch has no confirmed acknowledgment value. Client-only server acceptance is undefined.
- Missing HTTP statuses, missing diagnostic counts and unavailable timing stay null. A measured absence of qualifying evidence gives zero coverage for that UUID. This makes no claim about the reason for absence. `message_count_observations` counts attempts that supplied a numeric count, including zero. Provider message totals sum only supplied counts.

## Metrics and comparisons

For each included session or condition, let G be its unique eligible ground-truth UUIDs, B the primary browser set, T the strict completion set, E the expected server set and S the acknowledged server set. Eligibility comes from the experimental design. Every augmented ground-truth event expects server delivery. Every client-only arm has an empty E. A zero denominator yields null.

| Metric | Definition |
|---|---|
| `browser_coverage`, `strict_coverage` | size(B) / size(G), size(T) / size(G) |
| `browser_loss` | 1 − browser coverage |
| `server_acceptance` | size(S) / size(E) |
| `combined_count`, `combined_coverage` | size(B ∪ S), divided by size(G) for coverage |
| `server_only_count`, `recovery_rate` | size(S ∖ B), divided by size(G) for the rate |
| `missing_recovered_rate` | size(S ∖ B) / size(G ∖ B) for augmented sessions with missing browser events |
| `overlap_count`, `overlap_rate` | size(B ∩ S), divided by size(G) for the rate |

The exporter checks subset, union and event-total identities. Example from the synthetic pilot fixture, condition B, with four eligible events, B = {1, 2, 3} and S = {1, 2, 4}. Both channels achieve 75%. Combined coverage is 100%, recovery is one event (25% of eligible events and 100% of missing browser events), and overlap is two. The fixture has two clean browser completions, so strict coverage is 50%.

Use `<axis>_reference` and `<axis>_<metric>_delta_pp` for signed absolute differences of **100 × (current pooled ratio − reference pooled ratio)**. Only one axis changes. Comparisons are suppressed for incomplete or invalid datasets and undefined metrics.

| Axis | Suggested current minus reference |
|---|---|
| `blocking_mode` for RQ1 | C−A, D−B, G−E, H−F for browser coverage |
| `tracking_mode` for RQ2 | B−A, D−C, F−E, H−G for combined coverage |
| `provider` | E−A, F−B, G−C, H−D under matched settings |

Pooled coverage uses distinct events. `session_<metric>_*` summarizes one ratio per eligible shopping session with n, mean, min, max, sample standard deviation (n−1 denominator, null below two observations) and number of complete-coverage sessions. The shopping session is the replication unit. There are no inferential tests.

`http_ms_*` includes every timed completed request attempt, including retries, rejections, HTTP errors and connection failures, excluding processing or locally invalid payloads. `queue_seconds_*` uses the first attempt start minus enqueue time, once per dispatch at whole-second precision. Both report n, mean, median, minimum and maximum. Later attempts have no repeated initial wait. Retry count is attempts beyond the first. Attempt timestamps retain backoff history. `last_attempt_ms` and `total_attempt_ms` exclude queue residence. Failed attempts can precede a successful terminal dispatch. Retries do not increase unique coverage.

## Validation and inclusion

The exporter checks the manifest checksum and fixed specification, scheduled label and replication, contiguous attempts, UUID ownership, recorded role, revision and configuration fingerprint, browser artifact hashes and observations, ordered ground truth, product fields, provider isolation, blocking, dispatch eligibility, attempt numbering, terminal outcomes and agreement with collector snapshots. It uses recorded configuration for reproducibility and does not need current provider access. The checksums detect accidental changes. They do not authenticate the original collection.

### Browser observation reconciliation

Laravel validates optional event UUIDs before the required fields on each observation. Its wildcard rules can populate the validated array with UUID-bearing entries before loader entries. Database insertion order can therefore differ from the original browser file order. The original exporter compared the two sequences by position. The original test fixture inserted directly into the database and missed this behavior.

For each session the exporter now maps database event keys back to ground-truth UUIDs and compares two multisets. Each group uses typed evidence including layer, provider, resource kind, canonical and provider names, lifecycle, correlation method, request method, host, path, fingerprint, timestamps, duration, response status, failure text and policy metadata. Within each group it compares the sorted list of UUID and destination-match pairs, retaining every occurrence. This detects reassigned identities and changed multiplicities even when the total count stays constant. Only the comparison is order independent. The original files, stored rows, event sequence and attempt chronology stay intact.

Absent optional fields correspond to database nulls. Timestamp comparison uses the whole seconds retained by both SQL timestamp columns. Original fractional timestamps remain protected by artifact hashes and duration is compared in milliseconds. Metadata key order carries no meaning. The exporter keeps these comparison values in memory. It never includes raw failure text in the output.

- **Integrity errors** include contamination, drift, identity or schedule conflicts, wrong provider, evidence mismatches and broken instrumentation. Foreign families and roles contribute no event or attempt rows. Unlisted records are flagged and excluded.
- **Incomplete collection** includes unattempted positions, interrupted launches and unresolved deliveries. Diagnostic files retain safely attributable observations. Only individually valid completed sessions enter descriptive condition totals. Whole-batch validity is separate from local completeness.
- **Delivery outcomes** include absent browser responses, HTTP errors, provider rejection and retries. Valid measurements remain in the denominators regardless of delivery success.
- **Review warnings** include unexpected traffic, unmatched or duplicate transports, identity mismatches on requests, unblocked gaps, SDK diagnostics and provider advisories. A warning alone does not invalidate coverage.

The expected pilot comprises eight sessions, 32 events and 16 dispatches. The final batch comprises 80 sessions, 320 events and 160 dispatches. Neither provider endpoint acknowledgments nor browser responses establish final analytics reporting, attribution, customer matching or platform deduplication. Overlap describes shared UUIDs. Controlled blocking, changing SDKs and direct loopback matching limit generalization.

## Offline verification

```powershell
php artisan test --compact --filter=ComparativeExporterTest
php artisan test --compact
npm.cmd run test:experiment-runner
```

The fixture calls the existing Node scheduler and browser assessment functions with simulated observations, then posts through the Laravel observation endpoint. PHP tests use temporary storage, guarded in-memory SQLite, fake queues and mocked HTTP. Regression cases cover reordered rows, identical duplicates, missing or extra occurrences, reassigned UUIDs, destination and policy differences, and changes to request, timing, response and lifecycle evidence.

## Phase 4B offline revalidation

The Phase 4A pilot `infoteh-phase4a-pilot-20261227-01` was collected on clean revision `abadf43de69a19de329e5a083dc60dbf4d4640d9`. The manifest and exported `git_commit` identify that collection. Phase 4B used the uncommitted working tree on that base with only [ComparativeEvidence.php](../app/Research/ComparativeEvidence.php) changed in the production export path. Its file SHA-256 at revalidation was `448b25bffd8fcb6e91ab96f7069893242c5a82713fa2730bd51443a2c8958d33`. Revision and configuration checks are unchanged.

The original seven diagnostic files remain in the private batch directory under `export-phase4a-invalid/`, with sibling `export-phase4a-invalid.sha256`. The original export excluded every session for positional observation and identity mismatches. The corrected `export/` validated all eight sessions with zero integrity errors or incomplete reasons. A second export left all seven hashes and modification times unchanged.

Independent checks reconciled 112 observations and 32 distinct ground-truth events. There were 16 qualifying browser responses, eight strict completions, 16 controlled loader blocks and 16 acknowledgments in 16 attempts. The union covered 24 events, including eight server-only and eight overlapping events. All eight Meta receipts carried one advisory each. Two SDK diagnostics were recorded separately. No unmatched transports, cross-provider traffic or retries were observed.

The pilot remains engineering evidence only. Freeze a clean revision and configuration before any separately authorized final collection. Retain the pilot and both exports outside the final sample.
