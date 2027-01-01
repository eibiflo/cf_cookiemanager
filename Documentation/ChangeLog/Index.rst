.. _changelog:

==========
Change log
==========


Version 2.3.0 - Content blocker and Google Consent Mode v2
----------------------------------------------------------

[FEATURE] Content blocker, site setting ``content_blocker_enabled``: on for new installations, off after an update. When on, blocked iframes keep their place and get a new placeholder (service name, notice, withdrawal hint, "Load", "Details"), forms with a captcha and markup with ``data-cf-block`` or ``<cf:contentBlock>`` wait for consent, optionally visible with ``data-cf-blocked-class``. See :ref:`iframe-placeholder` and :ref:`content-blocks`

[FEATURE] Google Consent Mode v2 (Basic) built in, site setting ``consent_mode_enabled``, off by default. See :doc:`/Configuration/CookieServices/GoogleConsentMode/Index`

[FEATURE] Services can carry code that runs before the visitor's choice (:guilabel:`Code before consent`), for placeholders such as ``grecaptcha.ready()``

[FEATURE] PSR-14 event ``ClassifyFormEvent``: name the service a form waits for

[FEATURE] "Load" in a placeholder is consent for this one service, stored like a choice in the banner, also in the previous placeholder

[FEATURE] Consent tracking also records changed choices and "Load" in a placeholder, with the accepted services

[FEATURE] Setup wizard: the account step shows both ways side by side, with and without an account

[FEATURE] Event ``cc:onChange`` on ``window`` when a visitor changes a choice, see :doc:`/Developer/JavascriptAPI/Index`

[FEATURE] A form kept visible with ``data-cf-blocked-class`` is not sent before consent

[FEATURE] Cookies have an optional, translatable text such as "until logout" that the banner shows instead of the calculated lifetime. See :ref:`cookie-lifetime`

[FEATURE] The cookie details in the banner name entries in Local Storage and Session Storage, with "Until deleted" and "Until the tab is closed" as their lifetime. New field :guilabel:`Stored as`, filled in by the presets. See :ref:`cookie-lifetime`

[TASK] EXT:dashboard is optional: without it the extension works, only the two widgets are missing #91

[BUGFIX] The provider of a service matches whole host names: ``x.com`` no longer blocks ``box.com``, and an empty entry no longer blocks every address. If several services match, the most precise entry wins

[BUGFIX] An error in the opt-in or opt-out code of one service no longer stops the services after it, the browser console names the service

[BUGFIX] The update check no longer writes the text "null" into empty fields of new services and cookies. Entries that already have it are offered as an update

[BUGFIX] The banner shows the lifetime of a cookie as readable text ("30 minutes", "6 months", "Session") instead of a bare number, and preset cookies have a lifetime at all. An unknown lifetime reads "Not specified" #90

[BUGFIX] Only HTML responses are rewritten, JSON and XML stay as they are

[BUGFIX] With EXT:staticfilecache the static file holds the page with the services blocked

[BUGFIX] A script's own ``data-service`` of a known service is kept

[BUGFIX] A service script that fails to load no longer stops the scripts after it, ``type="module"`` keeps its type

[BUGFIX] The configuration file in ``typo3temp/assets`` is replaced in one step and keeps its size when only page addresses in it change. Before, a visitor could get an empty or cut file, and Apache could crash on it

Update from 2.2
~~~~~~~~~~~~~~~

#. Composer: if you use the Dashboard, run ``composer require typo3/cms-dashboard`` unless your project already requires it
#. :guilabel:`Analyze Database Structure`: new fields for services, cookies, frontend settings and tracking
#. Run the update check to get the new placeholder texts and the code before consent
#. In the update check, click :guilabel:`Fill in all lifetimes`: preset cookies get the lifetime and the storage type that were missing up to 2.2. Until then the banner shows "Not specified"
#. Clear all caches, with EXT:staticfilecache also the static files

No migration is needed. Content blocker and Consent Mode stay off, the iframe placeholder looks as before. Changed without a switch:

* "Load" in a placeholder is consent for the service: without an earlier choice it is the visitor's first choice and closes the banner, every frame of the service on the page loads, its opt-in code runs, and it stays on the next page view.
* A service with :guilabel:`Code before consent` (after the update check, for example reCAPTCHA) adds a small script file to every page.
* With ``tracking_enabled`` the tracking table gets more rows.

