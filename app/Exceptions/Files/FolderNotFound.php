<?php

namespace App\Exceptions\Files;

use App\Exceptions\BusinessRuleException;
use App\Models\Project;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FolderNotFound extends BusinessRuleException
{
    public static function inProject(int $folderId, Project $project): self
    {
        return new self("Folder [{$folderId}] was not found in project [{$project->id}].");
    }

    public function render(Request $request): Response
    {
        return $request->expectsJson()
            ? response()->json(['message' => $this->getMessage()], Response::HTTP_NOT_FOUND)
            : response('', Response::HTTP_NOT_FOUND);
    }
}
