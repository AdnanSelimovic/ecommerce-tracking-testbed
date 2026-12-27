# Meta browser behavior and cookie-free server delivery

Engineering pilots, 14 December 2026 · Ecommerce Tracking Testbed

**Use headed Chromium consistently for new GA4 and Meta comparisons.** Headless runs suppressed the Meta browser signal even with JavaScript enabled and no experimental blocking. Under the two intentional restrictions, the direct Laravel integration obtained eight endpoint acknowledgments without Pixel cookies. These pilots establish feasibility for measuring transport and endpoint coverage. They do not establish customer matching, final reporting, attribution or the size of an architecture effect.

The [earlier validation](meta-validation.md) now records the researcher's separate manual observation of four server events marked **Deduplicated**. The visible prefixes matched the four augmented Laravel IDs. That observation applies only to the earlier unblocked run. No manual platform result is assumed for the two pilots below.

## 1. Why the headless run lost the browser signal

The original headless run recorded four application calls and four library loads with no observed event transports. A successful script load, a call to the Pixel stub and a browser request represent different stages. Also, the bootstrap changed before the first successful headed run, so the original two runs alone could not isolate the cause.

### Matched diagnostic

The [diagnostic script](../experiment-runner/diagnose-meta-browser.js) used the same corrected application JavaScript in all modes. It ran two fresh browser processes and contexts per mode, in the order shell, headed, unified, unified, headed, shell. Each sequence loaded four local fixture pages with distinct event UUIDs and waited 10 seconds per action. Fixtures isolated the Pixel bootstrap from Laravel and the database. They do not contribute ground truth or observations to the thesis.

