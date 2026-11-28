<?php

use App\Actions\Files\DownloadProjectFileAction;
use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\ProjectFileUnavailable;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

it('downloads a file stored on a local-driver disk', function (string $disk) {
    Storage::fake($disk);

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'report.txt',
        'disk' => $disk,
        'file_path' => 'files/report.txt',
    ]);
    Storage::disk($disk)->put('files/report.txt', 'hello report');

    $response = app(DownloadProjectFileAction::class)($project, $file->id);

    expect($response)->toBeInstanceOf(BinaryFileResponse::class)
        ->and(file_get_contents($response->getFile()->getPathname()))->toBe('hello report');
})->with([
    'local disk' => 'local',
    'public disk' => 'public',
]);

it('redirects to a temporary download url when the disk uses the s3 driver', function () {
    config()->set('filesystems.disks.s3.driver', 's3');
    Storage::fake('s3');
    Storage::disk('s3')->buildTemporaryUrlsUsing(
        fn (string $path, $expiration, array $options): string => 'https://s3.example.test/'.$path.'?disposition='.urlencode($options['ResponseContentDisposition'] ?? ''),
    );

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'deck.pdf',
        'disk' => 's3',
        'file_path' => 'projects/deck.pdf',
    ]);
    Storage::disk('s3')->put('projects/deck.pdf', 'pdf-bytes');

    $response = app(DownloadProjectFileAction::class)($project, $file->id);

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toContain('https://s3.example.test/projects/deck.pdf')
        ->and($response->getTargetUrl())->toContain('deck.pdf');
});

it('throws ProjectFileNotFound when the file does not belong to the project', function () {
    Exceptions::fake();

    $project = Project::factory()->create();
    $otherProject = Project::factory()->create();
    $otherFile = ProjectFile::factory()->create(['project_id' => $otherProject->id]);

    $this->actingAs($project->owner);

    expect(fn () => app(DownloadProjectFileAction::class)($project, $otherFile->id))
        ->toThrow(ProjectFileNotFound::class);

    report(ProjectFileNotFound::inProject($otherFile->id, $project));
    Exceptions::assertNotReported(ProjectFileNotFound::class);
});

it('throws ProjectFileUnavailable when the physical file is missing from storage', function () {
    Exceptions::fake();
    Storage::fake('local');

    $project = Project::factory()->create();
    $this->actingAs($project->owner);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'name' => 'missing.txt',
        'disk' => 'local',
        'file_path' => 'files/missing.txt',
    ]);

    expect(fn () => app(DownloadProjectFileAction::class)($project, $file->id))
        ->toThrow(ProjectFileUnavailable::class, 'The requested file "missing.txt" is unavailable.');

    report(ProjectFileUnavailable::forFile($file));
    Exceptions::assertNotReported(ProjectFileUnavailable::class);
});

it('forbids another user from downloading a project file', function () {
    Storage::fake('local');

    $project = Project::factory()->create();
    $otherUser = User::factory()->create();
    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'disk' => 'local',
        'file_path' => 'files/secret.txt',
    ]);
    Storage::disk('local')->put('files/secret.txt', 'secret');

    $this->actingAs($otherUser);

    expect(fn () => app(DownloadProjectFileAction::class)($project, $file->id))
        ->toThrow(AuthorizationException::class);
});
