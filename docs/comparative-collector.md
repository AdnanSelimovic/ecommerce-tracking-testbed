# Comparative ecommerce collection · Phase 2

This collector supports the INFOTEH comparison of browser losses under controlled blocking (RQ1) and event coverage and consistency under server augmentation (RQ2). It creates evidence for later analysis. Phase 2 verification was offline only.

## Design

The [shared protocol](../experiment-runner/comparative-protocol.json) defines the schedule and fixed conditions. Both the [collector](../experiment-runner/collect-comparative.js) and Laravel validate condition assignments. The family is `comparative`. Roles are `comparative_pilot` and `comparative_final`. Keep all engineering validations, pilots and older GA4 families outside the final comparative sample.

| Condition | Provider | Tracking | Controlled blocking | Expected server dispatches per run |
|---|---|---|---|---:|
| A | GA4 | client_only | No | 0 |
| B | GA4 | server_augmented | No | 4 |
| C | GA4 | client_only | Yes | 0 |
| D | GA4 | server_augmented | Yes | 4 |
| E | Meta | client_only | No | 0 |
| F | Meta | server_augmented | No | 4 |
| G | Meta | client_only | Yes | 0 |
| H | Meta | server_augmented | Yes | 4 |

Each position starts a new headed Chromium 153.0.8010.12 process and isolated nonpersistent Playwright 1.63.0 context at `http://ecommerce-tracking.test`. Use standard privacy, full synthetic consent, JavaScript on, service workers blocked and routing on in every arm. The same seeded `testbed-wireless-headphones` product costs EUR 129.00 for one unit. Laravel records each action independently. Wait 10,000 ms after confirming each action in order.

`view_item → add_to_cart → begin_checkout → purchase`

The first round uses **A B H C G D F E**. Encode A–H as 0–7 and add the round's shift modulo eight to each entry. Shifts are `0,1,2,3,4,5,6,7,0,4`. The first eight rounds give each label every position once and each ordered pair of distinct labels once within rounds. Two extra rounds use opposite shifts. Each condition occurs once per round. The final ten rounds are approximately balanced. Round boundaries are excluded from the pair-balance claim.

| Offline preview | Rounds | Sessions | Ground truth GA4 / Meta | Expected dispatches |
|---|---:|---:|---:|---:|
| Pilot | 1 | 8 | 16 / 16 | 16 |
| Final | 10 | 80 | 160 / 160 | 160 |

These are schedule expectations. No live results were collected in Phase 2.

## Offline checks

From the project root in PowerShell, use the installed dependencies and existing guarded test setup.

```powershell
php artisan test --compact
npm.cmd run test:experiment-runner
npm.cmd run experiment:collect-comparative -- --mode=pilot --batch-id=phase2-pilot-preview --dry-run
npm.cmd run experiment:collect-comparative -- --mode=final --batch-id=phase2-final-preview --dry-run
```

Dry runs print JSON plans with revision and worktree state. They need no WAMP or provider configuration and never create a batch directory, start Playwright, invoke Laravel, access queues or contact providers. They can preview a dirty tree. The tests use in-memory SQLite, HTTP fakes, isolated queue fixtures, simulated browser callbacks and temporary manifests. They exercise an actual delayed retry against mocked HTTP.

## Future live operation only

**The commands below create research records and send external traffic. They were not executed in Phase 2.** First review the offline plan. Have the local WAMP site and its built Vite assets available, the product seeded and an interactive desktop available. Use the database queue on the application connection. Ensure no other worker is listening to comparative queues.

Configure distinct GA4 browser and server streams, the existing MP endpoint, and the research Pixel, Graph v26.0 CAPI and Meta test code. Keep credentials server-side. The collector checks the local configuration, product, destination digests and version pins. It stores an opaque keyed configuration fingerprint, including the Vite manifest, in the manifest and run metadata. A changed fingerprint or revision stops execution. Final collection requires clean Git status throughout. Use a unique batch ID beginning with a letter or digit and containing only letters, digits, underscores and hyphens, at most 80 characters.

Run the pilot first and review all eight positions before any separately authorized final collection.

```powershell
# Future pilot only
npm.cmd run experiment:collect-comparative -- --mode=pilot --batch-id=infoteh-pilot-01 --execute

# Future final collection only, after freezing the revision and configuration
npm.cmd run experiment:collect-comparative -- --mode=final --batch-id=infoteh-final-01 --execute
```

### Manifest and recovery

- Each batch exclusively creates `storage/app/research/collections/<batch>/`. Keep this ignored directory private. The collector holds an exclusive `.collecting` lock and writes a checksummed `manifest.json` by same-directory temporary write and rename. The checksum detects accidental changes.
- A position moves from `planned` to `attempting` before launch. The collector checkpoints the assigned Laravel UUID and artifact directory, browser assessment, then server evidence and terminal status. Run directories contain browser observations and summaries. A failed funnel may have only partial evidence. Inspect Laravel's persisted run and attempts alongside the manifest.
- A `completed` position means the apparatus checks passed. A terminal delivery failure, missing transport or retry can occur in a completed position. An apparatus or ownership failure stops the batch and preserves the attempted position, including available evidence and an infrastructure failure stage.
- To pause deliberately, create an empty `PAUSE` file inside the active batch directory. Allow the current session to finish and the collector to exit. Remove only that marker before resuming. Use the original mode and batch ID.
- Resume verifies the schedule, role, revision, fixed settings, configuration, checksums, completed artifact hashes and matching database prefix. It skips completed positions and refuses attempted, failed, reordered or corrupted positions. A crash may leave a lock or temporary file. Preserve the directory, inspect process and database state, and reconcile manually. Never clear queues, regenerate missing files or relabel an attempted slot as planned.

