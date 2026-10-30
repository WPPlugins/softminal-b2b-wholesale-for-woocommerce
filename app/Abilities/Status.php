<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Everything Settings → AI Connect shows (Decision 39): one state for the
 * status line, the client setup, the tools, and who has used it.
 */
class Status
{
    public const STATE_UNAVAILABLE     = 'unavailable';
    public const STATE_OFF             = 'off';
    public const STATE_ADAPTER_MISSING = 'adapter_missing';
    public const STATE_READY           = 'ready';
    public const STATE_CONNECTED       = 'connected';

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        $available = function_exists('wp_register_ability');
        $adapter   = self::adapter();
        $usage     = self::usage();

        // A plain `wp` command is a person at a terminal, not an assistant:
        // only MCP and REST callers count as a connection.
        $connected = (bool) array_filter($usage, static fn ($u) => $u['active'] && $u['channel'] !== Caller::CHANNEL_CLI);

        if (!$available) {
            $state = self::STATE_UNAVAILABLE;
        } elseif (!Gate::enabled()) {
            $state = self::STATE_OFF;
        } elseif (!$adapter['active']) {
            $state = self::STATE_ADAPTER_MISSING;
        } else {
            $state = $connected ? self::STATE_CONNECTED : self::STATE_READY;
        }

        $user  = wp_get_current_user();
        $agent = Connect::agent();

        $switches = [];
        foreach (array_keys(Gate::SWITCHES) as $setting) {
            $switches[$setting] = [
                'value'  => \SoftminalB2B\Services\Settings::get($setting) === 'yes',
                'forced' => Gate::isForced($setting),
            ];
        }

        return [
            'state'          => $state,
            'available'      => $available,
            'wp_version'     => get_bloginfo('version'),
            'enabled'        => Gate::enabled(),
            'enabled_forced' => Gate::enabledIsForced(),
            'pii'            => Gate::piiEnabled(),
            'writes'         => Gate::writesEnabled(),
            'destructive'    => Gate::destructiveEnabled(),
            'switches'       => $switches,
            'retention_days' => Audit::retentionDays(),
            'can'            => Connect::abilities(),
            'agent'          => $agent ? [
                'id'         => (int) $agent->ID,
                'login'      => $agent->user_login,
                'woo_access' => Connect::hasWooAccess(),
            ] : null,
            'connections'    => Connect::connections(),
            'adapter'        => $adapter,
            'server_url'     => rest_url(Registry::SERVER_NAMESPACE . '/' . Registry::SERVER_ROUTE),
            'https'          => is_ssl(),
            'app_passwords'  => function_exists('wp_is_application_passwords_available') && wp_is_application_passwords_available(),
            'setup'          => [
                'wp_path'     => untrailingslashit(ABSPATH),
                'login'       => $user ? (string) $user->user_login : '',
                'server_id'   => Registry::SERVER_ID,
                'profile_url' => admin_url('profile.php#application-passwords-section'),
            ],
            'tools'          => array_map(static fn (Ability $ability) => [
                'name'        => str_replace('/', '-', $ability->fullName()),
                'label'       => $ability->label(),
                'description' => $ability->description(),
                'kind'        => self::kind($ability),
            ], $available ? Registry::abilities() : []),
            'usage'          => $usage,
        ];
    }

    /** read, write, destructive, or prompt (a guided task). */
    public static function kind(Ability $ability): string
    {
        if ($ability instanceof PromptAbility) {
            return 'prompt';
        }

        if ($ability instanceof WriteAbility) {
            return $ability->isDestructive() ? 'destructive' : 'write';
        }

        return 'read';
    }

    /**
     * A site-clock MySQL datetime (current_time('mysql')) as ISO 8601 with
     * its offset, so the browser shows it right whatever its own timezone.
     */
    public static function iso(?string $siteTime): string
    {
        if (!$siteTime) {
            return '';
        }

        try {
            return (new \DateTimeImmutable($siteTime, wp_timezone()))->format(DATE_ATOM);
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * @return array{installed: bool, active: bool, install_url: string, activate_url: string}
     */
    private static function adapter(): array
    {
        $installed = file_exists(WP_PLUGIN_DIR . '/' . Connect::ADAPTER_PLUGIN);
        $canInstall = current_user_can('install_plugins');
        $canActivate = current_user_can('activate_plugins');

        return [
            'installed'    => $installed,
            'active'       => Connect::adapterActive(),
            'install_url'  => $canInstall ? admin_url('plugin-install.php?s=mcp-adapter&tab=search&type=term') : '',
            'activate_url' => $installed && $canActivate
                ? wp_nonce_url(admin_url('plugins.php?action=activate&plugin=' . rawurlencode(Connect::ADAPTER_PLUGIN)), 'activate-plugin_' . Connect::ADAPTER_PLUGIN)
                : '',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function usage(): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - Usage::ACTIVE_DAYS * DAY_IN_SECONDS);
        $today  = substr(current_time('mysql'), 0, 10);
        $rows   = [];

        foreach (Usage::all() as $entry) {
            $user = !empty($entry['user_id']) ? get_userdata((int) $entry['user_id']) : null;

            $rows[] = [
                'user'            => $user ? (string) $user->display_name : __('Unknown user', 'softminal-b2b-wholesale-for-woocommerce'),
                'is_agent'        => $user ? in_array(Access::ROLE, (array) $user->roles, true) : false,
                'connection_name' => (string) ($entry['connection_name'] ?? ''),
                'channel'         => (string) ($entry['channel'] ?? ''),
                'last_used'       => self::iso($entry['last_used'] ?? null),
                'last_ability'    => (string) ($entry['last_ability'] ?? ''),
                'calls_today'     => ($entry['day'] ?? '') === $today ? (int) ($entry['calls_today'] ?? 0) : 0,
                'active'          => (string) ($entry['last_used'] ?? '') >= $cutoff,
            ];
        }

        return $rows;
    }
}
