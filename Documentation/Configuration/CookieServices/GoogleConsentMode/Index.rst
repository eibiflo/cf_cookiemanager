.. _google-consent-mode:

======================
Google Consent Mode v2
======================

The extension can send the Consent Mode signals itself (Basic mode, no platform account needed).

#. Switch on :guilabel:`Google Consent Mode v2` in the site settings
   (``plugin.tx_cfcookiemanager_cookiefrontend.frontend.consent_mode_enabled``) and clear the caches.
#. Remove the service "Google Consent Mode Defaults", the "Google Consent Mode" helper services
   and every ``window.gtag('consent', ...)`` call in the opt-in and opt-out code of your services.
   Otherwise Google gets two defaults and updates that contradict each other. These services
   come from the :ref:`legacy setup <google-consent-mode-legacy>`.

What the extension then does:

- Before the choice, ``ad_storage``, ``ad_user_data``, ``ad_personalization`` and
  ``analytics_storage`` are ``denied`` (``wait_for_update``: 500 ms). A returning visitor gets
  their stored choice right away.
- After the choice, and on every later page view, it sends ``consent update`` once, before
  the scripts in your page HTML (``type="text/plain"`` with ``data-service``) and the opt-in
  code of the services run. Microsoft UET (``ad_storage``) and Microsoft Clarity
  (``consentv2``) get the same choice.
- It loads nothing. Each service still loads its script only after consent.

Which service grants which signal:

.. list-table::
   :header-rows: 1
   :widths: 40 60

   * - Service (identifier)
     - Grants
   * - Google Analytics (``googleanalytics``), Microsoft Clarity (``clarity``)
     - ``analytics_storage``
   * - Google Ads (``googleads``), Google Marketing Platform (``doubleclick``),
       Google AdSense (``googleadsense``), Microsoft Advertising (``microsoftadvertising``)
     - ``ad_storage``, ``ad_user_data``, ``ad_personalization``
   * - Google Tag Manager (``googletagmanager``)
     - In the category with the identifier ``analytics`` ``analytics_storage``, in the category
       ``advertising`` the three ad signals, in any other category nothing

Each row grants the matching keys of Microsoft UET (``ad_storage``) and Clarity
(``analytics_Storage``, ``ad_Storage``) as well.

.. note::

   Only services with one of these identifiers from the CodingFreaks catalogue send a signal. A
   service you created yourself sends none, and neither does another tool such as Matomo, even in
   the Analytics category. A service in the Required category or a read-only service sends none
   either.

For Advanced Mode, services of your own or the signals ``functionality_storage``,
``personalization_storage`` and ``security_storage``, leave the switch off and set it up by
hand: :ref:`google-consent-mode-legacy`.


Testing Consent Mode
====================

Open your site in Google Tag Assistant (https://tagassistant.google.com/) and check the
Consent tab: before the choice the four signals are ``denied``, after the choice the update
shows the granted ones.


Hope this helps you get started with Google Consent Mode V2 in the CodingFreaks cookie manager! If you have any questions or need further assistance, feel free to ask or join our community Slack channel in the Typo3 Ecosystem.

Links
=====
- Google Consent Mode V2 Documentation: https://developers.google.com/tag-platform/devguides/consent
- Google Tag Manager Admin Page: https://tagmanager.google.com/
- CodingFreaks TYPO3 Slack Channel: https://typo3.slack.com/archives/C04NB2ZP30U
- Google Consent Mode V2 YouTube Tutorial: https://www.youtube.com/watch?v=MqAEbshMv84
