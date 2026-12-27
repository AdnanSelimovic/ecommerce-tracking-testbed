# Comparative readiness · Phase 1

**CONDITIONALLY READY for Phase 2 development.** The three unblocked engineering funnels established browser transport and isolated server delivery under headed Chromium. Before collecting comparative data, define how to count GA4 responses followed by aborts, review Meta diagnostics, and fix the worker timing and final provider selection rules. These single runs cannot estimate a blocking effect or a coverage gain.

## Scope and environment

Started on clean `main` at `57478bb4595481c955ef2277f9fa0d35db42c2da`. Each live run recorded this base with local changes. No final collector, exporter, schema, manuscript or historical report changes. No blocked or headless trials were repeated.

| Preflight | Verified locally |
|---|---|
| Windows WAMP | PHP 8.4.15, Composer 2.9.3, Laravel 13.32.0, MySQL 8.4.7 connected. Apache served health, catalogue and built CSS/JS with HTTP 200. Vite 6.4.3 manifest present, no hot file. |
| Automation | Node 24.12.0, npm 11.6.2, Playwright 1.63.0, bundled Chromium 153.0.8010.12. Same versions recorded across runs. |
| Destinations | Enabled GA4 browser and separate server stream, standard Measurement Protocol (MP) and debug endpoints. Meta Pixel and CAPI configured for the research destination with test code, Graph API v26.0. |
| Queue | Database driver. Zero jobs and zero failed jobs before and after. No unrelated jobs processed. |

The existing Laravel funnel supplies UUID ground truth, browser observations, conditional scheduling and attempt history. The [prior validation](meta-validation.md) documents four manual **Deduplicated** labels with matching visible ID prefixes for an earlier cookie-enriched run only. The [methodology pilots](meta-methodology.md) found headed Pixel transport where headless transport was absent, and eight CAPI receipts across controlled blocking and disabled JavaScript. Those observations motivated a headed comparison with the same server inputs.

### Changes

- Added `--meta-validation --pilot=unblocked`. Pixel operates normally. The coordinator strips both cookies before persistence. The existing pilot factory requires the actual agent and direct loopback peer and rejects cookie enrichment. The worker bypasses later-cookie lookup. Ordinary validation keeps its original behavior.
- Added `--ga4-validation` for client-only and augmented controls. Laravel checks fixed engineering conditions and isolates providers across both channels. Augmented controls use dedicated queues. GA4 validation guards destination changes, avoids redirects and suppresses raw transport error details.
- Extended browser checks for loader and configuration responses, event names, UUIDs, destinations, multiplicity and unexpected external requests. GA4 controls require an exact single `ep.testbed_event_id`, `en` and matching `tid`. Existing GA4 collectors retain their correlation and summary behavior.

## Live engineering evidence

27 December 2026, UTC per Laravel. Each row used a fresh nonpersistent headed Chromium context, full synthetic consent, standard privacy, JavaScript enabled, service workers blocked, routing active with all requests continued, and a 10,000 ms wait after each confirmed action. One seeded `testbed-wireless-headphones`, EUR 129.00, quantity one. All three recorded `engineering_validation`, the corresponding validation family and a null batch ID.

| Run and UTC window | Ground truth | JS calls | Network loaders | UUID-matched browser events | Server dispatches / attempts |
|---|---:|---:|---|---|---|
| Meta augmented 10:54:22–10:55:03 | 4 | 4 | 4 × 200 | 4 finished, HTTP 200 | 4 / 4, HTTP 200 |
| GA4 client 10:57:13–10:57:54 | 4 | 4 | 4 × 200 | 4 HTTP 204 then aborted | 0 / 0 |
| GA4 augmented 10:58:09–10:58:51 | 4 | 4 | 4 × 200 | 4 HTTP 204 then aborted | 4 / 4, HTTP 204 |

Twelve distinct event UUIDs, four in order per run. Each joined to exactly one invocation and one network event with the expected provider name and destination. Each augmented UUID also joined to one matching server event with the original event time. No unmatched, duplicate, cross-provider, blocked or additional external requests were observed. No server retries or failed attempts.

