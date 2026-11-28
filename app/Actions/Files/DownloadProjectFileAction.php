<?php

namespace App\Actions\Files;

use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\ProjectFileUnavailable;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadProjectFileAction
{
    private const int TEMPORARY_URL_TTL_MINUTES = 60;

    /**
     * @throws ProjectFileNotFound
     * @throws ProjectFileUnavailable
     */
    public function __invoke(Project $project, int $fileId): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('view', $project);

        $file = $project->files()->find($fileId)
            ?? throw ProjectFileNotFound::inProject($fileId, $project);

        Gate::authorize('view', $file);

        $disk = Storage::disk($file->disk);

        if (! $disk->exists($file->file_path)) {
            throw ProjectFileUnavailable::forFile($file);
        }

        if ($file->isStoredOnS3()) {
            $url = $disk->temporaryUrl(
                $file->file_path,
                now()->addMinutes(self::TEMPORARY_URL_TTL_MINUTES),
                ['ResponseContentDisposition' => 'attachment; filename="'.$file->name.'"'],
            );

            return redirect()->to($url);
        }

        return response()->download($disk->path($file->file_path), $file->name);
    }
}
