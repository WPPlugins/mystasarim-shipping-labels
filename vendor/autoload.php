<?php
defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = 'WCYurtici\\Vendor\\Picqer\\Barcode\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = __DIR__.'/picqer/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) require_once $file;
});
