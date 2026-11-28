<?php

namespace App\Actions\Files;

use App\Data\Files\FileSelectionData;
use App\Models\Folder;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteSelectionAction
{
    public function __invoke(Project $project, FileSelectionData $selection): void
    {
        Gate::authorize('view', $project);

        DB::transaction(function () use ($project, $selection): void {
            foreach ($selection->fileIds as $fileId) {
                $file = $project->files()->find($fileId);

                if ($file !== null) {
                    $this->deleteFile($file);
                }
            }

            foreach ($selection->folderIds as $folderId) {
                $folder = $project->folders()->find($folderId);

                if ($folder !== null) {
                    $this->deleteFolder($folder);
                }
            }
        });
    }

    private function deleteFile(ProjectFile $file): void
    {
        Gate::authorize('delete', $file);

        $file->delete();
    }

    private function deleteFolder(Folder $folder): void
    {
        Gate::authorize('delete', $folder);
        $folder->loadMissing(['files', 'children']);

        foreach ($folder->files as $file) {
            $this->deleteFile($file);
        }

        foreach ($folder->children as $childFolder) {
            $this->deleteFolder($childFolder);
        }

        $folder->delete();
    }
}
