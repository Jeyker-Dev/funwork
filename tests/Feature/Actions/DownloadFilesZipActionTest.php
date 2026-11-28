<?php

use App\Actions\Files\DownloadFilesZipAction;
use App\Data\Files\FileSelectionData;
use App\Exceptions\Files\FolderNotFound;
use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\ProjectFileUnavailable;
use App\Models\Folder;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

test('generates zip with selected files and folders', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $folder = Folder::factory()->create([
        'project_id' => $project->id,
        'name' => 'MyFolder',
    ]);

    $file1 = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'file1.txt',
        'file_path' => 'files/file1.txt',
    ]);
    Storage::disk('local')->put('files/file1.txt', 'file 1 content');

    $file2 = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'folder_id' => $folder->id,
        'name' => 'file2.txt',
        'file_path' => 'files/file2.txt',
    ]);
    Storage::disk('local')->put('files/file2.txt', 'file 2 content');

    $action = app(DownloadFilesZipAction::class);

    $response = $action($project, FileSelectionData::fromIds(['file_'.$file1->id, 'folder_'.$folder->id]));

    expect($response)->toBeInstanceOf(BinaryFileResponse::class);

    $zipPath = $response->getFile()->getPathname();
    expect(file_exists($zipPath))->toBeTrue();

    $zip = new ZipArchive;
    $zip->open($zipPath);

    expect($zip->numFiles)->toBe(3)
        ->and($zip->getFromName('file1.txt'))->toBe('file 1 content')
        ->and($zip->getFromName('MyFolder/file2.txt'))->toBe('file 2 content');

    $zip->close();
});

test('delegates single-file selection to direct file download', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'single.txt',
        'file_path' => 'files/single.txt',
    ]);
    Storage::disk('local')->put('files/single.txt', 'single content');

    $response = app(DownloadFilesZipAction::class)($project, FileSelectionData::forSingleFile($file->id));

    expect($response)->toBeInstanceOf(BinaryFileResponse::class)
        ->and(file_get_contents($response->getFile()->getPathname()))->toBe('single content');
});

test('throws ProjectFileUnavailable if a requested single file is missing', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file1 = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'missing.txt',
        'file_path' => 'files/missing.txt',
    ]);

    app(DownloadFilesZipAction::class)($project, FileSelectionData::forSingleFile($file1->id));
})->throws(ProjectFileUnavailable::class, 'The requested file "missing.txt" is unavailable.');

test('throws ProjectFileUnavailable and removes temp zip when an archive file is missing', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $present = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'present.txt',
        'file_path' => 'files/present.txt',
    ]);
    Storage::disk('local')->put('files/present.txt', 'present');

    $missing = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'missing.txt',
        'file_path' => 'files/missing.txt',
    ]);

    expect(fn () => app(DownloadFilesZipAction::class)(
        $project,
        FileSelectionData::fromIds(['file_'.$present->id, 'file_'.$missing->id]),
    ))->toThrow(ProjectFileUnavailable::class, 'One or more requested files are unavailable.');

    expect(Storage::disk('local')->files('temp'))->toBe([]);
});

test('throws ProjectFileNotFound and FolderNotFound for items outside the project', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $otherProject = Project::factory()->create();
    $otherFile = ProjectFile::factory()->create(['project_id' => $otherProject->id]);
    $otherFolder = Folder::factory()->create(['project_id' => $otherProject->id]);

    $this->actingAs($project->owner);

    expect(fn () => app(DownloadFilesZipAction::class)($project, FileSelectionData::forSingleFile($otherFile->id)))
        ->toThrow(ProjectFileNotFound::class);

    expect(fn () => app(DownloadFilesZipAction::class)($project, FileSelectionData::forSingleFolder($otherFolder->id)))
        ->toThrow(FolderNotFound::class);
});

test('stages s3 files into zip archive and cleans up the staging directory', function () {
    config()->set('filesystems.disks.s3.driver', 's3');
    Storage::fake('local');
    Storage::fake('s3');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file1 = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'remote-one.txt',
        'disk' => 's3',
        'file_path' => 'projects/remote-one.txt',
    ]);
    $file2 = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'remote-two.txt',
        'disk' => 's3',
        'file_path' => 'projects/remote-two.txt',
    ]);
    Storage::disk('s3')->put('projects/remote-one.txt', 'remote 1');
    Storage::disk('s3')->put('projects/remote-two.txt', 'remote 2');

    $response = app(DownloadFilesZipAction::class)(
        $project,
        FileSelectionData::fromIds(['file_'.$file1->id, 'file_'.$file2->id]),
    );

    expect($response)->toBeInstanceOf(BinaryFileResponse::class);

    $zip = new ZipArchive;
    $zip->open($response->getFile()->getPathname());

    expect($zip->getFromName('remote-one.txt'))->toBe('remote 1')
        ->and($zip->getFromName('remote-two.txt'))->toBe('remote 2');

    $zip->close();

    expect(Storage::disk('local')->directories('temp'))->toBe([]);
});
