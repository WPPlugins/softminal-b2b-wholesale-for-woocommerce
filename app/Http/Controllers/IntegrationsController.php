<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\Registry;

/**
 * Read-only detection state for Settings → Integrations. The toggles
 * themselves save through the shared settings endpoint like every other
 * setting; this only tells the screen what is installed and what it means.
 */
class IntegrationsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        return $this->success(['integrations' => Registry::status()]);
    }
}
