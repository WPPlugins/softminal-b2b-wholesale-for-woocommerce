<?php

namespace SoftminalB2B\Abilities\Concerns;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turn `user_ids` / `emails` from an ability's input into customer accounts.
 * Staff accounts are never targets: an assistant can't move an administrator
 * into a pricing group or approve one.
 */
trait ResolvesCustomers
{
    /**
     * @param array<string, mixed> $input
     * @return array{0: array<int, \WP_User>, 1: array<int, array<string, mixed>>} Users, and per-item errors.
     */
    protected function resolveCustomers(array $input): array
    {
        $users  = [];
        $errors = [];

        $refs = array_merge(
            array_map(static fn ($id) => ['user_id' => (int) $id], (array) ($input['user_ids'] ?? [])),
            array_map(static fn ($email) => ['email' => (string) $email], (array) ($input['emails'] ?? []))
        );

        foreach ($refs as $ref) {
            $user = isset($ref['user_id'])
                ? get_userdata($ref['user_id'])
                : get_user_by('email', sanitize_email($ref['email']));

            if (!$user) {
                $errors[] = $ref + ['error' => __('No such customer.', 'softminal-b2b-wholesale-for-woocommerce')];
            } elseif (user_can($user, 'edit_posts')) {
                $errors[] = $ref + ['error' => __('That is a staff account, not a customer.', 'softminal-b2b-wholesale-for-woocommerce')];
            } else {
                $users[(int) $user->ID] = $user;
            }
        }

        if (!$refs) {
            $errors[] = ['error' => __('Give at least one user_id or email.', 'softminal-b2b-wholesale-for-woocommerce')];
        }

        return [array_values($users), $errors];
    }

    /** What an item is called in a preview — never an email unless PII is on. */
    protected function customerLabel(\WP_User $user): string
    {
        return $this->pii()
            ? sprintf('%s <%s>', $user->display_name, $user->user_email)
            : (string) $user->display_name;
    }
}
