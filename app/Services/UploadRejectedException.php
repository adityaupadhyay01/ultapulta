<?php

namespace App\Services;

/**
 * A file operation was refused for a reason the user can act on
 * (missing folder, type mismatch, version conflict, ...).
 *
 * The message is safe to show to the user as-is.
 */
class UploadRejectedException extends \RuntimeException
{
}
