<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\RegistrationForm;

/**
 * The one shape an applicant takes outside the database — shared by the
 * approval queue's REST API and the AI Connect abilities.
 */
class RegistrationPresenter
{
    /**
     * Present a page of applicants, resolving group names and field labels
     * once for the page rather than a Group::find() / schema flatten per row.
     *
     * @param array<int, \WP_User> $users
     * @return array<int, array<string, mixed>>
     */
    public static function presentPage(array $users): array
    {
        $groupNames = self::groupNames();
        $labelMap   = self::buildLabelMap();

        return array_map(
            static fn (\WP_User $user) => self::present($user, $groupNames, $labelMap),
            $users
        );
    }

    /**
     * @return array<string, string>
     */
    public static function fieldLabels(): array
    {
        $labels = [];

        foreach (Applicant::fields() as $key => $field) {
            $labels[$key] = $field['label'];
        }

        return $labels;
    }

    /**
     * @param array<int, string>    $groupNames group id => name
     * @param array<string, string> $labelMap   field key => label
     * @return array<string, mixed>
     */
    public static function present(\WP_User $user, array $groupNames = [], array $labelMap = []): array
    {
        $groupId  = (int) get_user_meta($user->ID, Group::USER_META_KEY, true);
        $business = Applicant::business((int) $user->ID);

        return [
            'id'             => (int) $user->ID,
            'name'           => $user->display_name,
            'email'          => $user->user_email,
            'status'         => Applicant::statusOf((int) $user->ID),
            'business'       => self::withoutFilePaths($business),
            'business_items' => self::businessItems((int) $user->ID, $business, $labelMap),
            'applied_at'     => (string) get_user_meta($user->ID, Applicant::META_APPLIED, true),
            'decided_at'     => (string) get_user_meta($user->ID, Applicant::META_DECIDED, true),
            'reason'         => (string) get_user_meta($user->ID, Applicant::META_REASON, true),
            'group_id'       => $groupId ?: null,
            'group_name'     => $groupId ? ($groupNames[$groupId] ?? null) : null,
            // Pre-selected in the approve dialog: the form's group, else the
            // store default. Only meaningful while the application is pending.
            'suggested_group_id' => Applicant::isPending((int) $user->ID) ? Applicant::groupForApproval((int) $user->ID) : null,
        ];
    }

    /**
     * Group id => name, built once per request so present() resolves a name
     * from memory instead of a query per applicant row.
     *
     * @return array<int, string>
     */
    private static function groupNames(): array
    {
        $names = [];

        foreach (Group::all() as $group) {
            $names[(int) $group->id] = (string) $group->name;
        }

        return $names;
    }

    /**
     * Turn stored business meta into display-ready items: files become named
     * download references (no path leaked — the frontend builds the gated URL),
     * choice arrays become a joined string, everything else stays text.
     *
     * @param array<string, mixed>  $business
     * @param array<string, string> $labelMap
     * @return array<int, array<string, mixed>>
     */
    private static function businessItems(int $userId, array $business, array $labelMap): array
    {
        $items = [];

        foreach ($business as $key => $value) {
            $key   = (string) $key;
            $label = $labelMap[$key] ?? ucfirst(str_replace('_', ' ', $key));

            if (self::isFileValue($value)) {
                $files = [];
                foreach ($value as $i => $file) {
                    if (is_array($file) && isset($file['name'])) {
                        $files[] = ['name' => (string) $file['name'], 'index' => (int) $i];
                    }
                }
                $items[] = ['key' => $key, 'label' => $label, 'kind' => 'file', 'files' => $files];
                continue;
            }

            if (is_array($value)) {
                $items[] = ['key' => $key, 'label' => $label, 'kind' => 'text', 'value' => implode(', ', array_map('strval', $value))];
                continue;
            }

            $str = (string) $value;
            if ($str === '') {
                continue;
            }

            $items[] = ['key' => $key, 'label' => $label, 'kind' => 'text', 'value' => $str];
        }

        return $items;
    }

    /**
     * The applicant's answers as sent to the browser, with each uploaded file
     * reduced to its original name and type. The stored path stays on the
     * server: on a host that ignores `.htaccess` it is the only thing between
     * a document and anyone who knows it, and the admin downloads files by
     * applicant + field + index, never by path.
     *
     * @param array<string, mixed> $business
     * @return array<string, mixed>
     */
    private static function withoutFilePaths(array $business): array
    {
        foreach ($business as $key => $value) {
            if (!self::isFileValue($value)) {
                continue;
            }

            foreach ($value as $i => $file) {
                if (is_array($file)) {
                    unset($business[$key][$i]['path']);
                }
            }
        }

        return $business;
    }

    /** A file value is a list of {path,name,mime} entries. */
    private static function isFileValue($value): bool
    {
        return is_array($value)
            && isset($value[0])
            && is_array($value[0])
            && isset($value[0]['name'], $value[0]['path']);
    }

    /**
     * Field labels across every saved form (so custom fields from any form show
     * a proper label), plus the legacy default-form labels as a fallback.
     *
     * @return array<string, string>
     */
    private static function buildLabelMap(): array
    {
        $labels = [];

        foreach (RegistrationForm::all() as $form) {
            foreach (FormSchema::flatten((array) $form->form_schema) as $key => $field) {
                $labels[$key] = (string) $field['label'];
            }
        }

        foreach (Applicant::fields() as $key => $field) {
            if (!isset($labels[$key])) {
                $labels[$key] = (string) $field['label'];
            }
        }

        return $labels;
    }
}
