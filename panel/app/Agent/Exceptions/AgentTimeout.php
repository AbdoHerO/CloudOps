<?php

declare(strict_types=1);

namespace App\Agent\Exceptions;

/** No answer arrived within the client timeout. */
final class AgentTimeout extends AgentException {}
