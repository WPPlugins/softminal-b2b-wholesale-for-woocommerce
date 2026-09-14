<?php

namespace SoftminalB2B\Framework\Contracts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Contract for HTTP middleware.
 *
 * A middleware inspects (and may short-circuit) an incoming REST request.
 * Returning true lets the request continue; returning a WP_Error rejects it.
 *
 * Existing middleware classes already follow this shape, so implementing this
 * interface is opt-in and non-breaking.
 */
interface Middleware
{
    /**
     * @param  \WP_REST_Request $request
     * @return true|\WP_Error    True to pass, WP_Error to reject.
     */
    public function handle(\WP_REST_Request $request);
}
