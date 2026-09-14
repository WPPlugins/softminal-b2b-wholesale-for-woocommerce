<?php

namespace SoftminalB2B\Framework\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A Laravel-style pipeline: pass an object through a series of "pipes" and end
 * with a destination callback.
 *
 * Each pipe is one of:
 *   - a callable(mixed $passable, callable $next)
 *   - an object/class-name exposing a method (default "handle") accepting
 *     ($passable, $next)
 *
 * PHP 7.4 compatible.
 */
class Pipeline
{
    /** @var mixed */
    private $passable;

    /** @var array<int, mixed> */
    private array $pipes = [];

    private string $method = 'handle';

    private ?Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container;
    }

    /**
     * @param mixed $passable
     */
    public function send($passable): self
    {
        $this->passable = $passable;
        return $this;
    }

    /**
     * @param array<int, mixed>|mixed $pipes
     */
    public function through($pipes): self
    {
        $this->pipes = is_array($pipes) ? $pipes : func_get_args();
        return $this;
    }

    public function via(string $method): self
    {
        $this->method = $method;
        return $this;
    }

    /**
     * Run the pipeline and return the destination's result.
     */
    public function then(callable $destination)
    {
        $pipeline = array_reduce(
            array_reverse($this->pipes),
            $this->carry(),
            function ($passable) use ($destination) {
                return $destination($passable);
            }
        );

        return $pipeline($this->passable);
    }

    /**
     * Convenience: run the pipeline and just return the passable.
     */
    public function thenReturn()
    {
        return $this->then(function ($passable) {
            return $passable;
        });
    }

    private function carry(): callable
    {
        return function ($stack, $pipe) {
            return function ($passable) use ($stack, $pipe) {
                if (is_callable($pipe)) {
                    return $pipe($passable, $stack);
                }

                $instance = is_object($pipe) ? $pipe : $this->resolve($pipe);

                if (!method_exists($instance, $this->method)) {
                    // A pipe with no matching method is a passthrough.
                    return $stack($passable);
                }

                return $instance->{$this->method}($passable, $stack);
            };
        };
    }

    private function resolve(string $pipe)
    {
        if ($this->container !== null) {
            return $this->container->make($pipe);
        }
        return new $pipe();
    }
}
