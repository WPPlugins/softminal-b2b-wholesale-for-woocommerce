<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Services\Settings;

/**
 * Base for incumbent importers (FEATURES H8). Each concrete importer only reads
 * its source and normalises it to the common shape below; all the writing —
 * idempotent, dry-run-aware — lives here, once, so both importers behave
 * identically and can never disagree about how a group or rule is created.
 *
 * The source is never written to (H8: "source-plugin data untouched"). The only
 * state we keep is a source→target id map, stored in an option, which makes a
 * re-run update rather than duplicate ("import is idempotent, safe to re-run").
 *
 * Normalised shape returned by collect():
 *   [
 *     'groups'   => [ ['source_id'=>string, 'name'=>string], ... ],
 *     'users'    => [ ['user_id'=>int, 'source_group_id'=>string, 'status'=>string], ... ],
 *     'rules'    => [ [
 *          'source_key'       => string,        // stable per-rule id for idempotency
 *          'source_group_id'  => string|null,   // '*' = all groups; null = customer/global
 *          'customer_id'      => int|null,      // for customer-scoped rules
 *          'scope'            => string,        // PriceRule scope
 *          'object_id'        => int,
 *          'type'             => string,        // PriceRule type
 *          'value'            => float,
 *          'min_qty'          => int,
 *       ], ... ],
 *     'warnings' => [ string, ... ],
 *   ]
 */
abstract class SourceImporter
{
    private const MAP_OPTION = 'import_map';

    /** @var array<string, array<string, array<string, int>>>|null */
    private static $map = null;

    abstract public function slug(): string;

    abstract public function label(): string;

    /**
     * Whether the source plugin's data is present to import (checked without the
     * plugin needing to be active — we read its stored data, not its code).
     */
    abstract public function isPresent(): bool;

    /**
     * @return array<string, mixed>
     */
    abstract public function collect(): array;

    /**
     * Preview (dry run) — collect and count, write nothing.
     */
    public function preview(): ImportReport
    {
        return $this->apply($this->collect(), false);
    }

