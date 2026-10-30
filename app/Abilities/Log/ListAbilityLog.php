<?php

namespace SoftminalB2B\Abilities\Log;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Audit;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Models\AbilityLog;

class ListAbilityLog extends Ability
{
    public function name(): string
    {
        return 'list-ability-log';
    }

    public function label(): string
    {
        return __('Read the AI activity log', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('The B2B Suite AI activity log, newest first: which tool ran, who ran it, through which channel, the outcome and a short summary. Use it to answer "what did you change yesterday?". Changes are recorded for every write; reads are recorded only while customer-data sharing is on. Personal details in logged inputs are masked unless customer-data sharing is on.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'ability' => ['type' => 'string', 'description' => 'Only this tool, e.g. b2b-suite/find-customers.'],
            'status'  => ['type' => 'string', 'enum' => ['ok', 'error', 'denied', 'dry_run', 'rate_limited', 'read']],
        ] + Schema::paginationInput());
    }

    public function outputSchema(): array
    {
        return Schema::listOutput([
            'type'       => 'object',
            'properties' => [
                'id'         => ['type' => 'integer'],
                'ability'    => ['type' => 'string'],
                'actor'      => ['type' => 'string'],
                'channel'    => ['type' => 'string'],
                'status'     => ['type' => 'string'],
                'summary'    => ['type' => 'string'],
                'input'      => ['type' => ['object', 'array', 'null']],
                'changes'    => ['type' => ['object', 'array', 'null']],
                'item_count' => ['type' => 'integer'],
                'created_at' => ['type' => 'string'],
            ],
        ]);
    }

    protected function execute(array $input)
    {
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(Schema::MAX_PER_PAGE, max(1, (int) ($input['per_page'] ?? 20)));
        $query   = AbilityLog::query();

        if (!empty($input['ability'])) {
            $query = $query->andWhere('ability', '=', sanitize_text_field((string) $input['ability']));
        }

        if (!empty($input['status'])) {
            $query = $query->andWhere('status', '=', (string) $input['status']);
        }

        $result = $query->orderBy('id', 'DESC')->paginate($perPage, $page);
        $pii    = $this->pii();

        $items = [];

        foreach ($result['data'] as $row) {
            $actor = $row->actor_id ? get_userdata((int) $row->actor_id) : null;
            $input = is_array($row->input) ? $row->input : null;
            $diff  = is_array($row->changes) ? $row->changes : null;

            $items[] = [
                'id'         => (int) $row->id,
                'ability'    => (string) $row->ability,
                'actor'      => $actor ? (string) $actor->display_name : '',
                'channel'    => (string) $row->channel,
                'status'     => (string) $row->status,
                'summary'    => (string) $row->output_summary,
                'input'      => $pii || $input === null ? $input : Audit::maskPii($input),
                'changes'    => $pii || $diff === null ? $diff : Audit::maskPii($diff),
                'item_count' => (int) $row->item_count,
                'created_at' => (string) $row->created_at,
            ];
        }

        return [
            'items'    => $items,
            'total'    => (int) $result['meta']['total'],
            'page'     => (int) $result['meta']['current_page'],
            'per_page' => (int) $result['meta']['per_page'],
        ];
    }
}
