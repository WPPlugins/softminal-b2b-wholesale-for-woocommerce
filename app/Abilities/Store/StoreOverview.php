<?php

namespace SoftminalB2B\Abilities\Store;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Gate;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Services\Settings;
use SoftminalB2B\Support\Tier;

class StoreOverview extends Ability
{
    public function name(): string
    {
        return 'store-overview';
    }

    public function label(): string
    {
        return __('Store overview', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Summarises how this WooCommerce store runs B2B: whether guests see prices, how many customer groups, price rules, B2B customers and pending registrations there are, which features are on, what the assistant is allowed to do, and the installed versions. Call this first.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function outputSchema(): array
    {
        $flags = ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']];

        return [
            'type'       => 'object',
            'properties' => [
                'prices'      => [
                    'type'       => 'object',
                    'properties' => [
                        'hidden_for_guests'      => ['type' => 'boolean'],
                        'add_to_cart_for_guests' => ['type' => 'boolean'],
                    ],
                ],
                'counts'      => [
                    'type'       => 'object',
                    'properties' => [
                        'groups'                => ['type' => 'integer'],
                        'group_price_rules'     => ['type' => 'integer'],
                        'customer_price_rules'  => ['type' => 'integer'],
                        'b2b_customers'         => ['type' => 'integer'],
                        'pending_registrations' => ['type' => 'integer'],
                    ],
                ],
                'features'    => $flags,
                'permissions' => $flags,
                'tier'        => ['type' => 'string', 'enum' => ['free', 'pro']],
                'versions'    => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'pro'         => ['type' => 'object', 'description' => 'With B2B Suite Pro: companies, quotes awaiting review, credit accounts overdue or on hold.'],
            ],
        ];
    }

    protected function execute(array $input)
    {
        $on = static fn(string $key): bool => Settings::get($key) === 'yes';

        // Count against the groups that exist: a user can still carry the id
        // of a group removed outside the admin, and customer-specific rules
        // (group_id 0) belong to no group.
        $groupIds  = Group::all()->map(static fn(Group $group): int => (int) $group->id)->all();
        $members   = array_intersect_key(Group::memberSummary(0), array_flip($groupIds));
        $ruleCount = PriceRule::countsByGroup();

        $overview = [
            'prices'      => [
                'hidden_for_guests'      => $on('hide_prices_for_guests'),
                'add_to_cart_for_guests' => !$on('hide_add_to_cart_for_guests'),
            ],
            'counts'      => [
                'groups'                => count($groupIds),
                'group_price_rules'     => array_sum(array_intersect_key($ruleCount, array_flip($groupIds))),
                'customer_price_rules'  => $ruleCount[0] ?? 0,
                'b2b_customers'         => array_sum(array_column($members, 'total')),
                'pending_registrations' => Applicant::countPending(),
            ],
            'features'    => [
                'registration'  => $on('registration_enabled'),
                'auto_approve'  => $on('registration_auto_approve'),
                'tax_toggle'    => $on('tax_toggle_enabled'),
                'savings_badge' => $on('show_savings_badge'),
                'invoices'      => $on('invoices_enabled'),
                'credit_hold'   => $on('net_terms_block_overdue'),
                'fluentcrm'     => $on('crm_integration_enabled'),
            ],
            // Writes and destructive actions arrive in Phase 2; until then the
            // assistant may only read.
            'permissions' => [
                'read'        => Gate::enabled(),
                'write'       => false,
                'destructive' => false,
                'pii'         => Gate::piiEnabled(),
            ],
            'tier'        => Tier::isPro() ? 'pro' : 'free',
            'versions'    => [
                'b2b_suite'   => SMB2B_VERSION,
                'database'    => SMB2B_DB_VERSION,
                'wordpress'   => get_bloginfo('version'),
                'woocommerce' => defined('WC_VERSION') ? WC_VERSION : '',
            ],
        ];

        /**
         * Add to what store-overview tells an assistant — Pro reports quotes
         * awaiting review, overdue credit accounts and companies here.
         *
         * @param array<string, mixed> $overview
         */
        return (array) apply_filters('smb2b_ability_store_overview', $overview);
    }
}
