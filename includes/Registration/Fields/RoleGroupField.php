<?php

namespace SoftminalB2B\Registration\Fields;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;

/**
 * Lets the applicant pick which B2B group (role) they are registering for — a
 * WholesaleX free feature. The stored value is a group id; approval assigns it
 * (the existing Applicant::approve flow already takes a group id). Which groups
 * are offered is constrained to the field's configured allow-list, or all
 * groups when none is set.
 */
class RoleGroupField extends AbstractField
{
    public function type(): string
    {
        return 'role_group';
    }

    public function sanitize($raw, array $field)
    {
        $id = absint(wp_unslash(is_array($raw) ? reset($raw) : $raw));

        return in_array($id, $this->allowedGroupIds($field), true) ? $id : 0;
    }

    public function validate($value, array $field): ?string
    {
        if ($this->isRequired($field) && (int) $value <= 0) {
            return __('Please choose an account type.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }

    public function render(array $field, $value = ''): string
    {
        $name = $this->inputName($field);
        $value = (int) $value;
        $options = '<option value="">' . esc_html__('Choose…', 'softminal-b2b-wholesale-for-woocommerce') . '</option>';

        foreach ($this->groups($field) as $group) {
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                (int) $group->id,
                selected($value, (int) $group->id, false),
                esc_html((string) $group->name)
            );
        }

        return sprintf(
            '<select name="%s" id="%s"%s>%s</select>',
            esc_attr($name),
            esc_attr($name),
            $this->isRequired($field) ? ' required' : '',
            $options
        );
    }

    /**
     * The groups this field offers: the configured allow-list, else all groups.
     *
     * @param array<string, mixed> $field
     * @return Group[]
     */
    private function groups(array $field): array
    {
        $allow = $this->allowedGroupIds($field);
        $groups = Group::all();

        if ($allow === []) {
            return is_array($groups) ? $groups : [];
        }

        return array_values(array_filter(
            is_array($groups) ? $groups : [],
            static function ($group) use ($allow) {
                return in_array((int) $group->id, $allow, true);
            }
        ));
    }

    /**
     * @param array<string, mixed> $field
     * @return int[]
     */
    private function allowedGroupIds(array $field): array
    {
        $configured = isset($field['options']) && is_array($field['options']) ? $field['options'] : [];
        $ids = [];

        foreach ($configured as $option) {
            $id = is_array($option) ? (int) ($option['value'] ?? 0) : (int) $option;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        if ($ids !== []) {
            return $ids;
        }

        // No explicit allow-list: every existing group is fair game.
        $groups = Group::all();

        return array_map(
            static function ($group) {
                return (int) $group->id;
            },
            is_array($groups) ? $groups : []
        );
    }
}
