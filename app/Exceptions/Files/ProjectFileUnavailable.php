<?php

namespace App\Exceptions\Files;

use App\Exceptions\BusinessRuleException;
use App\Models\ProjectFile;

final class ProjectFileUnavailable extends BusinessRuleException
{
    public static function forFile(ProjectFile $file): self
    {
        return new self("The requested file \"{$file->name}\" is unavailable.");
    }

    public static function forArchive(): self
    {
        return new self('One or more requested files are unavailable.');
    }
}
