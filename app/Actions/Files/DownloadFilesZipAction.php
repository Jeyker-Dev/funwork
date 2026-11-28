<?php

namespace App\Actions\Files;

use App\Data\Files\FileSelectionData;
use App\Exceptions\Files\FolderNotFound;
use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\ProjectFileUnavailable;
use App\Models\Folder;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

class DownloadFilesZipAction
{
    private const string LOCAL_DISK = 'local';

    private const string TEMP_DIRECTORY = 'temp';

    public function __construct(
        private readonly DownloadProjectFileAction $downloadProjectFile,
    ) {}

    /**
     * @throws FolderNotFound
     * @throws ProjectFileNotFound
     * @throws ProjectFileUnavailable
     */
    public function __invoke(Project $project, FileSelectionData $selection): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('view', $project);

        if ($selection->isSingleFile()) {
            return ($this->downloadProjectFile)($project, (int) $selection->singleFileId());
        }

        $zipPath = $this->createZipArchive($project, $selection);

        return response()->download($zipPath)->deleteFileAfterSend(true);
    }

    private function createZipArchive(Project $project, FileSelectionData $selection): string
    {
        return $this->withZipArchive(function (ZipArchive $zip, string $stagingDir) use ($project, $selection): void {
            foreach ($selection->fileIds as $fileId) {
                $file = $this->resolveFile($project, $fileId);
                $this->addFileToZip($zip, $file, $file->name, $stagingDir);
            }

            foreach ($selection->folderIds as $folderId) {
                $folder = $this->resolveFolder($project, $folderId);
                $this->addFolderToZip($zip, $folder, $folder->name.'/', $stagingDir);
            }
        });
    }

    /**
     * @param  callable(ZipArchive, string): void  $populate
     */
    private function withZipArchive(callable $populate): string
    {
        $localDisk = Storage::disk(self::LOCAL_DISK);
        $localDisk->makeDirectory(self::TEMP_DIRECTORY);

        $token = (string) Str::uuid();
        $zipRelativePath = self::TEMP_DIRECTORY."/download_{$token}.zip";
        $stagingDir = self::TEMP_DIRECTORY."/staging_{$token}";
        $zipPath = $localDisk->path($zipRelativePath);

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create ZIP archive at [{$zipPath}].");
        }

        try {
            $populate($zip, $stagingDir);
            $zip->close();
        } catch (Throwable $exception) {
            $zip->close();
            $localDisk->delete($zipRelativePath);

            throw $exception;
        } finally {
            $localDisk->deleteDirectory($stagingDir);
        }

        return $zipPath;
    }

    private function resolveFile(Project $project, int $fileId): ProjectFile
    {
        $file = $project->files()->find($fileId)
            ?? throw ProjectFileNotFound::inProject($fileId, $project);

        Gate::authorize('view', $file);

        return $file;
    }

    private function resolveFolder(Project $project, int $folderId): Folder
    {
        $folder = $project->folders()->find($folderId)
            ?? throw FolderNotFound::inProject($folderId, $project);

        Gate::authorize('view', $folder);

        return $folder;
    }

    private function addFileToZip(ZipArchive $zip, ProjectFile $file, string $archivePath, string $stagingDir): void
    {
        $disk = Storage::disk($file->disk);

        if (! $disk->exists($file->file_path)) {
            throw ProjectFileUnavailable::forArchive();
        }

        $localPath = $file->isStoredOnS3()
            ? $this->stageRemoteFile($file, $stagingDir)
            : $disk->path($file->file_path);

        $zip->addFile($localPath, $archivePath);
    }

    private function addFolderToZip(ZipArchive $zip, Folder $folder, string $currentPath, string $stagingDir): void
    {
        $zip->addEmptyDir($currentPath);
        $folder->loadMissing(['files', 'children']);

        foreach ($folder->files as $file) {
            Gate::authorize('view', $file);
            $this->addFileToZip($zip, $file, $currentPath.$file->name, $stagingDir);
        }

        foreach ($folder->children as $childFolder) {
            Gate::authorize('view', $childFolder);
            $this->addFolderToZip($zip, $childFolder, $currentPath.$childFolder->name.'/', $stagingDir);
        }
    }

    private function stageRemoteFile(ProjectFile $file, string $stagingDir): string
    {
        $stagedRelativePath = $stagingDir.'/'.Str::uuid();

        Storage::disk(self::LOCAL_DISK)->put(
            $stagedRelativePath,
            Storage::disk($file->disk)->readStream($file->file_path),
        );

        return Storage::disk(self::LOCAL_DISK)->path($stagedRelativePath);
    }
}
