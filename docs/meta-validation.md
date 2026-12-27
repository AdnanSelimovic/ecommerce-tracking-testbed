# Meta engineering validation, 14 December 2026

**The two headed runs passed browser and direct API checks. The researcher also confirmed four deduplicated server events in Meta Events Manager.** Keep these runs outside the thesis datasets.

## Manual platform observation

The researcher inspected Events Manager for the augmented run `f48ac252-fddc-4a4d-ab90-4a839d0bfdf3`. Meta explicitly marked **ViewContent, AddToCart, InitiateCheckout and Purchase** as **Deduplicated** on the server side. The visible event ID prefix for each matched the corresponding Laravel UUID in the augmented column below. This evidence comes from manual inspection. Full UUID equality was verified independently in local records. The UI comparison covered visible prefixes only. This finding is limited to these four events. It does not establish final analytics reporting, customer matching or attribution.

## Live evidence

All times below use Europe/Sarajevo (UTC+1). The [reproduction steps](../README.md#meta-engineering-validation) use Playwright 1.63.0, Chromium 153.0.8010.12, a fresh context, JavaScript enabled, standard privacy, full synthetic consent and a 10-second window after each action. The existing routing policy continued requests with blocking mode `none`. Service workers remained disabled. WAMP Apache and MySQL were running, Laravel returned HTTP 200, Vite built the assets and the database queue was empty at preflight.

| Run and local time | Laravel | Pixel calls | Pixel requests with matching UUID | Laravel CAPI |
|---|---:|---:|---:|---:|
| Initial headless client, 09:50:44–09:51:25 · `264c82b9-4a14-42ae-84be-172149b3ffc2` | 4 | 4 | 0 | 0 |
| Headed client, 09:54:04–09:54:46 · `08502a32-faa6-488c-b04d-5c29c8d5a4dc` | 4 | 4 | 4 | 0 |
| Headed augmented, 09:55:02–09:55:44 · `f48ac252-fddc-4a4d-ab90-4a839d0bfdf3` | 4 | 4 | 4 | 4 |

The first run completed the storefront journey but failed the browser evidence check. It is retained separately. Its four library loads returned 200. Isolated probes with event requests intercepted locally reproduced the missing transport headlessly. Headed Chromium produced a Pixel request and an unexpected gateway POST. The downloaded Pixel configuration opted into OpenBridge even though automatic integration had been disabled in the dashboard. The SDK's `skipOpenbridge` command suppressed the gateway in a subsequent probe. This is an observed implementation detail without a verified public API guarantee. The initial run lacked a complete external request inventory, so its gateway activity is unknown.

Both headed runs used the corrected bootstrap. Each had four library GETs, four configuration GETs and exactly four completed `www.facebook.com/tr/` requests. The client run also had one `connect.facebook.net//log/error` SDK diagnostic of unknown cause. No PageView, extra ecommerce request, gateway destination, controlled block, GA4 request or GA4 server dispatch was observed in the headed runs.

| Laravel → Meta | Client-only UUID | Augmented UUID shared by Pixel and CAPI | Pixel HTTP, both runs | CAPI HTTP / events_received / latency |
|---|---|---|---:|---|
| view_item → ViewContent | `dd9dfed9-d878-469b-8302-25badb212ac9` | `2a6aadf4-27d0-4113-a498-280571041d3a` | 200 | 200 / 1 / 693 ms |
| add_to_cart → AddToCart | `deaa3785-7877-4951-9012-798652a22354` | `ef178aa1-9929-4239-a43a-4e597aea43cc` | 200 | 200 / 1 / 462 ms |
| begin_checkout → InitiateCheckout | `967eaebe-2f89-483c-a86b-8b81789ec3a6` | `7f09cdca-0782-4980-84b8-cf9c9700d427` | 200 | 200 / 1 / 365 ms |
| purchase → Purchase | `53705a14-d343-4dda-be77-613db5055184` | `ac9d44c4-86c8-4044-8c7e-8e191662a307` | 200 | 200 / 1 / 382 ms |

The seeded wireless headphones were product 1, quantity 1, EUR 129.00 per unit and total throughout. Both channels carried matching line items. Checkout and purchase had one item. Pixel timestamps fell within two seconds of server occurrence. CAPI used the exact Laravel occurrence in Unix seconds, `action_source=website`, query-free source URLs for product, cart, checkout and checkout POST, and the synthetic order number for Purchase. The browser sees the order confirmation after the POST.

At 09:56:04–09:56:06 a bounded worker processed only `meta-validation`. Four Graph v26.0 requests each contained a single event and the configured top-level test code. Each attempt returned one receipt, zero messages and a distinct trace ID. Each dispatch was marked `endpoint_accepted` once. Zero jobs remained. No duplicate requests appeared within either channel. The manual observation above supplies separate evidence of [Meta deduplication](https://developers.facebook.com/documentation/ads-commerce/conversions-api/deduplicate-pixel-and-server-events).

## Audit and changes

- **Existing design.** Laravel records UUIDs before tracking, with a single purchase per order. A session queue hands event IDs to Blade once. The browser calls `fbq` and the server reuses the same mapping through a queued job. Database uniqueness covers event/provider and dispatch/attempt number. Attempts capture timing, HTTP status and outcome. The worker already added a test code at request level. The observer previously searched for UUID substrings anywhere in URLs or bodies.
- **Provider isolation.** Independent configuration existed, but ordinary runs could use every configured provider. Partial consent allowed Pixel outside the privacy family. Experiment 1's export rejects Meta even though its browser summary validator does not. Experiment 2's collector and persisted validator reject Meta. The new shared policy excludes GA4 in Meta validation and Meta in both GA4 final collections. Meta requires full consent. Pending browser IDs are rechecked against the bound run.
- **Pixel.** Restored the [standard bootstrap alias](https://developers.facebook.com/documentation/meta-pixel/get-started), disabled [automatic configuration](https://developers.facebook.com/documentation/meta-pixel/advanced) before init, opted out of OpenBridge and retained explicit calls for the [four standard events](https://developers.facebook.com/documentation/meta-pixel/reference). The observer checks the exact `eid` field, name and destination, records selected ecommerce fields and counts external requests independently. The validator reports missing, conflicting and duplicate evidence. Raw tracing is disabled for this path.
- **CAPI.** A user agent alone fails [baseline matching requirements](https://developers.facebook.com/documentation/ads-commerce/conversions-api/best-practices). Laravel previously treated Pixel cookies as encrypted. The middleware now preserves them. The worker checks [website parameters and timestamp](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/server-event) and uses the real browser agent and Pixel-issued [browser ID](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/fbp-and-fbc). Only the first GET needed a later same-run cookie. No IP, contact details, invented customer IDs or click identifiers were supplied. Missing context fails locally. The mapper uses [contents](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/custom-data) and recorded prices. The bearer credential stays on the server, redirects are disabled and response evidence excludes free-form provider text. The [test code](https://developers.facebook.com/documentation/ads-commerce/conversions-api/parameters/main-body) applies only to server requests. [Meta explains that test events still enter its systems](https://developers.facebook.com/docs/marketing-api/conversions-api/using-the-api/).

## Verification and preservation

The working tree began clean at `b063cc12b28cf757dd9fd00bcf1be0284911e82d`. The original suites passed 56 PHP tests and 15 Node tests after isolating the test harness. Final results were 61 PHP tests with 398 assertions and 18 Node tests. Tests use in-memory SQLite, forward-only migrations, empty provider configuration, prohibited stray HTTP and mocked responses. Coverage includes a two-unit purchase, price changes, consent, missing context, rejection, retries, credential handling and duplicate evidence. The final browser validator was replayed offline. It rejected the initial run and passed both headed runs. All four reconstructed CAPI payloads matched saved requests and their attempt responses matched dispatch evidence.

Before and after SHA-256 fingerprints matched for 296 historical files and for the frozen MySQL records covering 80 runs, 320 events, 880 browser observations, 80 dispatches and 80 attempts. No historical data was regenerated. Scans of validation records, JSON artifacts and Laravel logs found zero credential matches. Browser evidence is under `storage/app/research/playwright/<run-id>/`. Server evidence links through `experiment_runs`, `ground_truth_events`, `server_tracking_dispatches` and `server_tracking_attempts`. Keep raw evidence private.

### Files changed

- Laravel uses `app/Http/Controllers/ResearchAutomationController.php`, `app/Jobs/DispatchServerTracking.php`, `bootstrap/app.php`, `config/tracking.php`, and the classes in `app/Tracking` named ClientTrackingDelivery, ClientTrackingPayloadFactory, MetaClientEventMapper, MetaServerPayloadFactory, ServerTrackingScheduler, TrackingCoordinator and TrackingProviders.
- Browser and runner changes cover `resources/js/client-tracking.js`, `resources/views/research/debug.blade.php`, `package.json`, and `experiment-runner/{run-baseline,provider-classifier,network-observer,network-observer.test,meta-validation,meta-pixel.test}.js`.
- Test and documentation changes cover `phpunit.xml`, `tests/TestCase.php`, the ten existing feature test files for shared database setup, additional server fixtures, `tests/Feature/MetaValidationTest.php`, `README.md` and this report.

## Remaining checks

Keep the full study on hold. See the [browser and restricted-condition pilots](meta-methodology.md) for the headless comparison, cookie dependency and limitations. Recheck SDK behavior, domain diagnostics and managed integration settings before scaling.
