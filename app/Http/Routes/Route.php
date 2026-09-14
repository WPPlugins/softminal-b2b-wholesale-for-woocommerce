<?php

namespace SoftminalB2B\Http\Routes;

use SoftminalB2B\Framework\Http\Routing\Route as FrameworkRoute;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * DEPRECATED back-compat alias for the route DSL.
 *
 * The B2B suite migrated its routing to the shared Softminal Framework
 * (SoftminalB2B\Framework\Http\Routing\Route). This subclass is kept only so
 * add-ons that were compiled against the old class — the Pro add-on and the
 * Dokan bridge — keep registering their routes without a synchronised release.
 *
 * It is a pure subclass: the framework Route holds its route registry, prefix
 * and middleware stacks in `private static` properties accessed via `self::`,
 * so every inherited method operates on that single shared registry. Routes
 * added through this alias therefore land in the same registry the framework
 * router registers on `rest_api_init` — identical behaviour to calling the
 * framework Route directly.
 *
 * New code MUST use SoftminalB2B\Framework\Http\Routing\Route. This alias will
 * be removed once no add-on references it.
 *
 * @deprecated Use SoftminalB2B\Framework\Http\Routing\Route instead.
 */
class Route extends FrameworkRoute
{
}
