<?php

declare(strict_types=1);

namespace App\Agent\Exceptions;

/** The agent socket could not be reached or written to. */
final class AgentUnavailable extends AgentException {}
