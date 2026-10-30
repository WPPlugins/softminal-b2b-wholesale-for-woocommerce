<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Support\Tier;

class CreateGroup extends WriteAbility
{
    public function name(): string
    {
        return 'create-group';
    }

    public function label(): string
    {
        return __('Create a customer group', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Creates a customer group (a wholesale tier such as "Gold"). A new group has no customers and no price rules: add rules with create-price-rules and customers with assign-customer-group. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'name'             => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
            'description'      => ['type' => 'string', 'maxLength' => 180],
            'disallow_coupons' => ['type' => 'boolean', 'description' => 'Stop coupons stacking on the group\'s discount.'],
        ];
    }

    protected function required(): array
    {
        return ['name'];
    }

    protected function plan(array $input)
    {
        $name = sanitize_text_field((string) $input['name']);

        if ($name === '') {
            return new \WP_Error('invalid_input', __('Give the group a name.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!Tier::canCreateGroup()) {
            return new \WP_Error('limit_reached', Tier::groupLimitMessage());
        }

        $existing = Group::all()->first(static fn ($g) => strcasecmp((string) $g->name, $name) === 0);

        if ($existing) {
            return new \WP_Error('duplicate', sprintf(
                /* translators: 1: group name, 2: group id */
                __('A group called "%1$s" already exists (id %2$d).', 'softminal-b2b-wholesale-for-woocommerce'),
                $existing->name,
                (int) $existing->id
            ));
        }

        $item = [
            'name'             => $name,
            'slug'             => Group::uniqueSlug($name),
            'description'      => sanitize_text_field((string) ($input['description'] ?? '')),
            'disallow_coupons' => !empty($input['disallow_coupons']),
        ];

        return [
            /* translators: %s: group name */
            'summary' => sprintf(__('Would create the group "%s".', 'softminal-b2b-wholesale-for-woocommerce'), $name),
            'items'   => [$item],
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $item  = $plan['items'][0];
        $group = Group::create([
            'name'     => $item['name'],
            'slug'     => Group::uniqueSlug($item['name']),
            'settings' => ['description' => $item['description'], 'disallow_coupons' => $item['disallow_coupons']],
        ]);

        return [
            /* translators: 1: group name, 2: group id */
            'summary' => sprintf(__('Created the group "%1$s" (id %2$d).', 'softminal-b2b-wholesale-for-woocommerce'), $group->name, (int) $group->id),
            'items'   => [['group_id' => (int) $group->id] + $item],
            'changes' => [['group_id' => (int) $group->id, 'before' => null, 'after' => $group->toArray()]],
        ];
    }
}
