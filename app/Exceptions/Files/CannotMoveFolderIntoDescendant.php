<?php

namespace App\Exceptions\Files;

use App\Exceptions\BusinessRuleException;
use App\Models\Folder;

final class CannotMoveFolderIntoDescendant extends BusinessRuleException
{
    public static function forFolder(Folder $folder): self
    {
        return new self("Cannot move folder \"{$folder->name}\" into itself or its descendants.");
    }
}
