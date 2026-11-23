<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\AbilityLog;

/**
 * One-click Connect (Decisions 3, 8, 17, 18, 24, 34): install the MCP Adapter,
 * create the dedicated agent user, and hand out one named Application
 * Password per client connection, each revocable on its own.
 *
 * Every step checks its own capability, not just manage_options: on
 * multisite a site admin can't install plugins, and gets a clear refusal
 * rather than a flow that fails halfway.
 */
class Connect
{
    public const ADAPTER_SLUG   = 'mcp-adapter';
    public const ADAPTER_PLUGIN = 'mcp-adapter/mcp-adapter.php';
    public const AGENT_LOGIN    = 'b2b-ai-agent';
    private const AGENT_OPTION  = 'smb2b_ai_agent_user_id';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('user_row_actions', [self::class, 'userRowAction'], 10, 2);
    }

    /**
     * The agent is listed in Users like anyone else (Decision 24); this adds
     * a way to its connections.
     *
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public static function userRowAction(array $actions, \WP_User $user): array
    {
        if (in_array(Access::ROLE, (array) $user->roles, true)) {
            $actions['smb2b_ai_connect'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=softminal-b2b-wholesale-for-woocommerce#/settings/ai-connect')),
                esc_html__('Manage in AI Connect', 'softminal-b2b-wholesale-for-woocommerce')
            );
        }

        return $actions;
    }

    /**
     * What the current user may do on the Connect card.
     *
     * @return array{install: bool, manage_agent: bool, manage_connections: bool}
     */
    public static function abilities(): array
    {
        $admin = current_user_can('manage_options');

        return [
            'install'            => $admin && current_user_can('install_plugins') && current_user_can('activate_plugins'),
            'manage_agent'       => $admin && current_user_can('create_users') && current_user_can('delete_users'),
            'manage_connections' => $admin,
        ];
    }

    // ------------------------------------------------------------- adapter

    public static function adapterActive(): bool
    {
        return class_exists('WP\MCP\Core\McpAdapter');
    }

    /**
     * Install (if needed) and activate the MCP Adapter from WordPress.org.
     */
    public static function installAdapter(): bool|\WP_Error
    {
        if (!self::abilities()['install']) {
            return new \WP_Error('forbidden', __('Only an administrator who can install plugins can do this.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (self::adapterActive()) {
            return true;
        }

        if (!file_exists(WP_PLUGIN_DIR . '/' . self::ADAPTER_PLUGIN)) {
            if (!wp_is_file_mod_allowed('smb2b_install_mcp_adapter')) {
                return new \WP_Error('file_mods_disabled', __('This site doesn\'t allow installing plugins from the dashboard. Install "MCP Adapter" from WordPress.org another way, then come back here.', 'softminal-b2b-wholesale-for-woocommerce'));
            }

            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';

            if (!WP_Filesystem() || get_filesystem_method() !== 'direct') {
                return new \WP_Error('filesystem', __('WordPress can\'t write plugin files on this server without FTP details. Install "MCP Adapter" from Plugins → Add New instead.', 'softminal-b2b-wholesale-for-woocommerce'));
            }

            $api = plugins_api('plugin_information', ['slug' => self::ADAPTER_SLUG, 'fields' => ['sections' => false]]);

            if (is_wp_error($api)) {
                return $api;
            }

            $link = is_object($api) ? (string) ($api->download_link ?? '') : '';

            if ($link === '') {
                return new \WP_Error('install_failed', __('The MCP Adapter could not be installed.', 'softminal-b2b-wholesale-for-woocommerce'));
            }

            $upgrader = new \Plugin_Upgrader(new \WP_Ajax_Upgrader_Skin());
            $result   = $upgrader->install($link);

            if (is_wp_error($result)) {
                return $result;
            }

            if (!$result) {
                return new \WP_Error('install_failed', __('The MCP Adapter could not be installed.', 'softminal-b2b-wholesale-for-woocommerce'));
            }
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $activated = activate_plugin(self::ADAPTER_PLUGIN);

        if (is_wp_error($activated)) {
            return $activated;
        }

        self::log('install-adapter', __('Installed and activated the MCP Adapter.', 'softminal-b2b-wholesale-for-woocommerce'));

        return true;
    }

    // --------------------------------------------------------------- agent

    public static function agent(): ?\WP_User
    {
        $id   = (int) get_option(self::AGENT_OPTION);
        $user = $id ? get_userdata($id) : false;

        return $user && in_array(Access::ROLE, (array) $user->roles, true) ? $user : null;
    }

    /**
     * Create the agent user: role b2b_ai_agent, an unusable random password,
     * and an address on the site's own domain that never receives mail.
     */
    public static function createAgent(bool $wooAccess = false): \WP_User|\WP_Error
    {
        if (!self::abilities()['manage_agent']) {
            return new \WP_Error('forbidden', __('Only an administrator who can manage users can do this.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $existing = self::agent();

        if ($existing) {
            return $existing;
        }

        Access::ensureRole();

        $login = self::AGENT_LOGIN;
        for ($n = 2; username_exists($login); $n++) {
            $login = self::AGENT_LOGIN . '-' . $n;
        }

        $id = wp_insert_user([
            'user_login'   => $login,
            'user_pass'    => wp_generate_password(64, true, true),
            'user_email'   => self::agentEmail($login),
            'display_name' => __('AI Agent', 'softminal-b2b-wholesale-for-woocommerce'),
            'role'         => Access::ROLE,
        ]);

        if (is_wp_error($id)) {
            return $id;
        }

        update_option(self::AGENT_OPTION, (int) $id, false);
        $user = get_userdata((int) $id);

        if ($wooAccess) {
            self::setWooAccess(true);
        }

        self::log('create-agent', sprintf(
            /* translators: %s: user login */
            __('Created the AI agent user "%s".', 'softminal-b2b-wholesale-for-woocommerce'),
            $login
        ));

        return $user;
    }

    /**
     * "Also allow WooCommerce access" (Decision 11): WooCommerce's own REST
     * checks use post-type caps, so the agent gets the shop_manager role as a
     * second role rather than one capability.
     */
    public static function setWooAccess(bool $on): bool|\WP_Error
    {
        $agent = self::agent();

        if (!$agent || !self::abilities()['manage_agent']) {
            return new \WP_Error('forbidden', __('There is no AI agent to change, or you can\'t manage users.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $on ? $agent->add_role('shop_manager') : $agent->remove_role('shop_manager');

        self::log('woo-access', $on
            ? __('Gave the AI agent WooCommerce (shop manager) access.', 'softminal-b2b-wholesale-for-woocommerce')
            : __('Removed the AI agent\'s WooCommerce access.', 'softminal-b2b-wholesale-for-woocommerce'));

        return true;
    }

    public static function hasWooAccess(): bool
    {
        $agent = self::agent();

        return $agent && in_array('shop_manager', (array) $agent->roles, true);
    }

    public static function removeAgent(): bool|\WP_Error
    {
        $agent = self::agent();

        if (!$agent || !self::abilities()['manage_agent']) {
            return new \WP_Error('forbidden', __('There is no AI agent to remove, or you can\'t manage users.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        require_once ABSPATH . 'wp-admin/includes/user.php';

        $login = $agent->user_login;
        \WP_Application_Passwords::delete_all_application_passwords($agent->ID);
        // Hand anything the agent authored (products or posts it created with
        // WooCommerce access) to the admin removing it; without a reassign,
        // wp_delete_user() deletes that content too.
        wp_delete_user($agent->ID, self::reassignTo($agent->ID));
        delete_option(self::AGENT_OPTION);

        self::log('remove-agent', sprintf(
            /* translators: %s: user login */
            __('Removed the AI agent user "%s" and all its connections.', 'softminal-b2b-wholesale-for-woocommerce'),
            $login
        ));

        return true;
    }

    /**
     * Who inherits the agent's content: the current user, or (from WP-CLI with
     * no user) the first administrator. Null only if neither exists.
     */
    private static function reassignTo(int $agentId): ?int
    {
        $current = get_current_user_id();

        if ($current > 0 && $current !== $agentId) {
            return $current;
        }

        $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID']);

        return $admins ? (int) $admins[0] : null;
    }

    // ---------------------------------------------------------- connections

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function connections(): array
    {
        $agent = self::agent();

        if (!$agent) {
            return [];
        }

        return array_map(static fn (array $item) => [
            'uuid'      => (string) $item['uuid'],
            'name'      => (string) $item['name'],
            'created'   => !empty($item['created']) ? gmdate(DATE_ATOM, (int) $item['created']) : '',
            'last_used' => !empty($item['last_used']) ? gmdate(DATE_ATOM, (int) $item['last_used']) : '',
        ], \WP_Application_Passwords::get_user_application_passwords($agent->ID));
    }

    /**
     * A new named connection. The password is returned once, here, and never
     * stored anywhere readable.
     *
     * @return array{uuid: string, name: string, login: string, password: string}|\WP_Error
     */
    public static function addConnection(string $name): array|\WP_Error
    {
        $agent = self::agent();

        if (!$agent || !self::abilities()['manage_connections']) {
            return new \WP_Error('forbidden', __('Create the AI agent first.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!wp_is_application_passwords_available_for_user($agent)) {
            return new \WP_Error('unavailable', __('WordPress won\'t create Application Passwords on this site — usually because it isn\'t using HTTPS.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $name = sanitize_text_field($name) ?: __('AI assistant', 'softminal-b2b-wholesale-for-woocommerce');

        $created = \WP_Application_Passwords::create_new_application_password($agent->ID, ['name' => $name]);

        if (is_wp_error($created)) {
            return $created;
        }

        [$password, $item] = $created;

        self::log('add-connection', sprintf(
            /* translators: %s: connection name */
            __('Added the connection "%s".', 'softminal-b2b-wholesale-for-woocommerce'),
            $name
        ));

        return [
            'uuid'     => (string) $item['uuid'],
            'name'     => $name,
            'login'    => $agent->user_login,
            'password' => \WP_Application_Passwords::chunk_password($password),
        ];
    }

    public static function revoke(string $uuid): bool|\WP_Error
    {
        $agent = self::agent();

        if (!$agent || !self::abilities()['manage_connections']) {
            return new \WP_Error('forbidden', __('There is no AI agent.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $item = \WP_Application_Passwords::get_user_application_password($agent->ID, $uuid);

        if (!$item) {
            return new \WP_Error('not_found', __('That connection no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        \WP_Application_Passwords::delete_application_password($agent->ID, $uuid);

        self::log('revoke', sprintf(
            /* translators: %s: connection name */
            __('Revoked the connection "%s".', 'softminal-b2b-wholesale-for-woocommerce'),
            $item['name']
        ));

        return true;
    }

    public static function disconnectAll(): bool|\WP_Error
    {
        $agent = self::agent();

        if (!$agent || !self::abilities()['manage_connections']) {
            return new \WP_Error('forbidden', __('There is no AI agent.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        \WP_Application_Passwords::delete_all_application_passwords($agent->ID);
        self::log('disconnect-all', __('Revoked every AI connection.', 'softminal-b2b-wholesale-for-woocommerce'));

        return true;
    }

    /**
     * WordPress requires an email; this one is on the site's own domain (or
     * the admin's, when the host isn't a mail domain) and never receives mail.
     */
    private static function agentEmail(string $login): string
    {
        $host  = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $email = $login . '@' . $host;

        if (!is_email($email)) {
            $adminDomain = substr((string) strrchr((string) get_option('admin_email'), '@'), 1);
            $email       = $login . '@' . ($adminDomain ?: 'example.com');
        }

        // A clash (an earlier agent was removed but its address reused) gets a suffix.
        return email_exists($email) ? $login . '+' . wp_generate_password(6, false) . '@' . substr((string) strrchr($email, '@'), 1) : $email;
    }

    private static function log(string $action, string $summary): void
    {
        Audit::record('ai-connect/' . $action, AbilityLog::STATUS_OK, [], $summary);
    }
}
