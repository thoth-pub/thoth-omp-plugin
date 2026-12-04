<?php

return [
    'prefix' => 'ThothOmp\\Vendor',
    'exclude-namespaces' => ['ThothApi', 'Biblys', 'Symfony\Polyfill\Php80'],
    // Keep PHP 8 built-in function polyfills available globally on PHP 7.4.
    'exclude-files' => [dirname(__DIR__, 2) . '/vendor/symfony/polyfill-php80/bootstrap.php'],
    'expose-global-classes' => false,
    'expose-global-functions' => false,
    'expose-global-constants' => false,
];
