<?php

namespace SoftminalB2B\Framework\Validation;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A rule-based request validator inspired by Laravel's validator.
 *
 * Usage:
 *   $v = Validator::make($data, [
 *       'email'    => 'required|email',
 *       'age'      => 'nullable|integer|min:18',
 *       'role'     => 'required|in:admin,editor',
 *       'password' => 'required|string|min:8|confirmed',
 *   ]);
 *   if ($v->fails()) { $errors = $v->errors(); }
 *   $clean = $v->validated();   // only the validated keys
 *
 * Rules are pipe-delimited strings or arrays. PHP 7.4 compatible.
 */
class Validator
{
    /** @var array<string, mixed> */
    private array $data;

    /** @var array<string, array<int, string>> */
    private array $rules;

    /** @var array<string, string> */
    private array $messages;

    /** @var array<string, array<int, string>> */
    private array $errors = [];

    private bool $validated = false;

    /** Whether the field currently being validated carries a numeric rule. */
    private bool $currentNumeric = false;

    public function __construct(array $data, array $rules, array $messages = [])
    {
        $this->data     = $data;
        $this->rules    = $this->normalizeRules($rules);
        $this->messages = $messages;
    }

    public static function make(array $data, array $rules, array $messages = []): self
    {
        return new self($data, $rules, $messages);
    }

    /**
     * @param array<string, string|array> $rules
     * @return array<string, array<int, string>>
     */
    private function normalizeRules(array $rules): array
    {
        $normalized = [];
        foreach ($rules as $field => $ruleset) {
            if (is_string($ruleset)) {
                $ruleset = $this->splitRules($ruleset);
            }
            $normalized[$field] = array_values(array_filter((array) $ruleset, function ($r) {
                return $r !== '' && $r !== null;
            }));
        }
        return $normalized;
    }

    /**
     * Split a pipe-delimited rule string, keeping a regex rule whole even when
     * its pattern contains "|" (e.g. "required|regex:/^(a|b)$/|max:5").
     *
     * @return array<int, string>
     */
    private function splitRules(string $ruleset): array
    {
        if (strpos($ruleset, 'regex:') === false) {
            return explode('|', $ruleset);
        }

        $rules = [];
        $rest = $ruleset;
        while ($rest !== '') {
            if (strpos($rest, 'regex:') === 0 && strlen($rest) > 6) {
                // The pattern runs to its closing delimiter (plus flags), which
                // must be followed by "|" or the end of the string.
                $delimiter = preg_quote($rest[6], '/');
                $pattern = '/^regex:' . $delimiter . '(?:\\\\.|[^\\\\' . $delimiter . '])*' . $delimiter . '[a-zA-Z]*(?=\||$)/s';
                if (preg_match($pattern, $rest, $match) === 1) {
                    $rules[] = $match[0];
                    $rest = (string) substr($rest, strlen($match[0]) + 1);
                    continue;
                }
            }

            $pos = strpos($rest, '|');
            if ($pos === false) {
                $rules[] = $rest;
                break;
            }
            $rules[] = substr($rest, 0, $pos);
            $rest = (string) substr($rest, $pos + 1);
        }

        return $rules;
    }

    public function passes(): bool
    {
        $this->run();
        return empty($this->errors);
    }