Before you switch on Consent Mode, remove your own consent mode services. Before you switch on the content blocker, check your CSS for ``div[data-service]``: the new placeholder is styled through ``.cf-ph``.

Version 2.2.0 - Platform connection, setup wizard and documentation
-------------------------------------------------------------------

[FEATURE] Optional "Cookie-Banner by CodingFreaks" notice in the banner footer, off with plugin.tx_cfcookiemanager_cookiefrontend.frontend.show_branding = 0. See :ref:`branding`

[FEATURE] Setup wizard: option "Block scripts and iframes that are not assigned to a service" (``script_blocking``, off by default)

[FEATURE] Setup wizard: credentials already stored in the site settings are checked, not asked for again

[FEATURE] Notice in the Cookie Settings module when the Bootstrap Package cookie consent is enabled

[TASK] Backend module, frontend and TCA labels are translatable, translations via Crowdin, thanks to @andyhirsch #87

[TASK] Default platform endpoint is https://app.coding-freaks.com/api/

[TASK] Settings relabelled to "Project ID (API key)", "API secret" and "Platform endpoint". Key and secret default to empty

[TASK] Settings written by the extension keep ``%env(...)%`` placeholders

[TASK] Connection check shows version errors and warnings of the platform

[TASK] Report button opens the scan report on the platform

[TASK] Requirements: PHP 8.2, TYPO3 13.4.21 or TYPO3 14

[BUGFIX] Typos, grammar and brand spelling in the labels, thanks to @andyhirsch #88

[BUGFIX] Configuration is no longer shared with the platform without credentials

[BUGFIX] Path and git installations report the version from ext_emconf.php

[BUGFIX] Dataset update check: "Update" and "Insert" work again, flag fields are stored as 0 or 1, no false differences, no crash in the diff view

[BUGFIX] Scan import links services and cookies in every language of the site

[BUGFIX] Cookie Services tab: page 2 threw an exception

[BUGFIX] Setup wizard: browsers no longer autofill the backend login into key and secret

[BUGFIX] Guided tours keep their texts and no longer leave the module unscrollable

[BUGFIX] Thumbnail proxy refuses unusable URLs with 422 and limits the size

[TASK] Documentation: all site settings, data and network requests, working with or without the platform, Known Problems


Version 2.0.4 - Bugfixes and Stabilization
----------------------------

[BUGFIX] TYPO3 v14: Exception when opening CookieManager BE module #86
[BUGFIX] Remove request parameter from doHook method Thanks to @wegewerk-mdt fixing CLI Context. #85


Version 2.0.3 - SiteSettings compatibility
----------------------------

[BUGFIX] Detect cf-cookiemanager site set configurations #80

Version 2.0.2 - Features and PHP 8.5 Support
----------------------------


[TASK] Migrate RenderUtility from StandaloneView to ViewFactoryInterface

Resolved known problem for TYPO3 14: `[BUGFIX] Remove inherited pageContext from TableListViewHelper <https://review.typo3.org/c/Packages/TYPO3.CMS/+/92738>`__ - Fixes empty output in custom backend modules caused by inherited language filtering from the Page Module.

[TASK] Fix PHPStan Linting errors

[TASK] Enable Thumbnail API-Logging and API-Auth avoiding abuse. (This sends metadata and api configuration to the external endpoint to verify your installation in future)

[BUGFIX] Check for cf_cookiemanager site set instead of any site set in ExtensionConfigurationService thanks to @nlehmkuhl

[FEATURE] add option to disable autorun on legal pages thanks to @nlehmkuhl

[TASK] Update ConsentMode V2 Documentation #77

[TASK] Backend Descriptions for Backend fields and better l10n Handling with allowLanguageSynchronization

[TASK] PHP 8.5 Support #76

[TASK] Added Partial for Extension Conifg SVGs

[TASK] Added a empty html response if extension is disabled in site settings to avoid rendering the empty div tag in the Fluid Layout


Version 2.0.1 - Dependency Updates
----------------------------

[TASK] Updated em_conf.php to require TYPO3 v13.4.0 or higher

Version 2.0.0 - TYPO3 v13 & v14 Support with Accessibility Improvements (Not Backwards Compatible with legacy API)
-----------------------------------------------------------------------

