<?php

declare(strict_types=1);

namespace App\Agent\Exceptions;

use RuntimeException;

/**
 * Base class of every agent failure. Messages never contain request parameters.
 */
abstract class AgentException extends RuntimeException {}
