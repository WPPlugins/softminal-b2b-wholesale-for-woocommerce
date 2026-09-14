<?php

namespace SoftminalB2B\Models;

use SoftminalB2B\Framework\Database\Model as FrameworkModel;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Base model for the B2B suite.
 *
 * Thin subclass of the shared Softminal Framework model (Eloquent-like query
 * builder, casts, relationships, version-bump object caching). All B2B models
 * extend this so plugin-wide model behaviour can be added in one place without
 * touching the generated framework/ copy.
 *
 * Query-builder note (inherited): Model::where() is STATIC and starts a fresh
 * query — chain andWhere()/orWhere() for the 2nd+ condition, never ->where().
 */
abstract class Model extends FrameworkModel
{
}
