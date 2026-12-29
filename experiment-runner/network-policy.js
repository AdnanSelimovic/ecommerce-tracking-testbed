import { classifyRequest } from './provider-classifier.js';

/**
 * Fixed routing infrastructure for both final browser conditions.
 * Playwright routing disables HTTP cache, so the control condition routes and
 * continues every request. Existing GA4 collections retain their default.
 */
export class ControlledNetworkPolicy {
    constructor(blockingMode, provider = 'ga4') {
        if (!['ga4', 'meta'].includes(provider)) throw new Error('Unsupported blocking target');
        this.provider = provider;
        if (!['none', 'controlled'].includes(blockingMode)) {
            throw new Error('blocking mode must be none or controlled');
        }
        this.blockingMode = blockingMode;
        this.blockedRequests = new WeakSet();
        this.routedRequests = new WeakSet();
    }

    async install(context) {
        await context.route('**/*', (route) => this.handle(route));
    }

    async handle(route) {
        const request = route.request();
        this.routedRequests.add(request);
        const classification = classifyRequest(request.url());
        if (this.blockingMode === 'controlled' && classification?.provider === this.provider) {
            this.blockedRequests.add(request);
            await route.abort('blockedbyclient');
            return 'block';
        }

        await route.continue();
        return 'continue';
    }

    wasIntentionallyBlocked(request) {
        return this.blockedRequests.has(request);
    }
}
