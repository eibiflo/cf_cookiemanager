(function (signalMap) {
    /*
     * Consent Mode v2 update, called first in onAccept and onChange.
     *
     * Filled by ConsentModeService::buildUpdateFunction(). Sends what the platform's banner
     * library sends (consent-mode.js): all four Google keys, ad_storage to Microsoft UET, both
     * Clarity keys. Each vendor only when its function exists, each in its own try.
     */
    var GOOGLE_KEYS = ['ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage'];
    var UET_KEYS = ['ad_storage'];
    var CLARITY_KEYS = ['ad_Storage', 'analytics_Storage'];
    var clarityGranted = false;

    function grantedKeys(vendor) {
        var granted = [];
        for (var service in signalMap) {
            if (!Object.prototype.hasOwnProperty.call(signalMap, service) || !cc.allowedCategory(service)) {
                continue;
            }
            var keys = signalMap[service][vendor] || [];
            for (var j = 0; j < keys.length; j++) {
                if (granted.indexOf(keys[j]) === -1) {
                    granted.push(keys[j]);
                }
            }
        }
        return granted;
    }

    function values(keys, granted) {
        var result = {};
        for (var i = 0; i < keys.length; i++) {
            result[keys[i]] = granted.indexOf(keys[i]) > -1 ? 'granted' : 'denied';
        }
        return result;
    }

    return function () {
        try {
            if (typeof window.gtag === 'function') {
                window.gtag('consent', 'update', values(GOOGLE_KEYS, grantedKeys('google')));
            }
        } catch (e) {}

        try {
            if (window.uetq && typeof window.uetq.push === 'function') {
                window.uetq.push('consent', 'update', values(UET_KEYS, grantedKeys('uet')));
            }
        } catch (e) {}

        try {
            if (typeof window.clarity === 'function') {
                var clarity = values(CLARITY_KEYS, grantedKeys('clarity'));
                window.clarity('consentv2', clarity);
                /* Clarity names consent false as withdrawal: only on the step from granted to denied. */
                if (clarityGranted && clarity.analytics_Storage === 'denied') {
                    window.clarity('consent', false);
                }
                clarityGranted = clarity.analytics_Storage === 'granted';
            }
        } catch (e) {}
    };
})('{{CONSENT_MODE_SIGNAL_MAP}}')
