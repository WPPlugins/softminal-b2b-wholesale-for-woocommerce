<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Accumulates what an import did (or would do, in a dry run) so the admin sees
 * an honest preview before committing and a summary after: counts per entity,
 * plus every warning about something that could not be mapped cleanly (H8
 * acceptance — "report of anything unmappable").
 */
class ImportReport
{
    public bool $committed = false;

    /** @var array<string, array{created:int, updated:int, skipped:int}> */
    private array $entities = [];

    /** @var array<int, string> */
    private array $warnings = [];

    public function created(string $entity): void
    {
        $this->bump($entity, 'created');
    }

    public function updated(string $entity): void
    {
        $this->bump($entity, 'updated');
    }

    public function skipped(string $entity): void
    {
        $this->bump($entity, 'skipped');
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    private function bump(string $entity, string $key): void
    {
        if (!isset($this->entities[$entity])) {
            $this->entities[$entity] = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        }

        $this->entities[$entity][$key]++;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'committed' => $this->committed,
            'entities'  => $this->entities,
            'warnings'  => $this->warnings,
        ];
    }
}
