<?php

namespace SoftminalB2B\Framework\Support;

if (!defined('ABSPATH')) {
    exit;
}

class Settings
{
    private static $defaults = [
        // Add your default settings here
        // 'smb2b__example_setting' => 'default_value',
    ];

    public static function get(string $key, $default = null)
    {
        $optionKey = SMB2B__TABLE_PREFIX . $key;
        $value = get_option($optionKey, null);

        if ($value === null) {
            return $default ?? (self::$defaults[$key] ?? null);
        }

        return $value;
    }

    public static function set(string $key, $value): bool
    {
        $currentValue = self::get($key);

        $normalizedCurrent = self::normalizeValueForComparison($currentValue);
        $normalizedNew = self::normalizeValueForComparison($value);

        if ($normalizedCurrent === $normalizedNew) {
            return true;
        }

        $optionKey = SMB2B__TABLE_PREFIX . $key;
        $result = update_option($optionKey, $value);

        if ($result === false) {
            $verifyValue = get_option($optionKey);
            $normalizedVerify = self::normalizeValueForComparison($verifyValue);
            return $normalizedVerify === $normalizedNew;
        }

        return true;
    }

    private static function normalizeValueForComparison($value)
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === '1' || $value === 1 || $value === true) {
            return '1';
        }
        if ($value === '0' || $value === 0 || $value === false || $value === '') {
            return '0';
        }
        return (string) $value;
    }

    public static function all(): array
    {
        $settings = [];

        foreach (self::$defaults as $key => $default) {
            $settings[$key] = self::get($key);
        }

        return $settings;
    }

    public static function update(array $settings): bool
    {
        $allSuccess = true;
        $updatedCount = 0;

        foreach ($settings as $key => $value) {
            if (array_key_exists($key, self::$defaults)) {
                if (self::set($key, $value)) {
                    $updatedCount++;
                } else {
                    $allSuccess = false;
                }
            }
        }

        return $allSuccess || $updatedCount > 0;
    }
}
