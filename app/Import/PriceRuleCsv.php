<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;

/**
 * Price rules as CSV (roadmap G7): export every live rule in readable columns,
 * and import the same format back, preview first.
 *
 * Columns: id, group (slug), applies_to, target, type, value, min_qty,
 * max_qty, priority, active, starts_on, ends_on. `target` is a product SKU
 * (or numeric id), a category or tag slug, or a customer email, and empty for
 * store-wide rules. "Customer prices" are the `customer` rows.
 *
 * Import never deletes: rules missing from the file are left alone. A row
 * with an id updates that rule only when it still targets the same thing, so
 * a file from another site can't overwrite unrelated rules. Every row goes
 * through PriceRule::validate(), the validator the admin API and AI Connect
 * use. Vendor rules belong to the Dokan bridge and are neither exported nor
 * imported.
 */
class PriceRuleCsv
{
    public const COLUMNS = [
        'id', 'group', 'applies_to', 'target', 'type', 'value',
        'min_qty', 'max_qty', 'priority', 'active', 'starts_on', 'ends_on',
    ];

    /** Largest accepted file, in bytes, and most data rows per import. */
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS  = 5000;

    /**
     * Every live, non-vendor rule as CSV text (UTF-8 with a BOM, so Excel
     * opens accents correctly).
     */
    public static function export(): string
    {
        $groups = [];
        foreach (Group::all() as $group) {
            $groups[(int) $group->id] = (string) $group->slug;
        }

        $rows = [self::COLUMNS];

        foreach (PriceRule::query()->orderBy('id', 'ASC')->get() as $rule) {
            $scope = (string) $rule->scope;

            if ($scope === PriceRule::SCOPE_VENDOR) {
                continue;
            }

            $rows[] = [
                (int) $rule->id,
                $rule->group_id ? ($groups[(int) $rule->group_id] ?? '') : '',
                $scope,
                self::targetFor($scope, (int) $rule->object_id),
                (string) $rule->type,
                self::number((float) $rule->value),
                $rule->min_qty !== null ? (int) $rule->min_qty : '',
                $rule->max_qty !== null ? (int) $rule->max_qty : '',
                (int) $rule->priority,
                $rule->active ? 'yes' : 'no',
                (string) ($rule->starts_on ?? ''),
                (string) ($rule->ends_on ?? ''),
            ];
        }

        $out = "\xEF\xBB\xBF";

        foreach ($rows as $row) {
            $out .= implode(',', array_map([self::class, 'cell'], $row)) . "\r\n";
        }

        return $out;
    }