| Canonical event | Meta name | Pixel ms | CAPI ms | GA4 client browser ms | GA4 augmented browser ms | MP ms | Debug command ms |
|---|---|---:|---:|---:|---:|---:|---:|
| view_item | ViewContent | 61 | 615 | 148 | 156 | 262 | 522 |
| add_to_cart | AddToCart | 25 | 911 | 79 | 62 | 225 | 391 |
| begin_checkout | InitiateCheckout | 25 | 376 | 70 | 57 | 219 | 393 |
| purchase | Purchase | 29 | 657 | 57 | 60 | 226 | 393 |

Browser durations end at the observed finish or failure callback. Server durations are persisted attempt times excluding queue residence. Both workers started after the browser funnel and queue inspection. Manual checks produced different queue waits (Meta 118–147 s, GA4 24–54 s, second precision). These timings do not support a provider performance comparison.

**Meta.** Four SDK loads took 30–117 ms. All four Pixel configuration responses returned 200 for the configured destination. Four `/tr/` requests carried the exact Laravel UUID in `eid` and the expected name and Pixel ID. The browser created `_fbp` naturally and had no `_fbc` at inspection. Neither field entered any saved dispatch context or CAPI payload. All four website payloads used the configured test code and only the actual browser agent and direct IPv6 loopback peer in `user_data`.

Each CAPI response had `events_received=1`, a trace reference and **one provider message**. The previous three augmented Meta validations had zero messages per receipt. The recorder intentionally keeps counts and omits message text that may echo inputs. The cause and significance are unknown. Review available Test Events diagnostics for this delivery window (10:56:49–10:56:52 UTC) before expanding. Loopback has limited matching value. Deduplication for these new pairs remains unverified.

**GA4.** Each control issued four loader GETs (client 152–256 ms, augmented 164–250 ms) and four `/g/collect` POSTs. The observer received HTTP 204 before Chromium emitted `requestfailed` with `net::ERR_ABORTED` in every case. It recorded `response_received_aborted` independently of intentional blocks and failures with no response. The strict finished-request check returned exit 1 in both runs despite completed funnels. All eight requests ended within 156 ms, well inside the waits. Among pre-existing GA4 browser transports, 186 also had 204 and the same error (184 classified as response-then-abort, two older rows as failed). This pattern predates headed validation. Its underlying browser cause remains unresolved. No run was replaced.

The original GA4 summaries counted four script callbacks plus four network completions as eight loader finishes. Network rows and external request counts independently show four loads each. After collection, the engineering summary was corrected to count network loaders alone and distinguish aborted responses. Offline checks on preserved observations reproduced four loads and four warnings per GA4 run. The original files remain unchanged.

All four saved MP payloads matched factory reconstruction, including canonical names, event and run UUIDs, server channel and timestamps. Each normal `/mp/collect` POST returned 204. Separate `/debug/mp/collect` checks with `ENFORCE_RECOMMENDATIONS` returned HTTP 200, exit 0 and zero validation messages each. Debug timing includes command overhead. GA4 uses distinct streams and a run-derived server client ID. Neither the debug results nor endpoint responses establish reporting, identity matching, attribution or deduplication on either platform.

## Reproduction

From the project root in PowerShell with the existing local WAMP test configuration and installed versions, run the isolated checks first.

```powershell
git status --short --branch
git rev-parse HEAD
php artisan test --compact
npm.cmd run test:experiment-runner
```

The following commands create **new live evidence**. Run individually only for a new validation. Start with empty dedicated queues and no competing workers. After each browser command inspect its new summary and observations. Preserve warnings and failed runs. A GA4 review exit requires inspecting the actual request outcomes before proceeding.

Before **each** worker, verify the completed engineering run, four ordered ground-truth UUIDs, four matching pending dispatches, expected provider, destination and payload policy. Inspect only that queue in `jobs`. Require exactly four unreserved, zero-attempt `DispatchServerTracking` jobs whose serialized dispatch IDs match those four rows exactly. Stop on any mismatch. Check for remaining jobs and delayed retries after each worker. The job limit alone cannot establish ownership.

