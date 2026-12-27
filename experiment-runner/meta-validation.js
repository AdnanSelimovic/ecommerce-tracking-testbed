const funnel = [
    ['view_item', 'ViewContent'], ['add_to_cart', 'AddToCart'],
    ['begin_checkout', 'InitiateCheckout'], ['purchase', 'Purchase'],
];

// Browser evidence only. Completion of the storefront journey is independent.
export function metaBrowserProblems(events, observations, externalRequests, pilot) {
    const problems = [];
    const transports = observations.filter((row) => row.resource_kind === 'event_transport');
    if (events.length !== 4 || new Set(events.map((event) => event.event_id)).size !== 4) {
        problems.push('Expected four distinct ground-truth events.');
    }
    if (pilot === 'controlled' || pilot === 'javascript_disabled') {
        if (!funnel.every(([name], i) => events[i]?.event_name === name)) problems.push('Unexpected event sequence.');
        if (pilot === 'javascript_disabled') {
            if (observations.length || Object.keys(externalRequests).length) problems.push('Unexpected browser traffic with JavaScript disabled.');
            return problems;
        }
        const loader = 'GET connect.facebook.net /en_US/fbevents.js';
        const network = observations.filter((row) => row.layer === 'network');
        if (Object.keys(externalRequests).length !== 1 || externalRequests[loader] !== 4 || network.length !== 4
            || network.some((row) => row.resource_kind !== 'script' || row.outcome !== 'blocked_by_client'
                || row.response_status != null || row.metadata?.policy_decision !== 'block')) {
            problems.push('Expected exactly four policy-blocked Meta loaders and no event requests.');
        }
        if (observations.some((row) => row.provider !== 'meta') || transports.length !== 4
            || !funnel.every(([, name], i) => transports[i]?.layer === 'js_invocation'
                && transports[i].provider_event_name === name && transports[i].ground_truth_event_id === events[i]?.event_id)) {
            problems.push('Expected four ordered Meta invocations matched to Laravel.');
        }
        return problems;
    }
    if (observations.some((row) => row.provider !== 'meta') || transports.length !== 8) {
        problems.push('Expected only four Pixel calls and four event requests.');
    }
    const pixels = new Set();
    for (const [i, [canonical, name]] of funnel.entries()) {
        const event = events[i];
        const rows = transports.filter((row) => row.ground_truth_event_id === event?.event_id);
        const js = rows.filter((row) => row.layer === 'js_invocation');
        const net = rows.filter((row) => row.layer === 'network');
        if (event?.event_name !== canonical || js.length !== 1 || js[0].provider_event_name !== name
            || net.length !== 1 || net[0].provider_event_name !== name || net[0].outcome !== 'finished'
            || !(net[0].response_status >= 200 && net[0].response_status < 300) || !net[0].metadata?.pixel_id) {
            problems.push('Check Pixel name, UUID, multiplicity and transport for ' + canonical);
        }
        pixels.add(net[0]?.metadata?.pixel_id);
    }
    if (pixels.size !== 1) problems.push('Inconsistent Pixel destinations.');
    let requests = 0;
    for (const [key, count] of Object.entries(externalRequests)) {
        const [, host, path] = key.split(' ');
        if (['facebook.com', 'www.facebook.com'].includes(host) && /^\/tr\/?$/.test(path)) requests += count;
        else if (host !== 'connect.facebook.net') problems.push('Review additional destination ' + host);
    }
    if (requests !== 4) problems.push('Expected four Pixel requests including pending requests.');
    return problems;
}
