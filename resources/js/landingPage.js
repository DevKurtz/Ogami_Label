export function resolveLandingPage(subscription, requestedPage = null) {
    if (requestedPage === 'subscription' || !subscription?.active_paid) {
        return 'subscription';
    }
    return 'upload';
}
