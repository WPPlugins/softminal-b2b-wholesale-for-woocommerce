<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;

class UpdateGroup extends WriteAbility
{
    protected bool $idempotent = true;

    public function name(): string
    {
        return 'update-group';
    }

    public function label(): string
    {
        return __('Rename or edit a customer group', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Changes a group\'s name, description or whether coupons are allowed. Its customers and price rules are untouched. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'group_id'         => Schema::id('The group, from list-groups.'),
            'name'             => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
            'description'      => ['type' => 'string', 'maxLength' => 180],
            'disallow_coupons' => ['type' => 'boolean'],
        ];
    }

    protected function required(): array
    {
        return ['group_id'];
    }

    protected function plan(array $input)
    {
        $group = Group::find((int) $input['group_id']);

        if (!$group) {
            return $this->notFound(__('That customer group does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $settings = is_array($group->settings) ? $group->settings : [];
        $before   = [
            'name'             => (string) $group->name,
            'description'      => (string) ($settings['description'] ?? ''),
            'disallow_coupons' => !empty($settings['disallow_coupons']),
        ];
        $after = [
            'name'             => array_key_exists('name', $input) ? sanitize_text_field((string) $input['name']) : $before['name'],
            'description'      => array_key_exists('description', $input) ? sanitize_text_field((string) $input['description']) : $before['description'],
            'disallow_coupons' => array_key_exists('disallow_coupons', $input) ? (bool) $input['disallow_coupons'] : $before['disallow_coupons'],
        ];

        if ($after['name'] === '') {
            return new \WP_Error('invalid_input', __('A group needs a name.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return [
            /* translators: %s: group name */
            'summary' => sprintf(__('Would update the group "%s".', 'softminal-b2b-wholesale-for-woocommerce'), $before['name']),
            'items'   => [['group_id' => (int) $group->id, 'before' => $before, 'after' => $after]],
            'state'   => (string) $group->updated_at,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $item     = $plan['items'][0];
        $group    = Group::find($item['group_id']);
        $settings = is_array($group->settings) ? $group->settings : [];
        $before   = $group->toArray();

        $settings['description']      = $item['after']['description'];
        $settings['disallow_coupons'] = $item['after']['disallow_coupons'];

        if ($item['after']['name'] !== $item['before']['name']) {
            $group->name = $item['after']['name'];
            $group->slug = Group::uniqueSlug($item['after']['name'], (int) $group->id);
        }

        $group->settings = $settings;
        $group->save();

        return [
            /* translators: %s: group name */
            'summary' => sprintf(__('Updated the group "%s".', 'softminal-b2b-wholesale-for-woocommerce'), $group->name),
            'items'   => [$item],
            'changes' => [['group_id' => (int) $group->id, 'before' => $before, 'after' => $group->toArray()]],
        ];
    }
}
