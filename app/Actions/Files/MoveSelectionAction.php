<?php

namespace App\Actions\Files;

use App\Data\Files\FileSelectionData;
use App\Exceptions\Files\CannotMoveFolderIntoDescendant;
use App\Exceptions\Files\FolderNotFound;
use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\SameDestinationFolder;
use App\Models\Folder;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MoveSelectionAction
{
    /**
     * @throws CannotMoveFolderIntoDescendant
     * @throws FolderNotFound
     * @throws ProjectFileNotFound
     * @throws SameDestinationFolder
     */
    public function __invoke(Project $project, FileSelectionData $selection, ?int $targetFolderId): void
    {
        Gate::authorize('view', $project);

        DB::transaction(function () use ($project, $selection, $targetFolderId): void {
            $targetFolder = $this->resolveTargetFolder($project, $targetFolderId);

            foreach ($selection->fileIds as $fileId) {
                $this->moveFile($project, $fileId, $targetFolder);
            }

            foreach ($selection->folderIds as $folderId) {
                $this->moveFolder($project, $folderId, $targetFolder);
            }
        });
    }

    private function resolveTargetFolder(Project $project, ?int $targetFolderId): ?Folder
    {
        if ($targetFolderId === null) {
            return null;
        }

        $targetFolder = $project->folders()->find($targetFolderId)
            ?? throw FolderNotFound::inProject($targetFolderId, $project);

        Gate::authorize('view', $targetFolder);

        return $targetFolder;
    }

    private function moveFile(Project $project, int $fileId, ?Folder $targetFolder): void
    {
        $file = $project->files()->find($fileId)
            ?? throw ProjectFileNotFound::inProject($fileId, $project);

        Gate::authorize('update', $file);

        $occupiedNames = $project->files()
            ->where('folder_id', $targetFolder?->id)
            ->pluck('name')
            ->all();

        $uniqueName = $this->nextAvailableName(
            $occupiedNames,
            pathinfo($file->name, PATHINFO_FILENAME),
            pathinfo($file->name, PATHINFO_EXTENSION),
        );

        $file->moveTo($targetFolder, $uniqueName);
    }

    private function moveFolder(Project $project, int $folderId, ?Folder $targetFolder): void
    {
        $folder = $project->folders()->find($folderId)
            ?? throw FolderNotFound::inProject($folderId, $project);

        Gate::authorize('update', $folder);

        $occupiedNames = $project->folders()
            ->where('parent_id', $targetFolder?->id)
            ->pluck('name')
            ->all();

        $uniqueName = $this->nextAvailableName($occupiedNames, $folder->name);

        $folder->moveTo($targetFolder, $uniqueName);
    }

    /**
     * @param  list<string>  $occupiedNames
     */
    private function nextAvailableName(array $occupiedNames, string $baseName, string $extension = ''): string
    {
        $occupied = array_flip($occupiedNames);
        $suffix = $extension !== '' ? ".{$extension}" : '';
        $candidate = "{$baseName}{$suffix}";
        $counter = 1;

        while (isset($occupied[$candidate])) {
            $candidate = "{$baseName} ({$counter}){$suffix}";
            $counter++;
        }

        return $candidate;
    }
}
