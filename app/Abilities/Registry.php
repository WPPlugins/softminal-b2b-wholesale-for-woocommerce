<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registers the B2B Suite abilities with the WordPress Abilities API (6.9+)
 * and, when the MCP Adapter is active, a dedicated MCP server for them.
 *
 * Inert below 6.9: everything hangs off hooks that only core's Abilities API
 * fires, and init() returns early when the API is missing.
 */
class Registry
{
    /** The MCP route lives at /wp-json/{SERVER_NAMESPACE}/{SERVER_ROUTE}. */
    public const SERVER_ID        = 'b2b-suite';
    public const SERVER_NAMESPACE = 'b2b-suite';
    public const SERVER_ROUTE     = 'mcp';

    private static bool $registered = false;

    /** @var array<int, Ability>|null */
    private static ?array $abilities = null;

    public static function init(): void
    {
        if (self::$registered || !function_exists('wp_register_ability')) {
            return;
        }

        self::$registered = true;

        Caller::init();

        if (defined('WP_CLI') && WP_CLI) {
            Cli\AbilityCommand::register();
        }

        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'registerAbilities']);
        add_action('mcp_adapter_init', [self::class, 'registerServer']);
    }

    public static function registerCategory(): void
    {
        if (!function_exists('wp_register_ability_category')) {
            return;
        }

        wp_register_ability_category(Ability::NAMESPACE, [
            'label'       => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'description' => __('Wholesale groups, price rules, customers and registrations from B2B Suite for WooCommerce.', 'softminal-b2b-wholesale-for-woocommerce'),
        ]);
    }

    public static function registerAbilities(): void
    {
        foreach (self::abilities() as $ability) {
            $ability->register();
        }
    }

    /**
     * Our own MCP server, so each ability is a named tool with its schema
     * rather than something the client must find through the adapter's
     * default discover/execute meta-tools. Abilities stay public, so the
     * default server reaches them too.
     */
    public static function registerServer(object $adapter): void
    {
        if (!method_exists($adapter, 'create_server') || !class_exists('WP\MCP\Transport\HttpTransport')) {
            return;
        }

        $adapter->create_server(
            self::SERVER_ID,
            self::SERVER_NAMESPACE,
            self::SERVER_ROUTE,
            __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            __('Inspect and manage B2B Suite for WooCommerce: customer groups, price rules, customers and registrations.', 'softminal-b2b-wholesale-for-woocommerce'),
            SMB2B_VERSION,
            ['WP\MCP\Transport\HttpTransport'],
            'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler',
            'WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler',
            self::names('tool'),
            [],
            self::names('prompt'),
            [Gate::class, 'canUse']
        );
    }

    /**
     * @return array<int, string> Full names of the abilities MCP exposes as $type.
     */
    private static function names(string $type): array
    {
        $names = [];

        foreach (self::abilities() as $ability) {
            if ($ability->mcpType() === $type) {
                $names[] = $ability->fullName();
            }
        }

        return $names;
    }

    /**
     * @return array<int, Ability>
     */
    public static function abilities(): array
    {
        if (self::$abilities !== null) {
            return self::$abilities;
        }

        $classes = [
            Store\StoreOverview::class,
            Store\GetSettings::class,
            Groups\ListGroups::class,
            Groups\GetGroup::class,
            Rules\ListPriceRules::class,
            Customers\FindCustomers::class,
            Customers\GetCustomer::class,
            Registrations\ListRegistrations::class,
            Pricing\ResolvePrice::class,
            Log\ListAbilityLog::class,
            Rules\PreviewPriceRule::class,

            // Writes (Phase 2): off until the merchant allows them, previewed
            // and confirmed by token, audited.
            Store\UpdateSettings::class,
            Groups\CreateGroup::class,
            Groups\UpdateGroup::class,
            Groups\TrashGroup::class,
            Groups\RestoreGroup::class,
            Rules\CreatePriceRules::class,
            Rules\UpdatePriceRule::class,
            Rules\TrashPriceRule::class,
            Rules\RestorePriceRule::class,
            Customers\AssignCustomerGroup::class,
            Registrations\ApproveRegistration::class,
            Registrations\RejectRegistration::class,
        ];

        /**
         * The ability classes core registers. Drop one to hide it from every
         * channel, or add your own `Ability` subclass.
         *
         * @param array<int, class-string<Ability>> $classes
         */
        $classes = (array) apply_filters('smb2b_abilities', $classes);

        $abilities = [];

        foreach ($classes as $class) {
            if (is_string($class) && is_subclass_of($class, Ability::class)) {
                $abilities[] = new $class();
            }
        }

        return self::$abilities = $abilities;
    }
}
