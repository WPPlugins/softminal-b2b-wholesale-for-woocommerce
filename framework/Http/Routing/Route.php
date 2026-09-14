<?php

namespace SoftminalB2B\Framework\Http\Routing;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Group attributes chain fluently in any order, statically or on an instance:
 *
 *   Route::prefix('admin')->middleware(['can:manage_options'])->group(fn () => ...);
 *   Route::prefix('generator')->capability('upload_files')->middleware([RoleGate::class])->group(...);
 *
 * prefix()/middleware()/capability() are resolved through __callStatic/__call so
 * the same names work as the static entry point and as instance chain links.
 *
 * @method static static prefix(string $prefix)
 * @method static static middleware(string|array $middleware)
 * @method static static capability(string $capability)
 */
class Route
{
    private static $routes = [];
    private static $prefix = '';
    private static $middleware = [];
    private static $namespace = '';
    private static $lastRoute = null;

    /** name => ['method' => ..., 'endpoint' => ...] for URL generation. */
    private static $named = [];

    private $pendingPrefix = '';
    private $pendingMiddleware = [];

    public static function __callStatic($method, $arguments)
    {
        return (new static())->__call($method, $arguments);
    }

    public function __call($method, $arguments)
    {
        switch ($method) {
            case 'prefix':
                $prefix = trim((string) ($arguments[0] ?? ''), '/');
                if ($prefix !== '') {
                    $this->pendingPrefix .= '/' . $prefix;
                }
                return $this;

            case 'middleware':
                $middleware = $arguments[0] ?? [];
                $this->pendingMiddleware = array_merge(
                    $this->pendingMiddleware,
                    is_array($middleware) ? $middleware : [$middleware]
                );
                return $this;

            case 'capability':
                // Sugar for middleware('can:{capability}').
                $this->pendingMiddleware[] = 'can:' . (string) ($arguments[0] ?? '');
                return $this;
        }

        throw new \BadMethodCallException(
            'Call to undefined method ' . esc_html(static::class . '::' . $method) . '()'
        );
    }

    public function group(callable $callback)
    {
        $previousPrefix = self::$prefix;
        $previousMiddleware = self::$middleware;

        self::$prefix = $previousPrefix . $this->pendingPrefix;
        self::$middleware = array_merge($previousMiddleware, $this->pendingMiddleware);

        $callback();

        self::$prefix = $previousPrefix;
        self::$middleware = $previousMiddleware;

        return $this;
    }

    public static function get($endpoint, $controller)
    {
        return self::addRoute('GET', $endpoint, $controller);
    }

    public static function post($endpoint, $controller)
    {
        return self::addRoute('POST', $endpoint, $controller);
    }

    public static function put($endpoint, $controller)
    {
        return self::addRoute('PUT', $endpoint, $controller);
    }

    public static function patch($endpoint, $controller)
    {
        return self::addRoute('PATCH', $endpoint, $controller);
    }

    public static function delete($endpoint, $controller)
    {
        return self::addRoute('DELETE', $endpoint, $controller);
    }

    private static function addRoute($method, $endpoint, $controller, $params = [])
    {
        $endpoint = self::$prefix . '/' . trim($endpoint, '/');

        if (is_array($controller)) {
            $handler = $controller[0];
            $action = $controller[1];
        } else {
            $handler = $controller;
            $action = 'index';
        }

        if (self::$namespace) {
            $handler = self::$namespace . '\\' . $handler;
        }

        $parts = explode('/', $endpoint);
        $pattern = [];
        $parameters = [];

        foreach ($parts as $part) {
            if (strpos($part, '{') === 0 && strpos($part, '}') === strlen($part) - 1) {
                $paramName = trim($part, '{}');
                $parameterPattern = isset($params[$paramName]) ? $params[$paramName] : '(?P<' . $paramName . '>[^/]+)';
                $pattern[] = $parameterPattern;
                $parameters[] = $paramName;
            } else {
                $pattern[] = $part;
            }
        }

        $route = [
            'method' => $method,
            'endpoint' => $endpoint,
            'controller' => $handler,
            'action' => $action,
            'middleware' => self::$middleware,
            'parameters' => $parameters,
            'pattern' => implode('/', $pattern)
        ];

        self::$routes[] = $route;
        self::$lastRoute = &self::$routes[count(self::$routes) - 1];

        return new static();
    }

    public static function resource($controller)
    {
        self::get('', $controller);
        self::get('{id}', [$controller, 'show']);
        self::post('', [$controller, 'store']);
        self::put('{id}', [$controller, 'update']);
        self::delete('{id}', [$controller, 'destroy']);

        return new static();
    }

