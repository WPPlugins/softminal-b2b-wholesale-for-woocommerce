<?php

namespace SoftminalB2B\Framework\Http\Resources;

use SoftminalB2B\Framework\Support\Collection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wraps a list of items in a per-item JsonResource and renders them together,
 * optionally with pagination meta.
 *
 * PHP 7.4 compatible.
 */
class ResourceCollection implements \JsonSerializable
{
    /** @var iterable */
    private $resources;

    /** @var class-string<JsonResource> */
    private string $resourceClass;

    /** @var array<string, mixed> */
    private array $meta = [];

    public function __construct($resources, string $resourceClass)
    {
        $this->resources     = $resources;
        $this->resourceClass = $resourceClass;
    }

    /**
     * Attach arbitrary metadata (e.g. pagination) to the response.
     *
     * @param array<string, mixed> $meta
     */
    public function additional(array $meta): self
    {
        $this->meta = array_merge($this->meta, $meta);
        return $this;
    }

    /**
     * Accept the array returned by Model::paginate() and expose its meta.
     *
     * @param array{data: mixed, meta: array<string, mixed>} $paginated
     */
    public static function paginated(array $paginated, string $resourceClass): self
    {
        $collection = new self($paginated['data'] ?? [], $resourceClass);
        if (isset($paginated['meta'])) {
            $collection->additional(['meta' => $paginated['meta']]);
        }
        return $collection;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolve($request = null): array
    {
        $items = $this->resources;
        if ($items instanceof Collection) {
            $items = $items->all();
        }

        $result = [];
        foreach ($items as $item) {
            $resource = $item instanceof JsonResource ? $item : new $this->resourceClass($item);
            $result[] = $resource->resolve($request);
        }
        return $result;
    }

    public function response($request = null, int $status = 200): \WP_REST_Response
    {
        $payload = [
            'success' => true,
            'data'    => $this->resolve($request),
        ];
        if (!empty($this->meta)) {
            $payload = array_merge($payload, $this->meta);
        }
        return new \WP_REST_Response($payload, $status);
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        $data = ['data' => $this->resolve()];
        return empty($this->meta) ? $data : array_merge($data, $this->meta);
    }
}
