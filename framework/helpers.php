<?php

use SoftminalB2B\Framework\Foundation\Application;

// This file is loaded by Composer's "files" autoload, i.e. by ANY process that
// requires vendor/autoload.php — including PHPUnit, PHPStan and CLI tools that
// run outside WordPress. Outside WordPress the helper is simply not defined;
// `return` (never `exit`) so those processes keep running.
if (!defined('ABSPATH')) {
    return;
}

if (!function_exists('smb2b_app')) {
    /**
     * Resolve the shared Application container, or make() an entry from it.
     *
     * @param string|null $abstract
     * @param array<string, mixed> $parameters
     * @return mixed The Application, or the resolved entry when $abstract given.
     */
    function smb2b_app(?string $abstract = null, array $parameters = [])
    {
        $app = Application::getInstance();
        if ($abstract === null) {
            return $app;
        }
        return $app->make($abstract, $parameters);
    }
}
