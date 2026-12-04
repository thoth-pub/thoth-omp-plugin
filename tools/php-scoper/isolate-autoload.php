<?php

// Composer otherwise uses the same global file guard for both copies of a dependency.
$path = dirname(__DIR__, 2) . '/vendor-scoped/vendor/composer/autoload_real.php';
$autoload = file_get_contents($path);
if ($autoload === false) {
    throw new RuntimeException('Could not read the generated Thoth autoloader');
}

$autoload = str_replace(
    "\$GLOBALS['__composer_autoload_files']",
    "\$GLOBALS['__thoth_omp_autoload_files']",
    $autoload,
    $replacements
);
if ($replacements === 0 || file_put_contents($path, $autoload) === false) {
    throw new RuntimeException('Could not isolate the Composer file autoload guard');
}