    public static function registerRoutes($namespace = null) {
        if ($namespace === null) {
            $namespace = defined('SMB2B__API_NAMESPACE')
                ? SMB2B__API_NAMESPACE
                : 'softminal-platform/v1';
        }
        if (empty(self::$routes)) {
            return;
        }

        foreach (self::$routes as $route) {
            $endpoint = $route['endpoint'];
            $method = $route['method'];

            if (!empty($route['parameters'])) {
                $pattern = isset($route['pattern']) ? $route['pattern'] : $endpoint;
            } else {
                $pattern = $endpoint;
            }

            register_rest_route($namespace, $pattern, [
                'methods' => $method,
                'callback' => function($request) use ($route) {
                    try {
                        // Resolve through the container so constructor
                        // dependencies are auto-wired; falls back to `new`.
                        $controller = class_exists(\SoftminalB2B\Framework\Foundation\Application::class)
                            ? \SoftminalB2B\Framework\Foundation\Application::getInstance()->make($route['controller'])
                            : new $route['controller']();
                        $action = $route['action'];
                        $params = $request->get_params();

                        return $controller->$action($request, $params);
                    } catch (\SoftminalB2B\Framework\Validation\ValidationException $e) {
                        // Rule-based validation failures become a structured 422.
                        return $e->toWpError();
                    } catch (\Exception $e) {
                        return new \WP_Error(
                            'api_error',
                            $e->getMessage(),
                            ['status' => 500]
                        );
                    }
                },
                'permission_callback' => function($request) use ($route) {
                    return self::handleMiddleware($request, $route);
                }
            ]);
        }
    }

    private static function handleMiddleware($request, $route)
    {
        $middlewares = $route['middleware'] ?? [];
        $isPublic = in_array('public', $middlewares, true);

        // Check if any class-based middleware handles auth (skip WP session check for those)
        $hasClassMiddleware = false;
        foreach ($middlewares as $mw) {
            if (is_string($mw) && $mw !== 'public' && strpos($mw, 'can:') !== 0) {
                $hasClassMiddleware = true;
                break;
            }
        }

        // Extract capability from 'can:capability' middleware (default: edit_posts)
        $capability = 'edit_posts';
        $hasExplicitCan = false;
        foreach ($middlewares as $mw) {
            if (is_string($mw) && strpos($mw, 'can:') === 0) {
                $capability = substr($mw, 4);
                $hasExplicitCan = true;
                break;
            }
        }

        // WordPress session + capability check. Skipped for public routes, and
        // for routes whose auth is fully delegated to a class middleware (no
        // explicit 'can:'). An explicit 'can:' is ALWAYS enforced, so
        // ['can:upload_files', RoleGate::class] means both must pass.
        if (!$isPublic && (!$hasClassMiddleware || $hasExplicitCan)) {
            if (!is_user_logged_in()) {
                return new WP_Error(
                    'rest_unauthorized',
                    'You must be logged in.',
                    ['status' => 401]
                );
            }

            if (!current_user_can($capability)) {
                return new WP_Error(
                    'rest_forbidden',
                    'Insufficient permissions.',
                    ['status' => 403]
                );
            }
        }

        // Run custom middleware classes (skip built-in flags)
        foreach ($middlewares as $middleware) {
            if (!is_string($middleware) || $middleware === 'public' || strpos($middleware, 'can:') === 0) {
                continue;
            }

            try {
                if (!class_exists($middleware)) {
                    continue;
                }

                $instance = new $middleware();
                if (method_exists($instance, 'handle')) {
                    $result = $instance->handle($request);
                    if ($result instanceof WP_Error) {
                        return $result;
                    }
                    if ($result !== true) {
                        return new WP_Error(
                            'middleware_failed',
                            'Access denied',
                            ['status' => 403]
                        );
                    }
                }
            } catch (\Exception $e) {
                return new WP_Error(
                    'server_error',
                    'Internal server error',
                    ['status' => 500]
                );
            }
        }

        return true;
    }

    public function withPolicy($policy)
    {
        if (self::$lastRoute) {
            self::$lastRoute['middleware'][] = $policy;
        }
        return $this;
    }

    /**
     * Assign a name to the most recently defined route, for URL generation.
     */
    public function name($name)
    {
        if (self::$lastRoute) {
            self::$lastRoute['name'] = $name;
            self::$named[$name] = [
                'method'   => self::$lastRoute['method'],
                'endpoint' => self::$lastRoute['endpoint'],
            ];
        }
        return $this;
    }

    /**
     * Whether a named route exists.
     */
    public static function has($name): bool
    {
        return isset(self::$named[$name]);
    }

    /**
     * Generate a full REST URL for a named route, substituting {param}s.
     *
     * @param string $name
     * @param array<string, mixed> $params
     * @return string Empty string when the name is unknown.
     */
    public static function route($name, array $params = []): string
    {
        if (!isset(self::$named[$name])) {
            return '';
        }

        $endpoint = self::$named[$name]['endpoint'];

        foreach ($params as $key => $value) {
            $endpoint = str_replace('{' . $key . '}', rawurlencode((string) $value), $endpoint);
        }

        $namespace = defined('SMB2B__API_NAMESPACE') ? SMB2B__API_NAMESPACE : 'softminal-platform/v1';

        // Any unreplaced {param} placeholders remain — the caller passed too few.
        return rest_url(trim($namespace, '/') . '/' . ltrim($endpoint, '/'));
    }

    public static function getNamedRoutes(): array
    {
        return self::$named;
    }

    public static function getRegisteredRoutes() {
        return self::$routes;
    }
}
