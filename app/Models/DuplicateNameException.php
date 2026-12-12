<?php

namespace App\Models;

/**
 * Thrown when a file or folder name is already taken by a live (non-deleted)
 * item in the same folder. Raised either by the application's pre-check or
 * by the database's uk_files_live_name unique key when two requests race.
 */
class DuplicateNameException extends \RuntimeException
{
}