    /**
     * Import for real.
     */
    public function run(): ImportReport
    {
        $report = $this->apply($this->collect(), true);

        // Prices changed wholesale; drop caches so the store reflects the import.
        do_action('smb2b_pricing_data_changed');

        return $report;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function apply(array $data, bool $commit): ImportReport
    {
        $report = new ImportReport();
        $report->committed = $commit;

        foreach ((array) ($data['warnings'] ?? []) as $warning) {
            $report->warn((string) $warning);
        }

        $groupIdBySource = $this->applyGroups((array) ($data['groups'] ?? []), $commit, $report);
        $this->applyUsers((array) ($data['users'] ?? []), $groupIdBySource, $commit, $report);
        $this->applyRules((array) ($data['rules'] ?? []), $groupIdBySource, $commit, $report);

        return $report;
    }

    /**
     * @param array<int, array{source_id:string, name:string}> $groups
     * @return array<string, int> source_id => our group id
     */
    private function applyGroups(array $groups, bool $commit, ImportReport $report): array
    {
        $out = [];

        foreach ($groups as $group) {
            $sourceId = (string) $group['source_id'];
            $existing = $this->mappedId('groups', $sourceId);

            if ($existing && Group::find($existing)) {
                $out[$sourceId] = $existing;
                $report->skipped('groups');
                continue;
            }

            if (!$commit) {
                $out[$sourceId] = 0; // placeholder so rules can still be previewed
                $report->created('groups');
                continue;
            }

            $model = Group::create([
                'name'     => (string) $group['name'],
                'slug'     => Group::uniqueSlug((string) $group['name']),
                'settings' => ['_import_source' => $this->slug() . ':' . $sourceId],
            ]);

            $out[$sourceId] = (int) $model->id;
            $this->remember('groups', $sourceId, (int) $model->id);
            $report->created('groups');
        }

        return $out;
    }

    /**
     * @param array<int, array{user_id:int, source_group_id:string, status:string}> $users
     * @param array<string, int>                                                    $groupIdBySource
     */
    private function applyUsers(array $users, array $groupIdBySource, bool $commit, ImportReport $report): void
    {
        foreach ($users as $user) {
            $userId  = (int) $user['user_id'];
            $groupId = $groupIdBySource[(string) $user['source_group_id']] ?? 0;

            if ($userId <= 0 || !get_userdata($userId)) {
                $report->skipped('users');
                continue;
            }

            if (!$commit) {
                $report->created('users');
                continue;
            }

            if ($groupId > 0) {
                Group::assignUser($userId, $groupId);
            }

            $status = ($user['status'] ?? 'approved') === 'pending'
                ? Applicant::STATUS_PENDING
                : Applicant::STATUS_APPROVED;
            update_user_meta($userId, Applicant::META_STATUS, $status);

            $report->created('users');
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param array<string, int>               $groupIdBySource
     */
    private function applyRules(array $rules, array $groupIdBySource, bool $commit, ImportReport $report): void
    {
        foreach ($rules as $rule) {
            // Expand an "everyone" rule into one rule per imported group.
            $sourceGroup = $rule['source_group_id'] ?? null;

            if ($sourceGroup === '*') {
                foreach (array_keys($groupIdBySource) as $sid) {
                    $this->applyOneRule($rule, (string) $sid, $groupIdBySource, $commit, $report);
                }
                continue;
            }

            $this->applyOneRule($rule, $sourceGroup, $groupIdBySource, $commit, $report);
        }
    }

    /**
     * @param array<string, mixed> $rule
     * @param string|null          $sourceGroup
     * @param array<string, int>   $groupIdBySource
     */
    private function applyOneRule(array $rule, $sourceGroup, array $groupIdBySource, bool $commit, ImportReport $report): void
    {
        $groupId = null;

        if ($sourceGroup !== null && $sourceGroup !== '') {
            $groupId = $groupIdBySource[(string) $sourceGroup] ?? 0;

            if ($groupId === 0 && $commit) {
                // Group wasn't imported (e.g. skipped) — can't attach the rule.
                $report->skipped('rules');
                return;
            }
        }

        $mapKey   = (string) $rule['source_key'] . ($sourceGroup !== null ? ':' . $sourceGroup : '');
        $existing = $this->mappedId('rules', $mapKey);

        if ($existing && PriceRule::find($existing)) {
            if ($commit) {
                $model = PriceRule::find($existing);
                $model->type     = (string) $rule['type'];
                $model->value    = (float) $rule['value'];
                $model->min_qty  = max(1, (int) $rule['min_qty']);
                $model->save();
            }
            $report->updated('rules');
            return;
        }

        if (!$commit) {
            $report->created('rules');
            return;
        }

        $model = PriceRule::create([
            'group_id'  => $groupId ?: null,
            'scope'     => (string) $rule['scope'],
            'object_id' => (int) ($rule['customer_id'] ?? $rule['object_id'] ?? 0),
            'type'      => (string) $rule['type'],
            'value'     => (float) $rule['value'],
            'min_qty'   => max(1, (int) ($rule['min_qty'] ?? 1)),
            'active'    => 1,
        ]);

        $this->remember('rules', $mapKey, (int) $model->id);
        $report->created('rules');
    }

    // ------------------------------------------------------------- id mapping

    protected function mappedId(string $entity, string $sourceId): int
    {
        $map = self::map();

        return (int) ($map[$this->slug()][$entity][$sourceId] ?? 0);
    }

    protected function remember(string $entity, string $sourceId, int $ourId): void
    {
        $map = self::map();
        $map[$this->slug()][$entity][$sourceId] = $ourId;
        self::$map = $map;
        Settings::set(self::MAP_OPTION, $map);
    }

    /**
     * @return array<string, array<string, array<string, int>>>
     */
    private static function map(): array
    {
        if (self::$map === null) {
            $raw = Settings::get(self::MAP_OPTION, []);
            self::$map = is_array($raw) ? $raw : [];
        }

        return self::$map;
    }

    public static function flushMap(): void
    {
        self::$map = null;
    }
}
