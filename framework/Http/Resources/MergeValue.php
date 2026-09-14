<?php

namespace SoftminalB2B\Framework\Http\Resources;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Marker returned by JsonResource::mergeWhen(). Its fields are spliced into the
 * parent array at resolve time rather than nested under a numeric key.
 */
class MergeValue
{
    /** @var array<string, mixed> */
    public array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }
}