    public function fails(): bool
    {
        return !$this->passes();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function errors(): array
    {
        $this->run();
        return $this->errors;
    }

    public function firstError(): ?string
    {
        foreach ($this->errors() as $messages) {
            if (!empty($messages)) {
                return $messages[0];
            }
        }
        return null;
    }

    /**
     * Return only the fields that had rules and were present.
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        if ($this->fails()) {
            throw new ValidationException($this->errors); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is caught/handled by the controller layer, not rendered directly
        }

        $result = [];
        foreach (array_keys($this->rules) as $field) {
            if ($this->hasValue($field)) {
                $result[$field] = $this->getValue($field);
            }
        }
        return $result;
    }

    /**
     * Validate or throw a ValidationException.
     *
     * @return array<string, mixed>
     */
    public function validate(): array
    {
        return $this->validated();
    }

    private function run(): void
    {
        if ($this->validated) {
            return;
        }
        $this->validated = true;
        $this->errors = [];

        foreach ($this->rules as $field => $rules) {
            $ruleNames = array_map([$this, 'ruleName'], $rules);

            $isNullable = in_array('nullable', $ruleNames, true);
            $isSometimes = in_array('sometimes', $ruleNames, true);
            // min/max/size/between compare numerically only when the field is
            // declared numeric; otherwise a numeric-looking string ("1234") is
            // measured by length like any other string.
            $this->currentNumeric = (bool) array_intersect(['numeric', 'integer', 'int'], $ruleNames);
            $present = $this->hasValue($field);
            $value = $this->getValue($field);
            $isEmpty = $this->isEmpty($value);

            // "sometimes": skip entirely when the field is absent.
            if ($isSometimes && !$present) {
                continue;
            }

            // "nullable": if empty and not required, skip remaining rules.
            if ($isEmpty && $isNullable && !in_array('required', $ruleNames, true)) {
                continue;
            }

            foreach ($rules as $rule) {
                [$name, $params] = $this->parseRule($rule);
                if (in_array($name, ['nullable', 'sometimes'], true)) {
                    continue;
                }

                // Only "required"/"accepted"/"present"/"filled" run against an
                // empty value; other rules are skipped for empties so a blank
                // optional field passes.
                if ($isEmpty && !in_array($name, ['required', 'accepted', 'present', 'filled'], true)) {
                    continue;
                }

                if (!$this->validateRule($name, $field, $value, $params)) {
                    $this->addError($field, $name, $params);
                }
            }
        }
    }

    private function validateRule(string $rule, string $field, $value, array $params): bool
    {
        switch ($rule) {
            case 'required':
                return !$this->isEmpty($value);
            case 'present':
                return $this->hasValue($field);
            case 'filled':
                return !$this->hasValue($field) || !$this->isEmpty($value);
            case 'string':
                return is_string($value);
            case 'integer':
            case 'int':
                return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
            case 'numeric':
                return is_numeric($value);
            case 'boolean':
            case 'bool':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true);
            case 'array':
                return is_array($value);
            case 'email':
                return is_string($value) && (bool) is_email($value);
            case 'url':
                // Web/file-transfer schemes only: FILTER_VALIDATE_URL alone
                // also accepts javascript:// and similar.
                return is_string($value)
                    && filter_var($value, FILTER_VALIDATE_URL) !== false
                    && preg_match('#^(https?|ftps?)://#i', $value) === 1;
            case 'ip':
                return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false;
            case 'date':
                return $this->validateDate($value);
            case 'alpha':
                return is_string($value) && preg_match('/^[\pL\pM]+$/u', $value) === 1;
            case 'alpha_num':
                return is_string($value) && preg_match('/^[\pL\pM\pN]+$/u', $value) === 1;
            case 'alpha_dash':
                return is_string($value) && preg_match('/^[\pL\pM\pN_-]+$/u', $value) === 1;
            case 'accepted':
                return in_array($value, ['yes', 'on', 1, '1', true, 'true'], true);
            case 'min':
                return $this->getSize($value) >= (float) ($params[0] ?? 0);
            case 'max':
                return $this->getSize($value) <= (float) ($params[0] ?? 0);
            case 'size':
                return $this->getSize($value) === (float) ($params[0] ?? 0);
            case 'between':
                $size = $this->getSize($value);
                return $size >= (float) ($params[0] ?? 0) && $size <= (float) ($params[1] ?? 0);
            case 'digits':
                return is_string($value) || is_int($value)
                    ? preg_match('/^\d{' . (int) ($params[0] ?? 0) . '}$/', (string) $value) === 1
                    : false;
            case 'in':
                return is_scalar($value) && in_array((string) $value, array_map('strval', $params), true);
            case 'not_in':
                return !is_scalar($value) || !in_array((string) $value, array_map('strval', $params), true);
            case 'regex':
                return is_scalar($value) && @preg_match($params[0] ?? '//', (string) $value) === 1;
            case 'same':
                return $this->getValue($params[0] ?? '') === $value;
            case 'different':
                return $this->getValue($params[0] ?? '') !== $value;
            case 'confirmed':
                return $this->getValue($field . '_confirmation') === $value;
            case 'starts_with':
                return is_string($value) && $this->matchesAffix($value, $params, true);
            case 'ends_with':
                return is_string($value) && $this->matchesAffix($value, $params, false);
            default:
                // A mistyped rule ("requried") would otherwise validate
                // nothing and let the request through unchecked.
                throw new \InvalidArgumentException('Unknown validation rule: ' . esc_html($rule)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped with esc_html
        }
    }

    private function matchesAffix(string $value, array $needles, bool $start): bool
    {
        foreach ($needles as $needle) {
            if ($start && strpos($value, $needle) === 0) {
                return true;
            }
            if (!$start && substr($value, -strlen($needle)) === $needle) {
                return true;
            }
        }
        return false;
    }

    private function validateDate($value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }
        if (!is_string($value) || $value === '') {
            return false;
        }
        $ts = strtotime($value);
        return $ts !== false;
    }

