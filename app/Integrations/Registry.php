<?php

namespace SoftminalB2B\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;

/**
 * Boots the third-party bridges that are both installed and switched on.
 *
 * A bridge is inert unless the merchant opts in from Settings → Integrations:
 * merely having the other plugin active must never start syncing customer
 * data anywhere. Each bridge reports its own detection state through
 * status(), which is what the settings screen renders.
 */
class Registry
{
    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        if (FluentCRM\Bridge::available() && Settings::get('crm_integration_enabled') === 'yes') {
            FluentCRM\Bridge::init();
        }
    }

    /**
     * Detection and configuration state of every known bridge, for the admin.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function status(): array
    {
        return [
            'fluentcrm' => FluentCRM\Bridge::status(),
        ];
    }
}
