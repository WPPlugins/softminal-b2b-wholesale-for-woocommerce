<?php

namespace SoftminalB2B\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A single line in a conversation ([[project-messaging-feature]]).
 *
 * author_type is 'buyer', 'shop', or 'system'. A system message (user_id 0)
 * records an event — a status change, a convert-to-quote — straight into the
 * thread, so the read cursors on the conversation cover events as well as chat
 * and the thread doubles as a negotiation audit trail.
 *
 * @property int    $id
 * @property int    $conversation_id
 * @property int    $user_id     Author; 0 for a system line.
 * @property string $author_type buyer|shop|system
 * @property string $body
 * @property string $created_at
 */
class Message extends Model
{
    protected $table = 'messages';

    // messages is insert-only — a line is never edited, so the table has a
    // created_at column but no updated_at. The framework model's automatic
    // timestamps write BOTH columns, so we keep $timestamps off and stamp
    // created_at ourselves on insert (see save()).
    protected $timestamps = false;

    // created_at is fillable so the value save() stamps (and the original
    // timestamp the phase-B backfill copies) survives the fillable filter in
    // the framework insert — without it the column falls back to its
    // 0000-00-00 default. updated_at is deliberately absent: insert-only table.
    protected $fillable = [
        'conversation_id',
        'user_id',
        'author_type',
        'body',
        'created_at',
    ];

    public const AUTHOR_BUYER  = 'buyer';
    public const AUTHOR_SHOP   = 'shop';
    public const AUTHOR_SYSTEM = 'system';

    /**
     * Stamp created_at on insert. The messages table has no updated_at column,
     * so we cannot use the framework's $timestamps handling (which writes both).
     */
    public function save(): bool
    {
        if (empty($this->attributes['id']) && empty($this->attributes['created_at'])) {
            $this->attributes['created_at'] = current_time('mysql');
        }

        return parent::save();
    }
}