```powershell
# Future live resume after a clean pause
npm.cmd run experiment:collect-comparative -- --mode=pilot --resume=infoteh-pilot-01 --execute
npm.cmd run experiment:collect-comparative -- --mode=final --resume=infoteh-final-01 --execute
```

## Browser evidence

Laravel allows exactly the selected provider on the storefront and scheduler. Missing or inconsistent comparative metadata fails closed. The router continues requests in unblocked arms and aborts only the selected provider's classified loader and event routes in controlled arms. The browser checks the first-party instrumentation and configured destination on each page, counts routed documents and requests, and compares route decisions with passive observations. Foreign provider traffic, missing instrumentation, wrong configuration, incorrect blocking and a broken funnel are integrity issues.

- Require a single exact event UUID in GA4 `ep.testbed_event_id` or Pixel `eid`, the selected provider, the configured `tid` or Pixel `id`, and the mapped `en` or `ev`. GA4 names are canonical. Meta maps in order to ViewContent, AddToCart, InitiateCheckout and Purchase.
- **Primary response** requires the above identity and an observed 2xx response with lifecycle `finished` or `response_received_aborted`. **Strict completion** requires `finished` and the same 2xx and identity tests. Preserve all original outcomes including GA4 204 followed by abort. Outstanding requests at the cutoff are recorded separately as `pending_at_cutoff`.
- Invocations, SDK loads, blocked or failed requests, HTTP errors and unmatched observations cannot independently qualify. Retain duplicates, per-event counts, review flags and unmatched rows. Missing transports alone do not invalidate a run. A lack of observable blocking opportunities is flagged for review.
- The audit separates Meta configuration calls, `connect.facebook.net//log/error` diagnostics, classified requests and unexpected traffic. A diagnostic increments its own count. Additional external traffic merits review. No raw third-party query strings, request bodies, traces or screenshots are written to comparative browser artifacts.

## Server evidence and timing

After the funnel and browser evidence checkpoint, Laravel verifies the completed run, ordered UUIDs, product, amounts, provider, destination and payload policy. Client-only positions require no dispatches. Each augmented position uses a dedicated `comparative-<run UUID>` queue. Both F and H use the genuine browser user agent and direct IPv4 or IPv6 loopback peer. The browser can set cookies normally. Neither `fbp` nor `fbc` enters comparative CAPI context or fallback logic.

The [bounded worker](../app/Research/ComparativeWorker.php) checks the exact four pending dispatches and fresh, unreserved serialized jobs. It verifies the remaining expected jobs and retry numbers under a database lock before each reservation. An inconsistent job halts processing. Network I/O happens after the reservation transaction. Avoid manually draining these queues.

The first eligible attempt starts directly after the checks with no manual delay. Existing job policy allows three total attempts per event, at most 12 per run. HTTP 429, 5xx and transport exceptions follow the existing 5 s and 30 s retry delays. The third configured backoff is unused. The worker polls delayed jobs every 250 ms within a 180 s reservation horizon, allowing for twelve 10 s HTTP timeouts and the retry waits. An in-flight request may finish after the cutoff. The parent command has a 210 s limit. Remaining or inconsistent jobs stop progression for review and stay available for diagnosis.

Record initial queue wait in whole seconds, each HTTP attempt duration in milliseconds, timestamps, retry count, outcomes, response status, acknowledgment, remaining jobs and terminal dispatch state separately. GA4 requires HTTP 2xx. Meta also requires `events_received=1` and no provider error. Retain message counts when supplied and keep missing counts distinct from zero. Do not persist raw provider messages. Acknowledgment provides no proof of analytics reporting, attribution, identity matching or deduplication.

## Limitations and Phase 3

The [Phase 1 report](comparative-readiness.md) and follow-up validation remain engineering evidence. The allowlist warning cleared, yet the four CAPI messages persisted. The sanitized categories suggested matching or data-quality guidance. Their precise meaning remains unknown. Loopback limits matching. The observed SDK diagnostic was separate from ecommerce traffic. Provider scripts can change independently of the pinned browser. Controlled loader blocking can prevent transport attempts entirely and does not represent every commercial blocker.

The new integrated live path still needs an authorized pilot. Review manipulation, diagnostic counts, queue timing, unmatched observations and version consistency before freezing the final study. Phase 3 must independently validate persisted evidence and export only the intended final batch. Within each session, use sets of qualifying ground-truth UUIDs for browser responses (B) and server acknowledgments (S). Combined coverage uses **B ∪ S**, server-only recovery uses **S ∖ B**, and overlap uses **B ∩ S**. Compute strict coverage, client loss, endpoint acceptance, duplicates, retries, diagnostics, latency and run-level consistency separately. The session is the replication unit. No comparative exporter, analysis workbook or manuscript changes are included.
