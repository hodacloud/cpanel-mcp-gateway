<?php

declare(strict_types=1);

namespace App\Filesystem;

/** Thrown when a path does not exist. Message is safe to show to clients. */
final class NotFound extends \RuntimeException
{
}
