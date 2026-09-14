<?php

namespace SoftminalB2B\Framework\Events;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A lightweight event dispatcher layered on top of WordPress hooks.
 *
 * listen()/dispatch() keep an internal listener registry AND bridge to
 * do_action() so other plugins can observe events too. Listeners may return
 * false to halt propagation (dispatch() then returns false).
 *
 * PHP 7.4 compatible.
 */
class EventDispatcher
{
    private static ?EventDispatcher $instance = null;

    /** @var array<string, array<int, array<int, callable>>> priority => listeners */
    private array $listeners = [];

    public static function getInstance(): EventDispatcher
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Register a listener. Lower $priority runs earlier.
     */
    public function listen(string $event, callable $listener, int $priority = 10): void
    {
        $this->listeners[$event][$priority][] = $listener;
    }

    public function hasListeners(string $event): bool
    {
        return !empty($this->listeners[$event]);
    }

    public function forget(string $event): void
    {
        unset($this->listeners[$event]);
    }

    /**
     * Dispatch an event to its listeners (in priority order) and to WP hooks.
     *
     * @param mixed $payload
     * @return mixed The (possibly mutated) payload, or false if a listener halted.
     */
    public function dispatch(string $event, $payload = null)
    {
        if (!empty($this->listeners[$event])) {
            $priorities = $this->listeners[$event];
            ksort($priorities);

            foreach ($priorities as $group) {
                foreach ($group as $listener) {
                    try {
                        $result = $listener($payload, $event);
                    } catch (\Throwable $e) {
                        // A misbehaving listener must not break the dispatch loop.
                        do_action('smb2b_event_listener_error', $e, $event);
                        continue;
                    }

                    if ($result === false) {
                        return false;
                    }
                    if ($result !== null) {
                        $payload = $result;
                    }
                }
            }
        }

        /**
         * Bridge to the WordPress hook system for external integrations.
         */
        do_action('smb2b_event', $event, $payload);
        do_action('smb2b_event.' . $event, $payload);

        return $payload;
    }

    /**
     * Dispatch only if there is at least one listener (internal or via WP hook
     * cannot be known, so this checks the internal registry only).
     */
    public function dispatchIfListening(string $event, $payload = null)
    {
        return $this->hasListeners($event) ? $this->dispatch($event, $payload) : $payload;
    }

    public function flush(): void
    {
        $this->listeners = [];
    }
}
