<?php

namespace SoftminalB2B\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finds the storefront pages a merchant built with our shortcodes/blocks, so
 * emails and integrations can link buyers to the registration form, the bulk
 * order form or (Pro) the quote centre without a page-id setting to keep in
 * sync. One query per page per request; a page that doesn't exist resolves
 * to null and callers fall back to My Account.
 */
class StorefrontPages
{
    /** @var array<string, int|null> */
    private static array $memo = [];

    public static function url(string $shortcode, string $block = ''): ?string
    {
        $id = self::find($shortcode, $block);

        if ($id === null) {
            return null;
        }

        $url = get_permalink($id);

        return $url ? (string) $url : null;
    }

    public static function find(string $shortcode, string $block = ''): ?int
    {
        $key = $shortcode . '|' . $block;

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $id = self::search($shortcode);

        if ($id === null && $block !== '') {
            // The shortcode search misses the block form of the same thing.
            $id = self::search($block);
        }

        self::$memo[$key] = $id;

        return $id;
    }

    public static function accountUrl(): string
    {
        return function_exists('wc_get_page_permalink')
            ? (string) wc_get_page_permalink('myaccount')
            : (string) home_url('/');
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    private static function search(string $needle): ?int
    {
        $query = new \WP_Query([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            's'              => $needle,
            'no_found_rows'  => true,
        ]);

        return !empty($query->posts) ? (int) $query->posts[0] : null;
    }
}
