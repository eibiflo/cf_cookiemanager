/*
 * Consent Mode v2 default, first part of the script before the choice.
 *
 * Filled by ConsentModeService::buildDefaultScript(). Port of consent-default.js of the
 * CodingFreaks platform. Sends no request. Reads the stored choice the way the banner does
 * (consent.js, run() and _getCookie()), so a returning visitor's Google, UET and Clarity tags
 * start with the granted state instead of a blanket denied.
 */
(function (cm) {
    var GOOGLE_KEYS = ['ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage'];
    var UET_KEYS = ['ad_storage'];
    var CLARITY_KEYS = ['ad_Storage', 'analytics_Storage'];

    /*
     * The accepted service identifiers of a valid stored choice, or null. Valid like in
     * consent.js run(): consent_uuid, consent_date and last_consent_update set, and a stored
     * revision equal to the configured one. The value is raw JSON, or URI encoded when
     * use_rfc_cookie is on.
     */
    function storedServices() {
        try {
            var found = document.cookie.match('(^|;)\\s*' + cm.cookieName + '\\s*=\\s*([^;]+)');
            if (!found) {
                return null;
            }

            var raw = found.pop();
            var value;
            try {
                value = JSON.parse(raw);
            } catch (e) {
                value = JSON.parse(decodeURIComponent(raw));
            }

            if (!value || typeof value !== 'object') {
                return null;
            }

            var validRevision = typeof value.revision === 'undefined' || value.revision === cm.revision;
            if (!value.consent_uuid || !value.consent_date || !value.last_consent_update || !validRevision) {
                return null;
            }

            return Object.prototype.toString.call(value.categories) === '[object Array]' ? value.categories : null;
        } catch (e) {
            return null;
        }
    }

    /* The keys one vendor grants: the union over every accepted service in the signal map. */
    function grantedKeys(vendor, services) {
        var granted = [];
        if (!services) {
            return granted;
        }

        for (var i = 0; i < services.length; i++) {
            var entry = Object.prototype.hasOwnProperty.call(cm.signalMap, services[i]) ? cm.signalMap[services[i]] : null;
            var keys = entry && entry[vendor];
            if (!keys) {
                continue;
            }
            for (var j = 0; j < keys.length; j++) {
                if (granted.indexOf(keys[j]) === -1) {
                    granted.push(keys[j]);
                }
            }
        }

        return granted;
    }

    /* granted or denied for every key of the vendor's full list. */
    function values(keys, granted) {
        var result = {};
        for (var i = 0; i < keys.length; i++) {
            result[keys[i]] = granted.indexOf(keys[i]) > -1 ? 'granted' : 'denied';
        }
        return result;
    }

    var services = storedServices();

    try {
        var google = values(GOOGLE_KEYS, grantedKeys('google', services));
        google.wait_for_update = cm.waitForUpdate;
        window.dataLayer = window.dataLayer || [];
        window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
        window.gtag('consent', 'default', google);
    } catch (e) {}

    try {
        window.uetq = window.uetq || [];
        window.uetq.push('consent', 'default', values(UET_KEYS, grantedKeys('uet', services)));
    } catch (e) {}

    try {
        window.clarity = window.clarity || function () {
            (window.clarity.q = window.clarity.q || []).push(arguments);
        };
        window.clarity('consentv2', values(CLARITY_KEYS, grantedKeys('clarity', services)));
    } catch (e) {}
})('{{CONSENT_MODE_CONFIG}}');
