<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One row of AI Connect's audit log (DB 1.10.0): an ability call that wrote,
 * previewed, was refused, or — while PII mode is on — read customer data.
 *
 * @property int         $id
 * @property string      $ability
 * @property int         $actor_id
 * @property string|null $connection_uuid
 * @property string      $channel
 * @property string      $status
 * @property array|null  $input
 * @property string|null $output_summary
 * @property array|null  $changes
 * @property int         $item_count
 * @property int         $duration_ms
 * @property string      $created_at
 */
class AbilityLog extends Model
{
    protected $table = 'ability_log';

    // Insert-only, with created_at and no updated_at — stamped in save(), as
    // Message does.
    protected $timestamps = false;

    protected $fillable = [
        'ability',
        'actor_id',
        'connection_uuid',
        'channel',
        'status',
        'input',
        'output_summary',
        'changes',
        'item_count',
        'duration_ms',
        'created_at',
    ];

    protected $casts = [
        'input'   => 'json',
        'changes' => 'json',
    ];

    public const STATUS_OK           = 'ok';
    public const STATUS_ERROR        = 'error';
    public const STATUS_DENIED       = 'denied';
    public const STATUS_DRY_RUN      = 'dry_run';
    public const STATUS_RATE_LIMITED = 'rate_limited';
    public const STATUS_READ         = 'read';

    public function save(): bool
    {
        if (empty($this->attributes['id']) && empty($this->attributes['created_at'])) {
            $this->attributes['created_at'] = current_time('mysql');
        }

        return parent::save();
    }
}