```powershell
node experiment-runner/run-baseline.js --meta-validation --pilot=unblocked
# Verify meta-pilot ownership and cookie exclusion before delivery.
php artisan queue:work --queue=meta-pilot --stop-when-empty --max-jobs=4 --sleep=1

node experiment-runner/run-baseline.js --ga4-validation --tracking-mode=client_only
# Verify zero server dispatches before starting the next control.
node experiment-runner/run-baseline.js --ga4-validation --tracking-mode=server_augmented
# Verify ga4-validation ownership and separate stream before delivery.
php artisan queue:work --queue=ga4-validation --stop-when-empty --max-jobs=4 --sleep=1
```

For the new augmented GA4 run only, validate each of its four ground-truth event UUIDs once. The command below is the CLI equivalent of the in-process Artisan calls. Keep raw responses local. This validation retained only event names, HTTP status, exit status, message counts and elapsed time in a new local `debug-validation.jsonl`.

```powershell
1..4 | ForEach-Object {
    $eventId = Read-Host 'Next GA4 augmented event UUID in funnel order'
    php artisan tracking:validate-ga4-server $eventId
}
```

## Tests and preservation

| Isolated suites | Before | Final |
|---|---:|---:|
| PHP | 63 passed, 423 assertions | 66 passed, 458 assertions |
| Node | 19 passed | 22 passed |

PHP tests enforce in-memory SQLite, forward migrations and rejection of stray HTTP requests. Focused tests use faked queues and HTTP responses. Node tests simulate browser evidence, including partial responses, duplicates and foreign traffic. These tests supply no live receipts.

- Frozen GA4 architecture/blocking batch at `5900f174d4bf42c7798db5aa54f5eb88ba639324` and privacy/consent batch at `5a7ccecca82a6a01162a9805ee62dadd471d764f` each retained 40 runs and 160 events.
- Identical before/after SHA-256 over ID-ordered rows through preflight maxima, in order of runs (99), ground truth (396), browser observations (1,074), dispatches (104), attempts (104), orders (99), order items (99) and products (4) — `355c051bf3c316b63b478b4541d4c2be340116262b62a526412309f43fc911d1`.
- Identical sorted relative-path and content-hash fingerprint of all 314 prior private research, collection and Playwright files — `66993FC5BC2FCA019C519A6D904A698124A0932CA4F7AD995A8239A7F7F2758D`. Only the three new run directories were excluded from the second scan.
- Additions were three engineering runs, 12 events, 48 browser observations, eight dispatches, eight attempts, three orders, three order items and seven local evidence files. No product changes. Configured access token, MP secret and application key values were absent from these new rows and files. No dataset export or final collection was run.

## Phase 2 decisions

1. **Provider selection and isolation.** Engineering families isolate channels. Existing final roles intentionally exclude Meta. Define a separate comparative family with one explicit provider per run, fixed headed versions, the same browser settings and cookie-free CAPI policy for both Meta augmented conditions. Reject foreign traffic, jobs and unexpected destinations. Keep engineering runs outside final batches.
2. **RQ1, browser loss under controlled blocking.** The router already supports provider-specific loader and transport rules. Prior pilots and simulated tests cover those rules. The new GA4 controls are unblocked only. Verify manipulation for each provider in the future design. Distinguish blocked loaders, absent transports, invocations, exact requests, HTTP responses and clean completion. Predefine UUID-matched 2xx response coverage and show strict finished-only coverage separately. A finished-only rule would give 0/8 for these GA4 controls despite eight responses.
3. **RQ2, coverage and consistency.** Predefine qualifying channel evidence, observation cutoffs, queue start delay, retry horizon and treatment of partial or pending results. Count the union of qualifying UUIDs once against ground truth and report channel overlap and server-only recovery. Keep response diagnostics separate. Use repeated runs as the replication unit. Preserve failed attempts and incomplete runs under a fixed inclusion policy. Freeze the comparative code and configuration before collecting any final data.
