<?php

namespace SoftminalB2B\Framework\Contracts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Marker for middleware that establishes WHO the caller is (a JWT, a service
 * token, an API key…).
 *
 * Only middleware implementing this contract replaces the router's default
 * WordPress-session + capability check. Any other class middleware (rate
 * limiting, logging, role gates layered on top of the session) runs IN
 * ADDITION to that check, so listing one on a route can never make the route
 * public by accident.
 */
interface Authenticates extends Middleware
{
}