Playwright 1.63.0 and Chromium 153.0.8010.12 were constant. [Playwright documents the separate headless shell and regular Chromium headless channel](https://playwright.dev/docs/browsers#chromium-headless-shell). Including both distinguishes an effect confined to a particular binary from one shared across headless modes. No browser identity overrides, stealth extensions, SDK patches or detection workarounds were used.

Only the public library and its configuration were fetched from Meta. All conversion traffic was intercepted locally. Counts below describe **requests issued before interception**. The local response cannot establish Meta receipt. An independent route counter recorded requests even when the existing observer found no UUID. A separate image request tested the ability to observe ordinary browser traffic.

| Execution mode | Sequences | Application invocations | SDK and config loaded | Control images | Pixel requests issued | UUID and name matches |
|---|---:|---:|---:|---:|---:|---:|
| Default headless shell | 2 | 8 | 8/8 | 8 | 0 | 0 |
| Regular Chromium, headless | 2 | 8 | 8/8 | 8 | 0 | 0 |
| Regular Chromium, headed | 2 | 8 | 8/8 | 8 | 8 | 8 |

Across 24 actions the SDK initialized, drained the queue, counted one event per page and set its own browser cookie. All documents reported visible. No page errors or console warnings occurred. The SDK and configuration each returned HTTP 200 and byte-identical content across all modes. The direct request counter and independent observer agreed. No alternate destination appeared.

Additional single-event probes removed the application bootstrap and used a minimal Pixel call with the same automatic configuration and gateway opt-outs. They reproduced the difference in regular Chromium. The [public SDK](https://connect.facebook.net/en_US/fbevents.js) and the configuration served to this dataset contained headless classification logic. Passive Chromium JavaScript coverage showed a suppression path in Meta's bot-blocking module executing in the headless probe and absent from the headed probe. The uninstrumented probes had the same request counts.

**Interpretation.** Provider SDK filtering triggered by the headless environment is the best-supported explanation. The discrepancy occurs after the SDK consumes the event and before an observable network request. Missing Laravel UUIDs, a failed loader, an observer parsing error and the separate shell binary alone do not explain these results. This diagnosis concerns the observed SDK build and dataset configuration. It is neither a guarantee about future versions nor evidence of a server-side rejection. Earlier headless evidence remains intact.

### Implications for browser choice

Use a fresh headed context per run for **both** providers and architectures in the new comparison. Keep the same browser revision, viewport, desktop session, visibility, locale, routing, service-worker policy and observation window. Log SDK/configuration hashes and check an unblocked positive control before each batch. Record a failed control as an apparatus issue and investigate before continuing. Never silently replace failed trials or select runs based on successful delivery.

Using headed mode for only one provider would confound the provider comparison. Using both headlessly would risk a floor effect for Meta even in the baseline. Headed automation still differs from human usage, requires a stable graphical session and may be affected by focus or throttling. Retain headless results as a separate sensitivity check. The frozen GA4 runs used headless execution. Preserve them as earlier evidence and validate a fresh headed GA4 baseline before making new cross-provider comparisons. This work sent no GA4 validation traffic and did not change either frozen collector.

## 2. What Meta requires and what the testbed required

| Requirement | Source and interpretation |
|---|---|
| Website event | Meta's [server event parameters](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/server-event) and [best practices](https://developers.facebook.com/documentation/ads-commerce/conversions-api/best-practices) require the event name, occurrence time, source, website URL and customer information including browser agent. The pilots preserved the original ground-truth UUID in `event_id` and used `action_source=website`. |
| Minimum matching information | A user agent by itself falls within Meta's excluded subsets. The [customer information reference](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/customer-information-parameters) supports the browser's actual IPv4 or IPv6 address and agent, both unhashed. Neither Pixel cookie is universally mandatory. The documentation does not guarantee useful matching from a loopback address. |
| Cookies and identifiers | [Pixel browser and click IDs](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/fbp-and-fbc) have specific origins. A testbed event, session, order or run ID was never repurposed as a person or click identifier. No contact data, advertising ID, manufactured cookie or invented customer identity was supplied. |
| Local restriction | The previous factory accepted only a user agent plus a valid Pixel cookie. In ordinary validation the first GET could borrow a genuine cookie observed later in the same run. That policy fails when the SDK never runs. It was a local restriction, not a general Meta requirement. |
| Test operation | Graph API v26.0 received one event per request with the configured [test code at the request root](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/main-body). [Test Events still enter Meta's systems](https://developers.facebook.com/docs/marketing-api/conversions-api/using-the-api/). Credentials remain server-side. |

The new path is restricted to the two named full-consent engineering pilots. It reads the direct WAMP peer from `REMOTE_ADDR` and the actual HTTP user agent. All eight storefront requests arrived on IPv6 loopback `::1`. This is the genuine address of the local connection and carries no useful public network identity. Only direct IPv4 or IPv6 loopback is allowed. Missing peers, proxy-header substitutes, nonlocal addresses and unexpected Meta cookies cannot satisfy the pilot policy. The worker never searches later requests for an identifier in this path. Ordinary cookie-based validation is unchanged.

The API accepted this combination in these tests. Meta may discard or discount loopback information internally. A response provides no evidence of which fields were used for matching. No public IP lookup, guessed address or substitution of the worker host is warranted. If the endpoint later rejects the actual context, retain the rejection and classify the condition as limited by available inputs.

## 3. Live restricted pilots

One headed, server-augmented run per condition used a fresh context, full synthetic consent, the same seeded headphones, quantity one, EUR 129.00, and 10 seconds after each action. Both used the existing deterministic Laravel funnel and the same routing infrastructure with service workers disabled. The only experimental restriction in each run was the one named below. Times use Europe/Sarajevo.

| Evidence | Controlled Meta blocking | JavaScript disabled |
|---|---|---|
| Run ID | `62cbbe0a-c861-47d7-943e-d490cb87aa68` | `09db287e-74ac-4116-a5d3-01196a0d7a6a` |
| Storefront window | 10:06:31–10:07:12 | 10:07:52–10:08:33 |
| Laravel ground truth | 4 distinct events in order | 4 distinct events in order |
| Pixel invocations | 4 correlated calls | 0 |
| SDK loader | 4 attempted, 4 policy blocks, no HTTP responses | 0 attempted, 0 blocks |
| Browser event transports | 0 | 0 |
| Browser failure reason | Loader deliberately aborted by the Meta policy | JavaScript execution disabled at context creation |
| Available CAPI fields | Direct agent and loopback IP, no `fbp` or `fbc` | Same |
| Dispatches and attempts | 4 created, 4 attempted once | 4 created, 4 attempted once |
| Server delivery window | 10:07:38–10:07:40 | 10:08:57–10:08:59 |
| Endpoint receipts | Four HTTP 200, each with `events_received=1` | Four HTTP 200, each with `events_received=1` |
| Provider messages, retries, server failures | 0, 0, 0 | 0, 0, 0 |
| Attempt latency, mean and range | 466.25 ms, 359–561 ms | 589.75 ms, 272–1,296 ms |
| Manual platform observation | Unverified | Unverified |

The original controlled policy targeted GA4 only. The pilot selects Meta explicitly. The classifier recognizes the Pixel loader and Facebook event transport. Four actual GETs to `connect.facebook.net/en_US/fbevents.js` ended as `blocked_by_client` with recorded policy decisions and Chromium blocking errors. No SDK loaded, so no event transport arose to abort. The transport rule was tested separately with a simulated request. The experiment models a controlled loader block, not a commercial blocker or a transport-only intervention. With JavaScript disabled the router continued requests and the browser attempted no external requests. Neither pilot produced GA4 or managed gateway evidence.

### Per-event evidence

Each UUID below is shared by Laravel and its corresponding CAPI event. The blocked-run invocation also matched each UUID. The JavaScript-disabled run has no browser invocation ID. Every row retained the Laravel timestamp at second precision and the expected Meta name. Latencies cover the worker attempt, excluding queue residence.

| Ground truth → Meta | Controlled UUID | ms | JS-disabled UUID | ms |
|---|---|---:|---|---:|
| view_item → ViewContent | `0a18313d-160c-47bc-9727-7865fdeeed80` | 513 | `f3ae2364-695e-4924-af48-721af6c335fd` | 406 |
| add_to_cart → AddToCart | `bd9a4e93-1d34-4342-bc61-b99c99553c2b` | 359 | `ee81f0f6-f32c-40dd-835e-ee2c46894c39` | 385 |
| begin_checkout → InitiateCheckout | `d3954661-f7d8-4b76-bf6a-71215aea7f89` | 432 | `0e3c171a-6be0-494f-9abe-05a36ed10238` | 1,296 |
| purchase → Purchase | `09ee6818-fbc5-4b99-b6e0-982fa929b039` | 561 | `058e046c-8534-401e-9ade-b2f42e402e9a` | 272 |

Each worker was deliberately started after reviewing queued records. These timings cannot estimate normal end-to-end latency or a restriction effect. The single longer checkout attempt materially affects the second mean. Zero browser transports means these pilots supplied no browser/server pairs for testing deduplication. For platform follow-up, inspect **Ecommerce Tracking Testbed → Test Events** in the delivery windows above. Compare Server event names, visible ID prefixes, processing status, diagnostics and any unexpected Browser entries. Record missing visibility separately from rejection.

## 4. Implications for the original research questions

The following recommendations follow section 3 of the *IT Master Thesis Proposal – v11 Working Copy*. They preserve the questions and distinguish levels of evidence.

| Question | Implication |
|---|---|
| RQ1 · Client-side loss under restrictions | The two restrictions both yielded 0/4 browser transports, with different causes. Measure invocation and transport separately. Use a headed unblocked baseline and matched client-only runs before estimating loss. Avoid extrapolating to all blockers or restrictive settings. |
| RQ2 · Completeness and consistency under augmentation | The pilots yielded 4/4 endpoint receipts per restriction. Count the union of distinct ground-truth UUIDs with qualifying evidence, never the sum of channels. Report per-channel results and platform evidence separately. One run per condition cannot establish consistency or causal improvement. |
| RQ3 · Consent and discrepancy | Both pilots used full consent. They provide no estimate for partial or denied consent. Keep the existing eligibility rules. Distinguish intentional suppression from delivery failure and record counts against both total ground truth and eligible events. Never use alternate matching fields to override consent. |
| RQ4 · Architecture and operations | Queue isolation, context validation and per-attempt records enable diagnosis but add configuration and maintenance. Compare attempt duration, queue delay, retries and end-to-end time separately with consistent worker scheduling. Track SDK changes and the cost of operating a headed environment. |

**Before expansion**, validate an unblocked headed Meta run under the same agent-plus-peer-only policy and the same worker timing planned for restricted runs. The earlier successful unblocked run used a Pixel cookie. Comparing it directly would vary both restriction and matching inputs. Keep cookie enrichment as a separate sensitivity check if needed. Verify headed GA4 controls independently, predefine the observation cutoff and retry handling, and summarize repeated runs as the replication unit. The four dependent actions within one session are not four independent replications. No hypothesis test or final collection was performed.

## 5. Reproduction and preservation

The [diagnostic](../experiment-runner/diagnose-meta-browser.js) requires only the public Pixel ID in the Node process environment. It generates a unique directory. The pilot commands use Laravel's existing local test configuration. Run each only when a new engineering trial is intended. Check that the dedicated queue starts empty. For each run, check the browser summary and four pending Meta dispatches before starting the bounded worker.

```powershell
$priorPixel = $env:META_PIXEL_ID
try {
    $env:META_PIXEL_ID = '<public research Pixel ID>'
    node experiment-runner/diagnose-meta-browser.js
} finally {
    $env:META_PIXEL_ID = $priorPixel
}

npm.cmd run validate:meta -- --pilot=controlled
php artisan queue:work --queue=meta-pilot --stop-when-empty --max-jobs=4 --sleep=1

npm.cmd run validate:meta -- --pilot=javascript_disabled
php artisan queue:work --queue=meta-pilot --stop-when-empty --max-jobs=4 --sleep=1
```

The browser checks validate manipulation separately from server results. Inspect the database queue for delayed retries after each worker stops. The validation family and engineering role remain outside final collections. The run metadata adds `meta_pilot` and `controlled-meta-routing-v1`. No schema changes were required.

- The six diagnostic JSON files are in `storage/app/research/playwright/meta-diagnostic-5f00ebda-e3ce-4771-af51-8bb0cfd846a6/`. The SHA-256 prefixes for application source, SDK and configuration were `7b3d8e86b6f9`, `e184125c061c` and `e62a88202116`. Supplemental minimal-script and coverage probes were separate from these six diagnostic sequences.
- Each new run directory under `storage/app/research/playwright/<run-id>/` contains the runner's `browser-observations.json` and `run-summary.json`. A separate read-only database extraction produced `pilot-evidence.json` for these two runs, with ground truth, dispatches and attempts in distinct arrays. No credential, cookie value or raw user agent is included. Detailed response references remain in the local database.
- Verification passed 63 PHP tests with 423 assertions and 19 Node tests. The automated tests use isolated SQLite and HTTP mocks. No credential matches appeared in the checked evidence or Laravel logs. The dedicated queue was empty after each pilot.
- Before and after SHA-256 comparisons matched across 302 pre-existing research files and the prior 97 run records with 388 ground-truth events, 1,062 browser observations, 96 dispatches and 96 attempts. These include the two frozen GA4 datasets and the previous Meta validation evidence. The report update is separate from those records.
