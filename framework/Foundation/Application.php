<?php

namespace SoftminalB2B\Framework\Foundation;

use SoftminalB2B\Framework\Support\Container;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The plugin application container. A thin Container subclass that also holds
 * the boot lifecycle and version, and self-registers as the shared instance so
 * `smb2b_app()` and Application::getInstance() resolve the same object.
 *
 * PHP 7.4 compatible.
 */
class Application extends Container
{
    /**
     * The framework release this copy was generated from. Bumped on every
     * framework release. It is NOT rewritten by the prefixer, so any plugin can
     * report the framework it bundles via `Application::FRAMEWORK_VERSION` or
     * `->frameworkVersion()`.
     */
    public const FRAMEWORK_VERSION = '2.0.0';

    /** Own instance slot, kept separate from a bare Container::getInstance(). */
    protected static ?Container $instance = null;

    private bool $booted = false;

    /** @var array<int, callable> */
    private array $bootCallbacks = [];

    /**
     * The host plugin's version (its {PREFIX}__VERSION constant).
     */
    public function version(): string
    {
        return defined('SMB2B__VERSION') ? SMB2B__VERSION : '0.0.0';
    }

    /**
     * The bundled framework's version.
     */
    public function frameworkVersion(): string
    {
        return self::FRAMEWORK_VERSION;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * Queue a callback to run at boot (or immediately if already booted).
     */
    public function booting(callable $callback): void
    {
        if ($this->booted) {
            $callback($this);
            return;
        }
        $this->bootCallbacks[] = $callback;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        foreach ($this->bootCallbacks as $callback) {
            $callback($this);
        }

        do_action('smb2b_app_booted', $this);
    }
}
