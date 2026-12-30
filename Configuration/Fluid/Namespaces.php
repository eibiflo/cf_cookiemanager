<?php

/**
 * The global Fluid namespace cf (TYPO3 14.1 and later), so a template can use
 * <cf:contentBlock service="..."> without a namespace declaration. TYPO3 13.4 and 14.0 register
 * it in ext_localconf.php.
 */
return [
    'cf' => ['CodingFreaks\\CfCookiemanager\\ViewHelpers'],
];
