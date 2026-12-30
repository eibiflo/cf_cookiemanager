<?php

return [
    'frontend' => [
        'codingfreaks/cf-cookiemanager/gdprhook' => [
            'target' => \CodingFreaks\CfCookiemanager\Middleware\ModifyHtmlContent::class,
            // Inside staticfilecache/generate (lochmueller/staticfilecache), so the static file
            // stores the HTML with every service held back, not the page as rendered. A name of a
            // middleware that is not installed is ignored by the ordering.
            'after' => [
                'typo3/cms-frontend/content-length-headers',
                'staticfilecache/generate',
            ],
        ],
    ]
];
