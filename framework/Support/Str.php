<?php

namespace SoftminalB2B\Framework\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * String helpers. All methods are null-safe (a null argument is treated as '').
 *
 * PHP 7.4 compatible.
 */
class Str
{
    public static function contains(?string $haystack, $needles): bool
    {
        $haystack = (string) $haystack;
        foreach ((array) $needles as $needle) {
            if ($needle !== '' && strpos($haystack, (string) $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function startsWith(?string $haystack, $needles): bool
    {
        $haystack = (string) $haystack;
        foreach ((array) $needles as $needle) {
            if ($needle !== '' && strpos($haystack, (string) $needle) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function endsWith(?string $haystack, $needles): bool
    {
        $haystack = (string) $haystack;
        foreach ((array) $needles as $needle) {
            $needle = (string) $needle;
            if ($needle !== '' && substr($haystack, -strlen($needle)) === $needle) {
                return true;
            }
        }
        return false;
    }

    public static function length(?string $value): int
    {
        return mb_strlen((string) $value);
    }

    public static function lower(?string $value): string
    {
        return mb_strtolower((string) $value);
    }

    public static function upper(?string $value): string
    {
        return mb_strtoupper((string) $value);
    }

    public static function title(?string $value): string
    {
        return mb_convert_case((string) $value, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Limit a string to $limit characters, appending $end when truncated.
     */
    public static function limit(?string $value, int $limit = 100, string $end = '...'): string
    {
        $value = (string) $value;
        if (mb_strlen($value) <= $limit) {
            return $value;
        }
        return rtrim(mb_substr($value, 0, $limit)) . $end;
    }

    public static function slug(?string $value, string $separator = '-'): string
    {
        $value = (string) $value;
        // Prefer WordPress' sanitizer when available for consistency.
        if (function_exists('sanitize_title')) {
            $slug = sanitize_title($value);
            if ($separator !== '-') {
                $slug = str_replace('-', $separator, $slug);
            }
            return $slug;
        }
        $value = preg_replace('/[^\pL\pN]+/u', $separator, self::lower($value));
        return trim((string) $value, $separator);
    }

    public static function studly(?string $value): string
    {
        $value = str_replace(['-', '_'], ' ', (string) $value);
        return str_replace(' ', '', ucwords($value));
    }

    public static function camel(?string $value): string
    {
        return lcfirst(self::studly($value));
    }

    public static function snake(?string $value, string $delimiter = '_'): string
    {
        $value = (string) $value;
        if (!ctype_lower($value)) {
            $value = preg_replace('/\s+/u', '', ucwords($value));
            $value = preg_replace('/(.)(?=[A-Z])/u', '$1' . $delimiter, (string) $value);
            $value = self::lower((string) $value);
        }
        return str_replace([' ', '-'], $delimiter, $value);
    }

    public static function kebab(?string $value): string
    {
        return self::snake($value, '-');
    }

    public static function ucfirst(?string $value): string
    {
        $value = (string) $value;
        return mb_strtoupper(mb_substr($value, 0, 1)) . mb_substr($value, 1);
    }

    public static function replaceFirst(string $search, string $replace, ?string $subject): string
    {
        $subject = (string) $subject;
        if ($search === '') {
            return $subject;
        }
        $pos = strpos($subject, $search);
        if ($pos === false) {
            return $subject;
        }
        return substr_replace($subject, $replace, $pos, strlen($search));
    }

    public static function after(?string $subject, string $search): string
    {
        $subject = (string) $subject;
        if ($search === '') {
            return $subject;
        }
        $pos = strpos($subject, $search);
        return $pos === false ? $subject : substr($subject, $pos + strlen($search));
    }

    public static function before(?string $subject, string $search): string
    {
        $subject = (string) $subject;
        if ($search === '') {
            return $subject;
        }
        $pos = strpos($subject, $search);
        return $pos === false ? $subject : substr($subject, 0, $pos);
    }

    /**
     * A URL/DB-safe random string of $length characters.
     */
    public static function random(int $length = 16): string
    {
        $string = '';
        while (($len = strlen($string)) < $length) {
            $size = $length - $len;
            try {
                $bytes = random_bytes($size);
            } catch (\Throwable $e) {
                // Fallback that never throws; adequate for non-crypto ids.
                $bytes = '';
                for ($i = 0; $i < $size; $i++) {
                    $bytes .= chr(wp_rand(0, 255)); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_wp_rand -- fallback for non-crypto random; wp_rand is the WP-approved alternative
                }
            }
            $string .= substr(str_replace(['/', '+', '='], '', base64_encode($bytes)), 0, $size);
        }
        return $string;
    }

    /**
     * RFC-4122-ish v4 UUID (uses random_bytes when available).
     */
    public static function uuid(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }
        try {
            $data = random_bytes(16);
            $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
            $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- fallback UUID when random_bytes unavailable; non-crypto
            return sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                wp_rand(0, 0xffff), wp_rand(0, 0xffff), wp_rand(0, 0xffff),
                wp_rand(0, 0x0fff) | 0x4000, wp_rand(0, 0x3fff) | 0x8000,
                wp_rand(0, 0xffff), wp_rand(0, 0xffff), wp_rand(0, 0xffff)
            );
        }
    }

    public static function isEmail(?string $value): bool
    {
        return function_exists('is_email')
            ? (bool) is_email((string) $value)
            : filter_var((string) $value, FILTER_VALIDATE_EMAIL) !== false;
    }
}