This major release brings full TYPO3 v14 support along with accessibility fixes and API Changes.

**Breaking Changes:**

[!!!][TASK] Removed redundant ``role="checkbox"`` from native checkbox inputs in settings modal template.
Users with customized templates that rely on this attribute need to update their templates. See `Issue #71 <https://github.com/eibiflo/cf_cookiemanager/issues/71>`__

[!!!][TASK] NEW API and Scan Results Structure:
The API response structure for the Cookie Scanner has been updated. Users integrating directly with the API need to adjust their implementations.
The new Scan includes detailed service info and Metadata about cookie information in a nested format. See `API Documentation <https://coding-freaks.com/documentation-hub>`__
Dual Scan mode is introduced to support both "before" and "after" consent scenarios.

**Accessibility Fixes (a11y):**
[BUGFIX] Add missing ID to accordion panel - The id was only added to the button but not to the controlled div, thanks to @nlehmkuhl

[BUGFIX] Add missing ``aria-level`` attribute for proper heading hierarchy in assistive technologies, thanks to @nlehmkuhl

[BUGFIX] Remove redundant role attribute from checkbox inputs for W3C validator compliance, thanks to @nlehmkuhl

**TYPO3 v14 Compatibility and Features:**

[TASK] Make cookie_name configurable per SiteSet #75

[TASK] Fix Documentation includes and links

[TASK] Removed PHP Unit 12 Notices in Tests

[TASK] Refactoring Data Handling and AutoConfiguration and UI States

[TASK] Adopt Style to T3 Standard

[TASK] Backend Namespaces for Fluid Templates

[TASK] Modernize Testing Scripts bases on T3 Kickstarter Examples

[TASK] Core Tests for TYPO3 14

[TASK] Removed Deprecation #106972 searchFields

[TASK] Removed Deprecation for renderType t3editor to codeEditor

[TASK] Removed Deprecation for PHPUnit 12

[TASK] RenderUtility - Respect Pid for Multi-Site Usage

[TASK] Update-Wizard for Liste-Type Migration

[TASK] Update InstallController to new SiteChanges Logic

[TASK] Move Extension Config to Site-Level to fully Support Site-Sets

[TASK] Respect SiteSet Config and Typoscript Defaults for new cookie_domain Value #68

Version 1.8.3 - Added Dynamic cookie_domain
------------

[TASK] Added dynamic cookie_domain value in Constants and SiteSet Configuration to ensure that the cookie is set for the correct domain, even if the domain changes (e.g. in multi-site setups  www.domain.tld and app.domain.tld).


Version 1.8.2 - URL-Fragments in Thumbnail Generation and Storage UID for Install Controller
------------

[TASK] Added URL-fragments to the Thumbnail Generation to ensure that the correct URL is used for the thumbnail generation, even if the URL contains fragments.

[TASK] Added Storage UID for Install Controller to ensure that the correct storage is used for the new installation process #66.


Version 1.8.1 - Resolved Runtime Deprecation
------------

[TASK] Resolved PHP Runtime Deprecation Creation of dynamic property


Version 1.8.0 - Data Administration
------------

This release introduces Data Administration to the TYPO3 Cookie-backend, enabling full integration of the `Cookie Database <https://coding-freaks.com/cookie-database>`_ to check your local datasets for changes/updates.

[TASK] Added a Thumbnail Cache clear option to Cookie-Administration interface

[TASK] Added Update Wizard for Frontend-Datasets

[TASK] Implemented Ignore Update function for Cookies,Services,Categories and Frontends

[TASK] Added new installation logic API and Offline Support

[TASK] Added API Endpoint Error for Updates

[TASK] Admin Tab only and No Updates Feedback

[TASK] Implemented a InsertService for new Datasets

[TASK] Implemented a ComparisonService and a base route for Insert Logic

[TASK] Implemented a base logic for Database Upgrades and Review process for API and Local changes to keep Database Up-To-Date

[TASK] Respect Storage UID from Frontend Controller in addExternalServiceScripts

[BUGFIX] Check for external scripts as an ObjectStorage() thanks to @MarkusEhrlich

Version 1.7.4 - Bugfixes and Stablization
------------

[BUGFIX] Invalid HTML in Consent-Settings Button #59

[TASK] Check for unknown API Errors in ScanRepository

