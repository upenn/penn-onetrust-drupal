<?php

/**
 * @file
 * Standalone bootstrap so the pure-PHP engine tests run without a Drupal
 * installation (the engine classes themselves have no Drupal dependencies).
 */

/**
 * Registers PSR-4 autoloading for the module source and tests.
 */
$root = dirname(__DIR__);

if (is_file($root . '/vendor/autoload.php')) {
  require $root . '/vendor/autoload.php';
}

spl_autoload_register(static function (string $class) use ($root) {
  $map = [
    'Drupal\\penn_onetrust\\' => $root . '/src/',
    'Drupal\\Tests\\penn_onetrust\\' => $root . '/tests/src/',
  ];
  foreach ($map as $prefix => $dir) {
    if (str_starts_with($class, $prefix)) {
      $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
      $file = $dir . $relative . '.php';
      if (is_file($file)) {
        require_once $file;
      }
      return;
    }
  }
});
