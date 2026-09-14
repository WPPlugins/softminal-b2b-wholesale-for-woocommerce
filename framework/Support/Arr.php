<?php

namespace SoftminalB2B\Framework\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Array helpers with dot-notation access and safe defaults. Every accessor
 * tolerates missing keys and non-array input rather than throwing.
 *
 * PHP 7.4 compatible.
 */
class Arr
{
    /**
     * Determine whether a value is array-accessible.
     *
     * @param mixed $value
     */
    public static function accessible($value): bool
    {
        return is_array($value) || $value instanceof \ArrayAccess;
    }

    /**
     * Does the array have a given key using "dot" notation?
     *
     * @param array|\ArrayAccess $array
     */
    public static function has($array, string $key): bool
    {
        if (!self::accessible($array)) {
            return false;
        }
        if (self::exists($array, $key)) {
            return true;
        }

        $segments = explode('.', $key);
        $current = $array;
        foreach ($segments as $segment) {
            if (self::accessible($current) && self::exists($current, $segment)) {
                $current = $current[$segment];
            } else {
                return false;
            }
        }
        return true;
    }

    /**
     * Get an item from an array using "dot" notation.
     *
     * @param array|\ArrayAccess $array
     * @param mixed $default
     * @return mixed
     */
    public static function get($array, ?string $key = null, $default = null)
    {
        if (!self::accessible($array)) {
            return self::value($default);
        }
        if ($key === null) {
            return $array;
        }
        if (self::exists($array, $key)) {
            return $array[$key];
        }
        if (strpos($key, '.') === false) {
            return self::value($default);
        }

        $current = $array;
        foreach (explode('.', $key) as $segment) {
            if (self::accessible($current) && self::exists($current, $segment)) {
                $current = $current[$segment];
            } else {
                return self::value($default);
            }
        }
        return $current;
    }

    /**
     * Set an array item to a value using "dot" notation. Mutates $array.
     *
     * @param mixed $value
     */
    public static function set(array &$array, ?string $key, $value): array
    {
        if ($key === null) {
            $array = $value;
            return $array;
        }

        $segments = explode('.', $key);
        $current = &$array;

        while (count($segments) > 1) {
            $segment = array_shift($segments);
            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }
            $current = &$current[$segment];
        }

        $current[array_shift($segments)] = $value;
        return $array;
    }

    /**
     * Remove one or more items using "dot" notation. Mutates $array.
     *
     * @param string|array<int, string> $keys
     */
    public static function forget(array &$array, $keys): void
    {
        $keys = (array) $keys;
        if (empty($keys)) {
            return;
        }

        foreach ($keys as $key) {
            if (self::exists($array, $key)) {
                unset($array[$key]);
                continue;
            }

            $segments = explode('.', $key);
            $current = &$array;
            $last = array_pop($segments);
            $found = true;

            foreach ($segments as $segment) {
                if (isset($current[$segment]) && is_array($current[$segment])) {
                    $current = &$current[$segment];
                } else {
                    $found = false;
                    break;
                }
            }

            if ($found) {
                unset($current[$last]);
            }
            // Break the reference before the next iteration reuses $current.
            unset($current);
        }
    }

    /**
     * Get a value and remove it from the array. Mutates $array.
     *
     * @param mixed $default
     * @return mixed
     */
    public static function pull(array &$array, string $key, $default = null)
    {
        $value = self::get($array, $key, $default);
        self::forget($array, $key);
        return $value;
    }

    /**
     * @param array<int, string> $keys
     */
    public static function only(array $array, array $keys): array
    {
        return array_intersect_key($array, array_flip($keys));
    }

    /**
     * @param string|array<int, string> $keys
     */
    public static function except(array $array, $keys): array
    {
        $copy = $array;
        self::forget($copy, (array) $keys);
        return $copy;
    }

    /**
     * The first element passing an optional truth test.
     *
     * @param mixed $default
     * @return mixed
     */
    public static function first(array $array, ?callable $callback = null, $default = null)
    {
        if ($callback === null) {
            foreach ($array as $item) {
                return $item;
            }
            return self::value($default);
        }
        foreach ($array as $key => $value) {
            if ($callback($value, $key)) {
                return $value;
            }
        }
        return self::value($default);
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public static function last(array $array, ?callable $callback = null, $default = null)
    {
        if ($callback === null) {
            return empty($array) ? self::value($default) : end($array);
        }
        return self::first(array_reverse($array, true), $callback, $default);
    }

    /**
     * Flatten a multi-dimensional array into a single level.
     */
    public static function flatten(array $array, int $depth = PHP_INT_MAX): array
    {
        $result = [];
        foreach ($array as $item) {
            if (!is_array($item)) {
                $result[] = $item;
            } elseif ($depth === 1) {
                $result = array_merge($result, array_values($item));
            } else {
                $result = array_merge($result, self::flatten($item, $depth - 1));
            }
        }
        return $result;
    }

    /**
     * Flatten a multi-dimensional array into dot-notation keys.
     */
    public static function dot(array $array, string $prepend = ''): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            if (is_array($value) && $value !== []) {
                $result = array_merge($result, self::dot($value, $prepend . $key . '.'));
            } else {
                $result[$prepend . $key] = $value;
            }
        }
        return $result;
    }

    /**
     * Expand a dot-notation array back into a nested array.
     */
    public static function undot(array $array): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            self::set($result, $key, $value);
        }
        return $result;
    }

    /**
     * Is the array a list (sequential 0-based integer keys)?
     */
    public static function isList(array $array): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($array);
        }
        $i = 0;
        foreach ($array as $k => $_) {
            if ($k !== $i++) {
                return false;
            }
        }
        return true;
    }

    public static function isAssoc(array $array): bool
    {
        return !self::isList($array);
    }

    /**
     * Wrap a value in an array if it isn't one already.
     *
     * @param mixed $value
     */
    public static function wrap($value): array
    {
        if ($value === null) {
            return [];
        }
        return is_array($value) ? $value : [$value];
    }

    public static function collapse(array $array): array
    {
        $result = [];
        foreach ($array as $values) {
            if (self::accessible($values)) {
                $result[] = (array) $values;
            }
        }
        return array_merge([], ...$result);
    }

    /**
     * Determine whether the given key exists (array or ArrayAccess).
     *
     * @param array|\ArrayAccess $array
     * @param string|int $key
     */
    public static function exists($array, $key): bool
    {
        if ($array instanceof \ArrayAccess) {
            return $array->offsetExists($key);
        }
        return array_key_exists($key, $array);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function value($value)
    {
        return $value instanceof \Closure ? $value() : $value;
    }
}