[BUGFIX] Impress and Data Policy Link colors in Default Theme set to Primary color

[BUGFIX] Remove default value constraints from TEXT fields for MySQL 8.0 compatibility

[BUGFIX] Fixed an issue where starting the configuration for a second pagetree caused an exception due to duplicate mm-table entries for translations from the first pagetree being generated again

[BUGFIX] Table has no field sorting, sort by name #58, thanks to @nlehmkuhl

[BUGFIX] Added missing label for toggle in consent.js to improve accessibility #56, thanks to @nlehmkuhl

[BUGFIX] Prevent duplication of untranslated cookie services


Version 1.7.3 - Features and Stablization
------------

[TASK] Possibility to set cookie service accepted by default #55

[TASK] Mixed type issue #52

[TASK] Removed Dark-Pattern from defaulttheme (Primary,Secondary buttons - same color) thanks to @nlehmkuhl

[BUGFIX] Keyboard improvements for cookie details #50 thanks to @nlehmkuhl (a11y)

[TASK] Added a Documentation for Google Consent Mode integration

[TASK] Remove aria-hidden on Consent Modal Category and Service to make button clickable in iOS VoiceOver mode (a11y)


Version 1.7.2 - Bugfixes and Stablization
________________

[TASK] Support Typo3 Site sets

[TASK] Backend Module and Tours - Darkmode Support

[TASK] TCA Migrations to new standards

[TASK] Resolved Deprecation: #96107 #99586, and #97866

[BUGFIX] Creation of dynamic property $foundProvider is deprecated in Scans #45

[BUGFIX] PHP Warning: Undefined array key "path" CookieFrontendController

[BUGFIX] Add missing link viewhelper thanks to @andyhirsch


Version 1.7.1 - Stablization for Typo3 13
________________

[BUGFIX] Removed Wildcard selector from iframemanager styles #42

[TASK] Migrated MultipleSideBySlide Select Element to new standards

[TASK] Update Functional Wizard-test to init ConfigurationManagerInterface

[TASK] Completed Frontend-Tour todos

[TASK] Stablization for Typo3 13

[TASK] Parse request from controller to ThumbnailService to ensure proper initialization

[TASK] Reorder parameters to resolve deprecation warnings

[BUGFIX] Dead-end in the tutorial #34

[BUGFIX] Increase referrer column length to handle long URLs


Version 1.7.0 - Thumbnail API for Iframe Preview
________________

[TASK] Added Thumbnail API for Iframe Preview, if content is blocked (Uses external Endpoint) can be enabled in Extension Settings


Version 1.6.4 - Bugfixes and Task Updates
________________

[BUGFIX] HelperUtility unknown result warning

[BUGFIX] Typo and documentation URL

[TASK] Changed Tracking-URL embed implementation

[TASK] change default position for open frontend settings icon

Version 1.6.3 - Danish language files
________________

[TASK] Danish language files #35

[TASK] Implemented a SiteWrite for the Functional Testing for Typo3 v13

[TASK] Adding Danish Language to StaticData thanks to @Beltshassar

Version 1.6.2 - Bugfixes on the Iframemanager frontend rendering
________________

[TASK] Set target _blank by default import from API Issue #32

[BUGFIX] Fixed Problems with translations from iframemanager #30


Version 1.6.1 - Removed Debug console.log
________________

[TASK] Removed Debug statements from Frontend Rendering #31


Version 1.6.0 - Additional Frontend Settings
________________

[TASK] Moved some extension configuration settings to site constants

[TASK] Additional Frontend Settings force_consent/autorun_consent #27


Version 1.5.4 - Frontend Cookie Listing
________________

