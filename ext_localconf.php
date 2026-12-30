<?php
defined('TYPO3') || die();

use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
(static function() {
    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
        'CfCookiemanager',
        'Cookiefrontend',
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => 'list,track'
        ],
        // non-cacheable actions
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => 'track'
        ],
        \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
    );

    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
        'CfCookiemanager',
        'CookieList',
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => 'cookieList'
        ],
        // non-cacheable actions
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => ''
        ],
        \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
    );

    \TYPO3\CMS\Extbase\Utility\ExtensionUtility::configurePlugin(
        'CfCookiemanager',
        'IframeManagerThumbnail',
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => 'thumbnail'
        ],
        // non-cacheable actions
        [
            \CodingFreaks\CfCookiemanager\Controller\CookieFrontendController::class => ''
        ],
        \TYPO3\CMS\Extbase\Utility\ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT
    );

})();

// The global Fluid namespace cf (<cf:contentBlock>). TYPO3 14.1 and later read
// Configuration/Fluid/Namespaces.php and deprecate this array, 13.4 and 14.0 only know this.
if (version_compare(GeneralUtility::makeInstance(Typo3Version::class)->getVersion(), '14.1.0', '<')) {
    $GLOBALS['TYPO3_CONF_VARS']['SYS']['fluid']['namespaces']['cf'][] = 'CodingFreaks\\CfCookiemanager\\ViewHelpers';
}

/* Refactored MultipleSideBySide Element for Typo3 13 Style Standards */
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1287112284] = [
    'nodeName' => 'CfSelectMultipleSideBySide',
    'priority' => '70',
    'class' => \CodingFreaks\CfCookiemanager\Form\Element\CfSelectMultipleSideBySideElement13::class,
];

$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'][] = "cf_thumbnail";

// Register css for backend Modal of API-changes and API-Updates
$GLOBALS['TYPO3_CONF_VARS']['BE']['stylesheets']['cf_cookiemanager'] = 'EXT:cf_cookiemanager/Resources/Public/Backend/Css/BackendModal.css';

//Hook for the DataHandler - Submit Shared Cconfig
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['cf_cookiemanager'] = \CodingFreaks\CfCookiemanager\Hooks\DataHandlerHook::class;