    /**
     * The comparable "size" of a value: numeric value, string length, or count.
     */
    private function getSize($value): float
    {
        // Real numbers always compare by value; strings only when the field
        // is declared numeric (otherwise "1234" is a 4-character string).
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            if ($this->currentNumeric && is_numeric($value)) {
                return (float) $value;
            }
            return (float) mb_strlen($value);
        }
        if (is_array($value)) {
            return (float) count($value);
        }
        return 0.0;
    }

    private function parseRule(string $rule): array
    {
        if (strpos($rule, ':') === false) {
            return [$rule, []];
        }
        [$name, $paramString] = explode(':', $rule, 2);
        // regex may legitimately contain commas — keep it whole.
        if ($name === 'regex') {
            return [$name, [$paramString]];
        }
        return [$name, array_map('trim', explode(',', $paramString))];
    }

    private function ruleName(string $rule): string
    {
        return $this->parseRule($rule)[0];
    }

    private function hasValue(string $field): bool
    {
        return array_key_exists($field, $this->data);
    }

    private function getValue(string $field)
    {
        return $this->data[$field] ?? null;
    }

    private function isEmpty($value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_string($value)) {
            return trim($value) === '';
        }
        if (is_array($value)) {
            return count($value) === 0;
        }
        return false;
    }

    private function addError(string $field, string $rule, array $params): void
    {
        $custom = $this->messages[$field . '.' . $rule] ?? ($this->messages[$field] ?? null);
        $this->errors[$field][] = $custom ?? $this->defaultMessage($field, $rule, $params);
    }

    private function defaultMessage(string $field, string $rule, array $params): string
    {
        $label = str_replace('_', ' ', $field);
        switch ($rule) {
            case 'required':
                return "The {$label} field is required.";
            case 'email':
                return "The {$label} must be a valid email address.";
            case 'url':
                return "The {$label} must be a valid URL.";
            case 'integer':
            case 'int':
                return "The {$label} must be an integer.";
            case 'numeric':
                return "The {$label} must be a number.";
            case 'string':
                return "The {$label} must be a string.";
            case 'boolean':
            case 'bool':
                return "The {$label} field must be true or false.";
            case 'array':
                return "The {$label} must be an array.";
            case 'min':
                return "The {$label} must be at least {$params[0]}.";
            case 'max':
                return "The {$label} may not be greater than {$params[0]}.";
            case 'between':
                return "The {$label} must be between {$params[0]} and {$params[1]}.";
            case 'in':
                return "The selected {$label} is invalid.";
            case 'confirmed':
                return "The {$label} confirmation does not match.";
            case 'same':
                return "The {$label} and {$params[0]} must match.";
            case 'regex':
                return "The {$label} format is invalid.";
            case 'date':
                return "The {$label} is not a valid date.";
            default:
                return "The {$label} is invalid.";
        }
    }
}
