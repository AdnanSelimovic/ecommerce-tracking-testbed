import { classifyRequest } from './provider-classifier.js';

// A loader callback and a network completion describe the same script.
export function ga4ControlCounts(observations) {
    const network = observations.filter((row) => row.provider === 'ga4' && row.layer === 'network');
    return {
        ga4_loader_finished_count: network.filter((row) => row.resource_kind === 'script' && row.outcome === 'finished').length,
        ga4_event_response_aborted_count: network.filter((row) =>
            row.resource_kind === 'event_transport' && row.outcome === 'response_received_aborted').length,
    };
}

// Meta's existing validator checks the funnel, multiplicity and event names.
// Here we check the actual destination and loader evidence for both controls.
export function unblockedProblems(provider, events, observations, summary, destination) {
    const problems = [];
    const network = observations.filter((row) => row.layer === 'network');
    const loaders = network.filter((row) => row.resource_kind === 'script');
    const completed = (row) => row.outcome === 'finished' && row.response_status >= 200 && row.response_status < 300;
    if (!destination || observations.some((row) => row.provider !== provider)) problems.push('Check provider isolation and destination.');
    if (loaders.length !== 4 || !loaders.every(completed)) problems.push('Expected four successful loader requests.');
    if (provider === 'meta') {
        const external = summary.external_requests;
        if (external['GET connect.facebook.net /en_US/fbevents.js'] !== 4
            || external['GET connect.facebook.net /signals/config/:pixel'] !== 4
            || Object.values(external).reduce((sum, count) => sum + count, 0) !== 12) {
            problems.push('Review additional or missing Pixel requests.');
        }
        if (summary.meta_config_responses.length !== 4 || summary.meta_config_responses.some((r) => !r.matches || r.status !== 200)) {
            problems.push('Check Pixel configuration responses.');
        }
        if (network.some((r) => r.resource_kind === 'event_transport' && r.metadata?.pixel_id !== destination)) {
            problems.push('Pixel destination differs from the storefront configuration.');
        }
        return problems;
    }

    const funnel = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'];
    const rows = observations.filter((r) => r.resource_kind === 'event_transport');
    if (events.length !== 4 || new Set(events.map((e) => e.event_id)).size !== 4 || rows.length !== 8) {
        problems.push('Expected four distinct events, four GA4 calls and four GA4 transports.');
    }
    for (const [i, name] of funnel.entries()) {
        const event = events[i];
        const matched = rows.filter((r) => r.ground_truth_event_id === event?.event_id && r.provider_event_name === name);
        const calls = matched.filter((r) => r.layer === 'js_invocation');
        const requests = matched.filter((r) => r.layer === 'network');
        if (!event?.event_id || event.event_name !== name || calls.length !== 1 || requests.length !== 1
            || !requests[0].metadata?.destination_matches) {
            problems.push('Review GA4 invocation, identity and request count for ' + name);
        } else if (!completed(requests[0])) {
            const request = requests[0];
            problems.push('Review GA4 ' + name + ' transport (' + request.outcome + ', HTTP ' + (request.response_status ?? 'unobserved') + ').');
        }
    }
    let issued = 0;
    for (const [key, count] of Object.entries(summary.external_requests)) {
        const [, host, path] = key.split(' ');
        if (classifyRequest('https://' + host + path)?.provider !== 'ga4') problems.push('Review unexpected external request.');
        issued += count;
    }
    if (issued !== network.length) problems.push('External request count differs from completed and failed requests.');
    return problems;
}
