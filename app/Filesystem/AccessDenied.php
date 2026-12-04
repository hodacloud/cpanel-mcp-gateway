<?php

declare(strict_types=1);

namespace App\Filesystem;

/** Thrown when a request violates path or permission policy. Message is safe to show to clients. */
class AccessDenied extends \RuntimeException
{
}
