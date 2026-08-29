<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The single source of truth for a field's conditional-logic rules. Used
 * server-side to decide visibility (and therefore whether a "required" field is
 * actually required on this submission); the small client script mirrors this
 * exact rule shape so show/hide is defined once, not twice.
 *
 * Beats WholesaleX two ways: the operator set is richer (contains / gt / lt /
 * empty / not_empty on top of is / not), and this runs on the server on submit,
 * not only as client JS.
 */
class ConditionalEvaluator
{
    public const OP_IS        = 'is';
    public const OP_NOT       = 'not';
    public const OP_CONTAINS  = 'contains';
    public const OP_GT        = 'gt';
    public const OP_LT        = 'lt';
    public const OP_EMPTY     = 'empty';
    public const OP_NOT_EMPTY = 'not_empty';

    /**
     * @return string[]
     */
    public static function operators(): array
    {
        return [
            self::OP_IS,
            self::OP_NOT,
            self::OP_CONTAINS,
            self::OP_GT,
            self::OP_LT,
            self::OP_EMPTY,
            self::OP_NOT_EMPTY,
        ];
    }

    /**
     * Is this field visible given the current values? A field with no (or
     * disabled) conditional is always visible. `action: show` reveals the field
     * when the rules match; `action: hide` conceals it when they match.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $values key => submitted value
     */
    public static function passes(array $field, array $values): bool
    {
        $conditional = isset($field['conditional']) && is_array($field['conditional'])
            ? $field['conditional']
            : null;

        if ($conditional === null || empty($conditional['enabled'])) {
            return true;
        }

        $matched = self::evaluate($conditional, $values);
        $action = ($conditional['action'] ?? 'show') === 'hide' ? 'hide' : 'show';

        return $action === 'hide' ? !$matched : $matched;
    }

    /**
     * Evaluate the rule set. An empty rule set matches (nothing to fail against).
     *
     * @param array<string, mixed> $conditional
     * @param array<string, mixed> $values
     */
    public static function evaluate(array $conditional, array $values): bool
    {
        $rules = isset($conditional['rules']) && is_array($conditional['rules']) ? $conditional['rules'] : [];

        if ($rules === []) {
            return true;
        }

        $any = ($conditional['match'] ?? 'all') === 'any';

        foreach ($rules as $rule) {
            $result = is_array($rule) ? self::evaluateRule($rule, $values) : false;

            if ($any && $result) {
                return true; // short-circuit: one match is enough
            }

            if (!$any && !$result) {
                return false; // short-circuit: one miss fails an "all"
            }
        }

        // "any" fell through with no match → false; "all" fell through with no
        // miss → true.
        return !$any;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $values
     */
    private static function evaluateRule(array $rule, array $values): bool
    {
        $field = (string) ($rule['field'] ?? '');
        $op = (string) ($rule['op'] ?? self::OP_IS);
        $expected = $rule['value'] ?? '';

        $actual = $values[$field] ?? '';
        $actualStr = self::toComparable($actual);
        $expectedStr = self::toComparable($expected);

        switch ($op) {
            case self::OP_IS:
                return self::equals($actual, $expected, $actualStr, $expectedStr);

            case self::OP_NOT:
                return !self::equals($actual, $expected, $actualStr, $expectedStr);

            case self::OP_CONTAINS:
                if (is_array($actual)) {
                    return in_array($expectedStr, array_map([self::class, 'toComparable'], $actual), true);
                }
                return $expectedStr !== '' && stripos($actualStr, $expectedStr) !== false;

            case self::OP_GT:
                return is_numeric($actualStr) && is_numeric($expectedStr) && (float) $actualStr > (float) $expectedStr;

            case self::OP_LT:
                return is_numeric($actualStr) && is_numeric($expectedStr) && (float) $actualStr < (float) $expectedStr;

            case self::OP_EMPTY:
                return self::isEmpty($actual);

            case self::OP_NOT_EMPTY:
                return !self::isEmpty($actual);

            default:
                return false;
        }
    }

    /**
     * Equality that treats a multi-value field as "contains this value".
     *
     * @param mixed $actual
     * @param mixed $expected
     */
    private static function equals($actual, $expected, string $actualStr, string $expectedStr): bool
    {
        if (is_array($actual)) {
            return in_array($expectedStr, array_map([self::class, 'toComparable'], $actual), true);
        }

        return $actualStr === $expectedStr;
    }

    /** @param mixed $value */
    private static function isEmpty($value): bool
    {
        if (is_array($value)) {
            return $value === [];
        }

        return $value === '' || $value === null || $value === false;
    }

    /**
     * Flatten a value to a string for comparison. Arrays collapse to their first
     * scalar only for scalar ops; array-aware ops handle arrays themselves.
     *
     * @param mixed $value
     */
    private static function toComparable($value): string
    {
        if (is_array($value)) {
            $first = reset($value);
            return is_scalar($first) ? (string) $first : '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
