<?php

use App\Actions\Files\MoveSelectionAction;
use App\Data\Files\FileSelectionData;
use App\Exceptions\Files\CannotMoveFolderIntoDescendant;
use App\Exceptions\Files\FolderNotFound;
use App\Exceptions\Files\ProjectFileNotFound;
use App\Exceptions\Files\SameDestinationFolder;
use App\Models\Folder;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('moves files and folders to a target folder', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $sourceFolder = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);
    $targetFolder = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'folder_id' => $sourceFolder->id,
        'created_by' => $user->id,
        'name' => 'file1.txt',
    ]);

    $folder = Folder::factory()->create([
        'project_id' => $project->id,
        'parent_id' => $sourceFolder->id,
        'created_by' => $user->id,
        'name' => 'Subfolder',
    ]);

    app(MoveSelectionAction::class)(
        $project,
        FileSelectionData::fromIds(['file_'.$file->id, 'folder_'.$folder->id]),
        $targetFolder->id,
    );

    expect($file->fresh()->folder_id)->toBe($targetFolder->id)
        ->and($folder->fresh()->parent_id)->toBe($targetFolder->id);
});

it('prevents moving to the same directory', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $folder = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);

    $file = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'folder_id' => $folder->id,
        'created_by' => $user->id,
    ]);

    expect(fn () => app(MoveSelectionAction::class)($project, FileSelectionData::forSingleFile($file->id), $folder->id))
        ->toThrow(SameDestinationFolder::class);
});

it('prevents moving a folder into itself or its descendants', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $parent = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);
    $child = Folder::factory()->create(['project_id' => $project->id, 'parent_id' => $parent->id, 'created_by' => $user->id]);
    $grandchild = Folder::factory()->create(['project_id' => $project->id, 'parent_id' => $child->id, 'created_by' => $user->id]);

    $action = app(MoveSelectionAction::class);

    expect(fn () => $action($project, FileSelectionData::forSingleFolder($parent->id), $parent->id))
        ->toThrow(CannotMoveFolderIntoDescendant::class);

    expect(fn () => $action($project, FileSelectionData::forSingleFolder($parent->id), $child->id))
        ->toThrow(CannotMoveFolderIntoDescendant::class);

    expect(fn () => $action($project, FileSelectionData::forSingleFolder($parent->id), $grandchild->id))
        ->toThrow(CannotMoveFolderIntoDescendant::class);
});

it('throws domain not-found exceptions when target or selected items do not belong to the project', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $otherProject = Project::factory()->create();

    $otherFile = ProjectFile::factory()->create(['project_id' => $otherProject->id]);
    $otherFolder = Folder::factory()->create(['project_id' => $otherProject->id]);
    $ownFile = ProjectFile::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);

    $action = app(MoveSelectionAction::class);

    expect(fn () => $action($project, FileSelectionData::forSingleFile($ownFile->id), $otherFolder->id))
        ->toThrow(FolderNotFound::class);

    expect(fn () => $action($project, FileSelectionData::forSingleFile($otherFile->id), null))
        ->toThrow(ProjectFileNotFound::class);
});

it('auto-renames items on collision', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $sourceFolder = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);
    $targetFolder = Folder::factory()->create(['project_id' => $project->id, 'created_by' => $user->id]);

    ProjectFile::factory()->create([
        'project_id' => $project->id,
        'folder_id' => $targetFolder->id,
        'created_by' => $user->id,
        'name' => 'document.txt',
    ]);
    Folder::factory()->create([
        'project_id' => $project->id,
        'parent_id' => $targetFolder->id,
        'created_by' => $user->id,
        'name' => 'Subfolder',
    ]);

    $movingFile = ProjectFile::factory()->create([
        'project_id' => $project->id,
        'folder_id' => $sourceFolder->id,
        'created_by' => $user->id,
        'name' => 'document.txt',
    ]);
    $movingFolder = Folder::factory()->create([
        'project_id' => $project->id,
        'parent_id' => $sourceFolder->id,
        'created_by' => $user->id,
        'name' => 'Subfolder',
    ]);

    app(MoveSelectionAction::class)(
        $project,
        FileSelectionData::fromIds(['file_'.$movingFile->id, 'folder_'.$movingFolder->id]),
        $targetFolder->id,
    );

    expect($movingFile->fresh()->name)->toBe('document (1).txt')
        ->and($movingFolder->fresh()->name)->toBe('Subfolder (1)');
});