[TASK] Plugin to view a list with all Services and Cookies in the Frontend (GDPR Page #24 )


Version 1.5.3 - Permissions for Cookie Settings Module
________________

[BUGFIX] Backend Module access for Users and Renamed Middleware identifier

Version 1.5.2 - Features
________________

[TASk] Added an option to enable or disable JavaScript obfuscation in tracking code to avoid "eval" function. #23

[TASk] Refactored tour loading

Version 1.5.1 - Removed Dom Parser Dependencies
________________

[TASK] Removed Dom Parser Dependencies, now using Regex and str_replace to replace the GDPR-content.

[TASK] Multiple Languages per API English,German,Spanish,Italian,Portuguese,Polish,Dutch,French, fallback to english, if no free API KEY is used on a later state.



Version 1.5.0 - Typo3 v13 Support
________________

[TASK] Added Typo3 v13 Support

[TASK] Drop Typo3 v11 Support

[TASK] Drop PHP 7.x dependencies

[TASK] Added Composer Requirements for non-Composer installations in Resources/Private/PHP

[TASK] Support PHP 8.3

Version 1.4.4 - Experimental changes (Dynamic Page Content Replacement)
________________

Since we have issues with the DOM Parser, we have to change the parser to a new one, this solves some issues, but we have to test it in the next weeks, because it also changes the behavior of the Original (maybe invalid) DOM.
Experimental changes, ware made, so we don't have to use any DOM Parser by using Regex replacements, this is an solution to keep the Original DOM without any changes, but it's not the best solution, because we have to use Regex to find the right place to replace the content. This can also lead to issues.

[BUGFIX] Respect hidden flag in TCA, fixed issue #21

Version 1.4.3 - Parser Changes and Bugfixes
________________

[BUGFIX Fixed Issue #19 "updateScan" not in Repository

[TASK] Changed DOM Parser to Masterminds/html5-php - Reference to issue #18 #17 and pull request #16

Version 1.4.2 - Optimizations
________________

[TASK] Adjust default condition for displaying Cookie-Manager

[TASK] Added Language Labels for CookieSettingsBackendController

[TASK] Ensures the HTML content is saved as UTF-8.

Merge pull request from jakobwid/remove-html_entity_decode

Version 1.4.1 - Offline Dataset Installation
________________

[TASK] Added offline dataset installation handling when API is unreachable issue (#14)

[TASK] Added short overview of Extension settings in home tab

[BUGFIX] Missing Storages in BasicConfig

[BUGFIX] Adjusted layout, display Button-Text with long Text in Box

Version 1.4.0 - Backend Look & Feel
________________

Overworked the Backend UI for a standard look and feel.

New Donut chart for Consent Tracking, shows accept types

Added a JavaScript Obfuscator for the Tracking.js (Adblock Detection)

Simplified the Installation process.

Fixed Issue #8 Function always returns true

Fixed a bug in the Iframemanager, remove blocked iframes from the dom.

Version 1.3.5 - Bugfixes
________________

Fixed issue #12 - broken feature data-script-blocking-disabled

Fixed issue #13 - empty label rendered in the iframemanager

Version 1.3.4 - Added XSD schema validation
________________

Create default/fixed value nodes during XSD schema validation in RenderUtility


Version 1.3.3 - Bugfixes
________________

Fixed issue #10 - Middleware Hook brok XML from Sitemap.xml (resulted in invalid sitemap.xml)

Added missing tertiary button in default consent.js fallback.


Version 1.3.2 - CodeQuality changes
________________

Added Extension Development Section to Documentation

Added API Repository for API Communication

Frontend and Backend Test Beta with codeception

Fixed Issue #9

Moved Content Override to Middleware

Removed Deprecated contentoverride TCA

Added Cookie tests for Update Wizard (Multi Site Usage)


Version 1.3.1 - Small changes
________________

Removed div[data-service]::before, width and height are set RenderUtility

BUGFIX Unittest fix UNIQUE constraint failed


Version 1.3.0 - New Features
________________

Added impress and data-policy Link for consent modal in backend. (Database updated needed)

Bugfix Possible unknown array key "id" in BackendView

Cookie-Information: Added the cookie information in the Settings-Modal.

Script-Blocker: Added a Fluid-Template for the Script-Blocker.

Cookie-Translation: Added Cookie language overlays for each cookie on a site-root.


Version 1.2.2 - Template Management with Examples
________________

Add Templates and Template Management Documentation for extending the Layout.

Removed Deprecation: mb_convert_encoding() in PHP 8.2

Removed Deprecation: #96972

Removed Deprecation: #100053

Fixed Issue: #5

Fixed a bug in the Cookie API import, now Cookies are preconfigured for all rootpages in sites config.

Version 1.2.1 - Reworked Guided Tours
________________

Reworked the guided tours, removed the old dependencies and bugfixes.

Added Requirejs Module to manage Guided Tours.

Added matomo Service in preconfigured services, old installs need to update the service manually in the Upgrade Wizard.


Version 1.2.0 - Backend UI Improvements and Guided Tours beta
________________

Added beta guided tours to the cookiemanager backend module, to help you get started with the extension.

Improved the backend home UI, to make it more user friendly.

Fixed a bug in the "create new" viewhelper, that caused a wrong pid in new records.

Fixed a TODO in the CookieService selection, now its possible to filter tough the Cookie selection.

Fixed a bug in the Cookie API import, added the missing isRegex flag for regex cookie detection.


Version 1.1.6 - Bugfixes in Update Wizard
________________

Fixed a bug in the Update Wizard, that caused a wrong API import if the locale was not installed on the server.

Writing Functional Tests for: Update Wizard and RenderUtility

Improved Release workflow with Github Actions

Version 1.1.5 - Merge
________________

Merge RenderUtility PSR-14

Added Skip LIBXML_NOERROR to RenderUtility



Version 1.1.4 - Merge
________________

Merge RenderUtility


Version 1.1.3 - Features (PSR-14 Support)
________________

Added a new Event Dispatcher to Classify the Content if needed.

Marked @Hook $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['ext/cf-cookiemanager']['classifyContent'] as deprecated, will be removed in next major release.

Fixed bug through adding html check in RenderUtility

Version 1.1.2 - Version fix
________________

Fixed missing version in ext_emconf.php


Version 1.1.1 - Bugfix in RenderUtility
________________

Fixed a bug in RenderUtility, that caused a wrong encoding of UTF-8 characters in the renderer.


Version 1.1.0 - New API Cookie Scanner
________________

API V2 is now available, with a new Cookie Scanner, to scan your website with a better performance and a new detection algorithm.

Ngrok Support: Now its possible to use Ngrok to scan your local development environment with an Free account.

Feature to disable Automatic consent Optin on Scans.


Version 1.0.9 - Features and Bugfixes
________________

API authorization: To extend Scan limits on Request (Optional)

Extended Extension Settings, see in Extension Settings Dokumentation

Added a Script Blocker, to block scripts from third party services, if not found in Consent (Optional)


Version 1.0.8 - Beta Support for Typo3 v12
-------------

Take your website to the next level with our new support for Typo3 v12.

New feature: added a tertiary button to the consent modal.

Added a Button-role "Hide Button", now its possible to have a all behaviors, Settings Button, Accept All Button, Reject all Button and a Hide Button in the Consent Module.

Added an Backend Language Select for Home Tab to view the current configuration in languages


Version 1.0.7 - Fully Customizable Consent Buttons
-------------
Added a Button-role "Reject all", now its posible to have a Reject All Button, instand of a Settings Button.

Fixed issue with ignoring unknown categories in the backend filter.

Improved behavior: now keeping original iframe width and height if found.

Added script override to RenderUtility.

Improved backend management: reworked CookieSettingsBackendController, removing deprecations.

Improved extension configuration: added cookie-consent revision management.


Version 1.0.6 - Bugfixes
-------------
Added missing block description to the settings modal.

Added switch effect for category expand boxes.

Fixed issue with filter-categories that have no category suggestion.


Version 1.0.5 - Frontend Templates
-------------
New feature: added frontend templates to override the base HTML DOM.

Implemented better iframe management for cookie management.


Version 1.0.4 - Tree organization
-------------
New feature: added a select field for the variables to TCA identifier.

Added a counter for missing variables in the treelist/home view.


Version 1.0.3 - Smarter Backend Management
-------------

Get the most out of the localization with our improved UI list management.

Say goodbye to outdated designs and hello to a sleeker, more user-friendly interface.

Keep your scans organized and efficient with our new basic scan management feature.


Version 1.0.2 - Autoconfiguration Made Easy
-------------

Streamline the setup of your public website with our new Autoconfiguration feature.

Our external Python-based Chromium Scanner classifies services and cookies, and Provides all information per API.


Version 1.0.1 - Data import via Upgrade Wizard
-------------

Speak the language of your choice with our support for multiple languages.

Experience a seamless upgrade process with our new Cookie API.

Importing new data has never been easier with our streamlined Upgrade Wizard and our new Cookie API.


Version 1.0.0 - The Foundation of a Great Extension
-------------

Get started with our basic extension release, the foundation for future updates and improvements.
