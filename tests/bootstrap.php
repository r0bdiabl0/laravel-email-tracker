<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

/*
 * This worktree shares the main checkout's vendor directory through a symlink.
 * Composer's generated autoload uses the symlink target's real path, so it would
 * load that checkout's src. Prefer this worktree's own classes.
 */
spl_autoload_register(static function (string $class): void {
    $roots = [
        'R0bdiabl0\\EmailTracker\\Tests\\' => __DIR__.'/',
        'R0bdiabl0\\EmailTracker\\' => dirname(__DIR__).'/src/',
    ];

    foreach ($roots as $prefix => $directory) {
        if (! str_starts_with($class, $prefix)) {
            continue;
        }

        $path = $directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

        if (is_file($path)) {
            require $path;
        }

        return;
    }
}, true, true);
