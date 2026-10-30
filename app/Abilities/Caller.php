<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who is calling an ability, over which channel, and through which
 * Application Password — the identity the audit log and the AI Connect
 * status line show.
 */
class Caller
{
    public const CHANNEL_MCP  = 'mcp';
    public const CHANNEL_REST = 'rest';
    public const CHANNEL_CLI  = 'cli';

    /** @var array{uuid: string, name: string}|null */
    private static ?array $connection = null;

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('application_password_did_authenticate', [self::class, 'rememberConnection'], 10, 2);
    }

    /**
     * Core fires this once it accepts an Application Password; the item is
     * the stored password record (uuid, name, …), never the secret itself.
     *
     * @param \WP_User             $user
     * @param array<string, mixed> $item
     */
    public static function rememberConnection($user, $item): void
    {
        if (is_array($item) && !empty($item['uuid'])) {
            self::$connection = [
                'uuid' => (string) $item['uuid'],
                'name' => (string) ($item['name'] ?? ''),
            ];
        }
    }

    /**
     * @return array{uuid: string, name: string}|null
     */
    public static function connection(): ?array
    {
        return self::$connection;
    }

    public static function channel(): string
    {
        if (defined('WP_CLI') && WP_CLI) {
            // `wp mcp-adapter serve` is an MCP client speaking over STDIO.
            $argv = isset($GLOBALS['argv']) && is_array($GLOBALS['argv']) ? $GLOBALS['argv'] : [];

            return in_array('mcp-adapter', $argv, true) ? self::CHANNEL_MCP : self::CHANNEL_CLI;
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';

        // Our server (/b2b-suite/mcp) or the adapter's default (/mcp/…); the
        // Abilities API's own /wp-abilities/ routes are plain REST.
        if (str_contains($uri, '/' . Registry::SERVER_NAMESPACE . '/' . Registry::SERVER_ROUTE) || str_contains($uri, '/mcp/')) {
            return self::CHANNEL_MCP;
        }

        return self::CHANNEL_REST;
    }
}
