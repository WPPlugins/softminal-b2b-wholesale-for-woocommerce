<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GDPR personal-data export + erasure for registration data (FEATURES C1
 * hardening). WholesaleX ships no export/erase story for its custom fields or
 * uploads; ours registers with WordPress's core privacy tools so a data request
 * covers the applicant's business fields AND their uploaded files.
 */
class Privacy
{
    private const GROUP = 'smb2b-registration';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('wp_privacy_personal_data_exporters', [self::class, 'registerExporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'registerEraser']);
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public static function registerExporter(array $exporters): array
    {
        $exporters[self::GROUP] = [
            'exporter_friendly_name' => __('B2B registration', 'softminal-b2b-wholesale-for-woocommerce'),
            'callback'               => [self::class, 'export'],
        ];

        return $exporters;
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public static function export(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);

        if (!$user) {
            return ['data' => [], 'done' => true];
        }

        $business = Applicant::business((int) $user->ID);
        $data = [];

        foreach ($business as $key => $value) {
            $data[] = [
                'name'  => ucfirst(str_replace('_', ' ', (string) $key)),
                'value' => self::displayValue($value),
            ];
        }

        $status = Applicant::statusOf((int) $user->ID);
        if ($status !== null) {
            $data[] = ['name' => __('Application status', 'softminal-b2b-wholesale-for-woocommerce'), 'value' => $status];
        }

        if ($data === []) {
            return ['data' => [], 'done' => true];
        }

        return [
            'data' => [
                [
                    'group_id'    => self::GROUP,
                    'group_label' => __('B2B registration', 'softminal-b2b-wholesale-for-woocommerce'),
                    'item_id'     => self::GROUP . '-' . (int) $user->ID,
                    'data'        => $data,
                ],
            ],
            'done' => true,
        ];
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public static function registerEraser(array $erasers): array
    {
        $erasers[self::GROUP] = [
            'eraser_friendly_name' => __('B2B registration', 'softminal-b2b-wholesale-for-woocommerce'),
            'callback'             => [self::class, 'erase'],
        ];

        return $erasers;
    }

    /**
     * Erase the applicant's business fields and delete their uploaded files from
     * protected storage. The WordPress user record itself is handled by core's
     * own erasers — we only own the registration extras.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
     */
    public static function erase(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);

        if (!$user) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        $business = Applicant::business((int) $user->ID);
        $removed = false;

        foreach ($business as $value) {
            if (self::isFileValue($value)) {
                foreach ($value as $file) {
                    if (is_array($file) && isset($file['path'])) {
                        FileStorage::delete((string) $file['path']);
                    }
                }
            }
        }

        if ($business !== []) {
            delete_user_meta((int) $user->ID, Applicant::META_BUSINESS);
            $removed = true;
        }

        return [
            'items_removed'  => $removed,
            'items_retained' => false,
            'messages'       => [],
            'done'           => true,
        ];
    }

    /** @param mixed $value */
    private static function displayValue($value): string
    {
        if (self::isFileValue($value)) {
            $names = array_map(
                static fn ($file) => is_array($file) ? (string) ($file['name'] ?? '') : '',
                $value
            );
            return implode(', ', array_filter($names));
        }

        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }

        return (string) $value;
    }

    /** @param mixed $value */
    private static function isFileValue($value): bool
    {
        return is_array($value)
            && isset($value[0])
            && is_array($value[0])
            && isset($value[0]['name'], $value[0]['path']);
    }
}
