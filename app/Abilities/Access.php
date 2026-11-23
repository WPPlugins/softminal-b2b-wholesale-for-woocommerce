<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who may call an ability: one capability, held by a least-privilege role
 * for the dedicated AI agent user (Decisions 8, 11) and granted implicitly
 * to everyone who can already manage WooCommerce.
 */
class Access
{
    public const CAP  = 'smb2b_use_abilities';
    public const ROLE = 'b2b_ai_agent';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('init', [self::class, 'ensureRole']);
        add_filter('user_has_cap', [self::class, 'grantToManagers'], 10, 1);
        add_filter('rest_pre_dispatch', [self::class, 'keepAgentOffPluginRoutes'], 10, 3);
    }

    /**
     * The agent reaches B2B Suite only through its abilities, which carry the
     * write/destructive switches, confirm tokens, rate limit and audit log.
     *
     * "Also allow WooCommerce access" gives the agent user the shop_manager
     * role for WooCommerce's own REST, and that role would also pass the
     * plugin's `can:manage_woocommerce` admin routes. So the plugin's own REST
     * namespace refuses the agent outright; WooCommerce's routes are not
     * touched.
     *
     * @param mixed            $result
     * @param \WP_REST_Server  $server
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public static function keepAgentOffPluginRoutes($result, $server, $request)
    {
        if ($result !== null || !$request instanceof \WP_REST_Request) {
            return $result;
        }

        if (!str_starts_with((string) $request->get_route(), '/smb2b/')) {
            return $result;
        }

        $user = wp_get_current_user();

        if (!$user->exists() || !in_array(self::ROLE, (array) $user->roles, true)) {
            return $result;
        }

        return new \WP_Error(
            'smb2b_agent_rest_forbidden',
            __('The AI agent account works through its abilities, not the B2B Suite admin API.', 'softminal-b2b-wholesale-for-woocommerce'),
            ['status' => 403]
        );
    }

    /**
     * Create the agent role if it is missing — on activation, and on any
     * existing install that updated without re-activating. get_role() reads
     * the in-memory role list, so the check costs nothing per request.
     */
    public static function ensureRole(): void
    {
        if (get_role(self::ROLE)) {
            return;
        }

        add_role(
            self::ROLE,
            __('B2B AI Agent', 'softminal-b2b-wholesale-for-woocommerce'),
            ['read' => true, self::CAP => true]
        );
    }

    public static function removeRole(): void
    {
        remove_role(self::ROLE);
    }

    /**
     * Anyone who can manage WooCommerce (administrators, shop managers) can
     * already do everything an ability does through the admin, so they hold
     * the ability cap too. A filter on user_has_cap rather than map_meta_cap:
     * the agent role holds the cap directly and must keep it without
     * manage_woocommerce.
     *
     * @param array<string, bool> $allcaps
     * @return array<string, bool>
     */
    public static function grantToManagers(array $allcaps): array
    {
        if (!empty($allcaps['manage_woocommerce'])) {
            $allcaps[self::CAP] = true;
        }

        return $allcaps;
    }
}
