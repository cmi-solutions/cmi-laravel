<?php

declare(strict_types=1);

namespace CMI\Exceptions;

use Throwable;

/**
 * Implemented by every exception the package throws: catch (CMIException $e) catches them all.
 */
interface CMIException extends Throwable
{
}
