<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;

/**
 * Lazy option lists for FluentCRM's `option_selectors` fields, so a trigger
 * condition can offer "which customer group" without inlining every group
 * into the editor payload. Pro adds `smb2b_companies` the same way.
 */
class Options
{
    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('fluentcrm_ajax_options_smb2b_groups', [self::class, 'groups'], 10, 3);
    }

    /**
     * @param array<int, array{id: string, title: string}> $options
     * @param mixed $search
     * @param mixed $includedIds
     * @return array<int, array{id: string, title: string}>
     */
    public static function groups($options, $search = '', $includedIds = [])
    {
        $search = strtolower(trim((string) $search));

        foreach (Group::all() as $group) {
            if ($search !== '' && !str_contains(strtolower((string) $group->name), $search)) {
                continue;
            }

            $options[] = ['id' => (string) $group->id, 'title' => (string) $group->name];
        }

        return $options;
    }
}