    /**
     * Check (and, when $commit, apply) a CSV. Returns counts and every
     * problem row with its line number, in the shape the Safe-Preview
     * screens already show.
     *
     * @return array{committed: bool, created: int, updated: int, unchanged: int, errors: array<int, array{line: int, message: string}>}
     */
    public static function import(string $csv, bool $commit): array
    {
        $result = ['committed' => $commit, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => []];

        if (strlen($csv) > self::MAX_BYTES) {
            $result['errors'][] = ['line' => 0, 'message' => __('The file is larger than 2 MB. Split it into smaller files.', 'softminal-b2b-wholesale-for-woocommerce')];
            return $result;
        }

        $rows = self::parse($csv);

        if (!$rows) {
            $result['errors'][] = ['line' => 0, 'message' => __('The file is empty.', 'softminal-b2b-wholesale-for-woocommerce')];
            return $result;
        }

        $header = array_map(static fn ($h) => strtolower(trim((string) $h)), array_shift($rows));

        foreach (['applies_to', 'type', 'value'] as $required) {
            if (!in_array($required, $header, true)) {
                $result['errors'][] = ['line' => 1, 'message' => sprintf(
                    /* translators: %s: a CSV column name */
                    __('The header row is missing the “%s” column. Start from an exported file.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $required
                )];
                return $result;
            }
        }

        if (count($rows) > self::MAX_ROWS) {
            $result['errors'][] = ['line' => 0, 'message' => sprintf(
                /* translators: %d: the row limit */
                __('The file has more than %d rows. Split it into smaller files.', 'softminal-b2b-wholesale-for-woocommerce'),
                self::MAX_ROWS
            )];
            return $result;
        }

        $groups = [];
        foreach (Group::all() as $group) {
            $groups[strtolower((string) $group->slug)] = (int) $group->id;
            $groups[strtolower((string) $group->name)] = $groups[strtolower((string) $group->name)] ?? (int) $group->id;
        }

        $changed = false;

        foreach ($rows as $i => $values) {
            $line = $i + 2; // 1-based, after the header

            if (count(array_filter($values, static fn ($v) => trim((string) $v) !== '')) === 0) {
                continue; // a blank line
            }

            $row     = self::assoc($header, $values);
            $outcome = self::importRow($row, $groups, $commit);

            if (isset($outcome['error'])) {
                $result['errors'][] = ['line' => $line, 'message' => $outcome['error']];
                continue;
            }

            $result[$outcome['ok']]++;
            $changed = $changed || $outcome['ok'] !== 'unchanged';
        }

        if ($commit && $changed) {
            do_action('smb2b_pricing_data_changed');
        }

        return $result;
    }

    /**
     * @param array<string, string>  $row
     * @param array<string, int>     $groups slug or name (lowercase) => id
     * @return array{ok: string}|array{error: string} ok is created / updated / unchanged
     */
    private static function importRow(array $row, array $groups, bool $commit): array
    {
        $outcome = self::checkRow($row, $groups, $commit);

        return in_array($outcome, ['created', 'updated', 'unchanged'], true) ? ['ok' => $outcome] : ['error' => $outcome];
    }

    /**
     * @param array<string, string> $row
     * @param array<string, int>    $groups
     * @return string created / updated / unchanged, or an error message
     */
    private static function checkRow(array $row, array $groups, bool $commit): string
    {
        $scope = strtolower(trim($row['applies_to'] ?? ''));

        if ($scope === PriceRule::SCOPE_VENDOR) {
            return __('Vendor rules can’t be imported here. Vendors manage them in their Dokan dashboard.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $groupKey = strtolower(trim($row['group'] ?? ''));
        $groupId  = null;

        if ($scope !== PriceRule::SCOPE_CUSTOMER) {
            if ($groupKey === '' || !isset($groups[$groupKey])) {
                return $groupKey === ''
                    ? __('Add the customer group (its slug) in the “group” column.', 'softminal-b2b-wholesale-for-woocommerce')
                    : sprintf(
                        /* translators: %s: the group named in the CSV */
                        __('There is no customer group “%s”. Create it first or use an existing group’s slug.', 'softminal-b2b-wholesale-for-woocommerce'),
                        $groupKey
                    );
            }

            $groupId = $groups[$groupKey];
        }

        $target   = trim($row['target'] ?? '');
        $objectId = self::resolveTarget($scope, $target);
        $rowId    = (int) trim($row['id'] ?? '');

        // A rule whose product, term or customer was deleted exports its raw
        // id. Re-importing that row for the same rule must not fail.
        if (is_string($objectId) && $rowId > 0 && ctype_digit($target)) {
            $own = PriceRule::find($rowId);

            if ($own && (string) $own->scope === $scope && (int) $own->object_id === (int) $target) {
                $objectId = (int) $target;
            }
        }

        if (is_string($objectId)) {
            return $objectId;
        }

        $input = [
            'scope'     => $scope,
            'type'      => strtolower(trim($row['type'] ?? '')),
            'value'     => trim($row['value'] ?? ''),
            'group_id'  => $groupId,
            'object_id' => $objectId,
            'min_qty'   => trim($row['min_qty'] ?? ''),
            'max_qty'   => trim($row['max_qty'] ?? '') === '' ? null : trim($row['max_qty']),
            'priority'  => trim($row['priority'] ?? '') === '' ? 0 : (int) $row['priority'],
            'active'    => self::boolCell($row['active'] ?? ''),
        ];

        if (array_key_exists('starts_on', $row) || array_key_exists('ends_on', $row)) {
            $input['starts_on'] = trim($row['starts_on'] ?? '');
            $input['ends_on']   = trim($row['ends_on'] ?? '');
        }

        $attributes = PriceRule::validate($input);

        if (is_string($attributes)) {
            return $attributes;
        }

        $id = (int) trim($row['id'] ?? '');

        if ($id > 0) {
            $existing = PriceRule::find($id);

            // Only update the rule this row was exported from: same kind of
            // target, same target. Anything else is a different rule.
            if (!$existing
                || (string) $existing->scope !== $attributes['scope']
                || (int) $existing->object_id !== (int) $attributes['object_id']
                || ($attributes['scope'] !== PriceRule::SCOPE_CUSTOMER && (int) $existing->group_id !== (int) $attributes['group_id'])
            ) {
                return sprintf(
                    /* translators: %d: rule id */
                    __('Rule %d doesn’t exist here or targets something else. Clear the “id” cell to add this row as a new rule.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $id
                );
            }

            if (!self::differs($existing, $attributes)) {
                return 'unchanged';
            }

            if ($commit) {
                PriceRule::update($id, $attributes);
            }

            return 'updated';
        }

        if ($commit) {
            PriceRule::create($attributes);
        }

        return 'created';
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function differs(PriceRule $rule, array $attributes): bool
    {
        foreach ($attributes as $key => $value) {
            $current = $rule->{$key};

            if (in_array($key, ['value'], true)) {
                if (abs((float) $current - (float) $value) > 0.00001) {
                    return true;
                }
                continue;
            }

            if ((string) ($current ?? '') !== (string) ($value ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The object id for a target cell, or an error message.
     *
     * @return int|string
     */
    private static function resolveTarget(string $scope, string $target)
    {
        switch ($scope) {
            case PriceRule::SCOPE_GLOBAL:
                return 0;

            case PriceRule::SCOPE_PRODUCT:
                // SKU first: an all-digit SKU must not be read as an id.
                $id = $target !== '' ? (int) wc_get_product_id_by_sku($target) : 0;
                if ($id <= 0 && ctype_digit($target)) {
                    $id = (int) $target;
                }

                return $id > 0 && wc_get_product($id)
                    ? $id
                    /* translators: %s: SKU or id from the CSV */
                    : sprintf(__('No product with the SKU or id “%s”.', 'softminal-b2b-wholesale-for-woocommerce'), $target);

            case PriceRule::SCOPE_CATEGORY:
            case PriceRule::SCOPE_TAG:
                $taxonomy = $scope === PriceRule::SCOPE_CATEGORY ? 'product_cat' : 'product_tag';
                $term     = $target !== '' ? get_term_by('slug', sanitize_title($target), $taxonomy) : false;
                if ((!$term || is_wp_error($term)) && ctype_digit($target)) {
                    $term = get_term((int) $target, $taxonomy);
                }

                return $term && !is_wp_error($term)
                    ? (int) $term->term_id
                    /* translators: %s: category or tag from the CSV */
                    : sprintf(__('No category or tag “%s”.', 'softminal-b2b-wholesale-for-woocommerce'), $target);

            case PriceRule::SCOPE_CUSTOMER:
                $user = is_email($target) ? get_user_by('email', $target) : (ctype_digit($target) ? get_user_by('id', (int) $target) : false);

                return $user
                    ? (int) $user->ID
                    /* translators: %s: email from the CSV */
                    : sprintf(__('No customer with the email “%s”.', 'softminal-b2b-wholesale-for-woocommerce'), $target);
        }

        return __('“applies_to” must be global, product, category, tag or customer.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    private static function targetFor(string $scope, int $objectId): string
    {
        switch ($scope) {
            case PriceRule::SCOPE_PRODUCT:
                $product = $objectId ? wc_get_product($objectId) : null;
                return $product ? ((string) $product->get_sku() !== '' ? (string) $product->get_sku() : (string) $objectId) : (string) $objectId;
            case PriceRule::SCOPE_CATEGORY:
            case PriceRule::SCOPE_TAG:
                $term = $objectId ? get_term($objectId, $scope === PriceRule::SCOPE_CATEGORY ? 'product_cat' : 'product_tag') : null;
                return $term && !is_wp_error($term) ? (string) $term->slug : (string) $objectId;
            case PriceRule::SCOPE_CUSTOMER:
                $user = $objectId ? get_userdata($objectId) : false;
                return $user ? (string) $user->user_email : (string) $objectId;
        }

        return '';
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $csv = str_replace(["\r\n", "\r"], "\n", $csv);

        // Excel in some locales saves with semicolons; pick whichever the
        // header row uses.
        $firstLine = strtok($csv, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        // An in-memory CSV reader: handles quoted cells with commas and line
        // breaks, and never touches the filesystem.
        $file = new \SplTempFileObject();
        $file->fwrite($csv);
        $file->rewind();
        $file->setFlags(\SplFileObject::READ_CSV);
        $file->setCsvControl($delimiter, '"', '\\');

        $rows = [];

        foreach ($file as $values) {
            // A blank line stays as an empty row, so reported line numbers
            // match the file; the importer skips empty rows.
            $rows[] = is_array($values) && $values !== [null]
                ? array_map(static fn ($v) => self::uncell((string) $v), $values)
                : [];
        }

        // The newline that ends the last row reads as one more blank line.
        while ($rows && end($rows) === []) {
            array_pop($rows);
        }

        return $rows;
    }

    /**
     * @param array<int, string> $header
     * @param array<int, string> $values
     * @return array<string, string>
     */
    private static function assoc(array $header, array $values): array
    {
        $row = [];

        foreach ($header as $i => $key) {
            if ($key !== '') {
                $row[$key] = (string) ($values[$i] ?? '');
            }
        }

        return $row;
    }

    private static function boolCell(string $value): int
    {
        $value = strtolower(trim($value));

        return in_array($value, ['no', 'n', '0', 'false', 'off', 'paused'], true) ? 0 : 1;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }

    /**
     * One CSV cell. Text that a spreadsheet would run as a formula gets a
     * leading apostrophe (CSV injection), then the cell is quoted if needed.
     *
     * @param mixed $value
     */
    private static function cell($value): string
    {
        $value = (string) $value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($value)) {
            $value = "'" . $value;
        }

        if (preg_match('/[",\r\n;]/', $value)) {
            $value = '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /** Undo the export's formula guard on the way back in. */
    private static function uncell(string $value): string
    {
        return (strlen($value) > 1 && $value[0] === "'" && in_array($value[1], ['=', '+', '-', '@'], true)) ? substr($value, 1) : $value;
    }
}
