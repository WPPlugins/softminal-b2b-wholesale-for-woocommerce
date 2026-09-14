<?php

namespace SoftminalB2B\Framework\Http\Resources;

use SoftminalB2B\Framework\Database\Model;
use SoftminalB2B\Framework\Support\Collection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Transforms a single model (or array) into a consistent API response shape.
 *
 * Extend and implement toArray():
 *
 *   class UserResource extends JsonResource {
 *       public function toArray($request = null): array {
 *           return [
 *               'id'    => $this->id,
 *               'name'  => $this->name,
 *               'email' => $this->when($this->isAdmin(), $this->email),
 *           ];
 *       }
 *   }
 *
 *   return UserResource::make($user)->response();
 *
 * PHP 7.4 compatible.
 */
abstract class JsonResource implements \JsonSerializable
{
    /** The underlying model/array being transformed. */
    protected $resource;

    /** Sentinel returned by when()/mergeWhen() to signal "omit this key". */
    protected const MISSING = "\0__missing__\0";

    public function __construct($resource)
    {
        $this->resource = $resource;
    }

    public static function make($resource): self
    {
        return new static($resource);
    }

    /**
     * Wrap a list/collection of resources.
     */
    public static function collection($resources): ResourceCollection
    {
        return new ResourceCollection($resources, static::class);
    }

    /**
     * Define the transformed array. Receives the current request when available.
     *
     * @param mixed $request
     * @return array<string, mixed>
     */
    abstract public function toArray($request = null): array;

    /**
     * Resolve to a plain array, stripping any omitted (MISSING) keys.
     *
     * @return array<string, mixed>
     */
    public function resolve($request = null): array
    {
        return $this->filterMissing($this->toArray($request));
    }

    /**
     * Build a WP_REST_Response with the standard { success, data } envelope.
     */
    public function response($request = null, int $status = 200): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'success' => true,
            'data'    => $this->resolve($request),
        ], $status);
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return $this->resolve();
    }

    /**
     * Include a value only when a condition holds; otherwise omit the key.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function when(bool $condition, $value, $default = null)
    {
        if ($condition) {
            return $value instanceof \Closure ? $value() : $value;
        }
        if (func_num_args() === 3) {
            return $default instanceof \Closure ? $default() : $default;
        }
        return self::MISSING;
    }

    /**
     * Merge extra fields into the parent array only when a condition holds.
     *
     *   return ['id' => $this->id, $this->mergeWhen($isAdmin, ['email' => ...])];
     *
     * @param array<string, mixed> $values
     * @return MergeValue|string
     */
    protected function mergeWhen(bool $condition, array $values)
    {
        return $condition ? new MergeValue($values) : self::MISSING;
    }

    /**
     * Read an attribute off the wrapped resource transparently.
     */
    public function __get($key)
    {
        if ($this->resource instanceof Model) {
            return $this->resource->{$key};
        }
        if (is_array($this->resource)) {
            return $this->resource[$key] ?? null;
        }
        if (is_object($this->resource)) {
            return $this->resource->{$key} ?? null;
        }
        return null;
    }

    public function __isset($key)
    {
        if (is_array($this->resource)) {
            return isset($this->resource[$key]);
        }
        if (is_object($this->resource)) {
            return isset($this->resource->{$key});
        }
        return false;
    }

    /**
     * Recursively drop MISSING sentinels and flatten mergeWhen() arrays.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function filterMissing(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if ($value === self::MISSING) {
                continue;
            }
            // mergeWhen(): splice the fields into this level instead of nesting.
            if ($value instanceof MergeValue) {
                foreach ($this->filterMissing($value->data) as $mergeKey => $mergeValue) {
                    $result[$mergeKey] = $mergeValue;
                }
                continue;
            }
            if (is_array($value)) {
                $result[$key] = $this->filterMissing($value);
                continue;
            }
            if ($value instanceof JsonResource) {
                $result[$key] = $value->resolve();
                continue;
            }
            if ($value instanceof Collection) {
                $result[$key] = $value->toArray();
                continue;
            }
            $result[$key] = $value;
        }
        return $result;
    }
}
