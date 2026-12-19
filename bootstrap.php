<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'UniScript\\PosSdk\\' => __DIR__.'/src/Sdk/',
        'UniScript\\Integration\\' => __DIR__.'/src/',
    ];
    foreach ($prefixes as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $path = $directory.$relative.'.php';
            if (is_file($path)) {
                require $path;
            }

            return;
        }
    }
});
