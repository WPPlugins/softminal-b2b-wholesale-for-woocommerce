<?php

namespace SoftminalB2B\Models;

use SoftminalB2B\Framework\Database\Model as FrameworkModel;

if (!defined('ABSPATH')) {
    exit;
}

abstract class Model extends FrameworkModel
{
    /**
     * Every live row. The framework's all() selects the whole table without
     * its soft-delete scope, so a model with $softDeletes would hand back
     * trashed rows (Group::all() listing trashed groups). Route those models
     * through the query builder, which applies the scope; the rest keep the
     * framework's cached path.
     */
    public static function all()
    {
        $instance = new static(); // @phpstan-ignore new.static (every model is constructed without arguments)

        if (!$instance->softDeletes) {
            return parent::all();
        }

        return static::query()->get();
    }
}
