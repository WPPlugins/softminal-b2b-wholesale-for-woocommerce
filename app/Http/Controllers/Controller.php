<?php

namespace SoftminalB2B\Http\Controllers;

use SoftminalB2B\Framework\Http\Controller as FrameworkController;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Base controller for the B2B suite.
 *
 * Thin subclass of the shared Softminal Framework controller. Inherits the
 * response helpers (response/success/error/notFound), type-based input
 * sanitisation (validate()) and rule-based validation (validated()/validator()).
 * B2B controllers extend this so shared controller behaviour lives in one place.
 */
abstract class Controller extends FrameworkController
{
}
