<?php

use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\NotebookExportController;
use App\Http\Controllers\ProjectFilePreviewController;
use App\Http\Middleware\RememberLastVisitedProject;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', static function (): RedirectResponse {
    if (Auth::check()) {
        return redirect(route('projects'));
    }

    return redirect(route('login'));
});

// Public: Google's OAuth consent screen links here.
Route::view('/privacy', 'privacy')->name('privacy');

Route::middleware(['auth', 'verified', RememberLastVisitedProject::class])->group(function () {
    Route::livewire('/projects', 'pages::projects.index')->name('projects');
    Route::livewire('/whats-new', 'pages::whats-new')->name('whats-new');
    Route::livewire('/notifications', 'pages::notifications.index')->name('notifications.index');

    Route::livewire('projects/{project}', 'pages::projects.show')
        ->can('view', 'project')
        ->name('projects.show');

    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('google.callback');

    Route::get('/projects/{project}/notebooks/{notebook}/export', NotebookExportController::class)
        ->scopeBindings()
        ->can('view', 'project')
        ->can('view', 'notebook')
        ->name('project.notebooks.export');

    Route::livewire('/projects/{project}/inbox', 'pages::projects.inbox')
        ->can('view', 'project')
        ->name('project.inbox');

    Route::livewire('/projects/{project}/tasks', 'pages::projects.tasks.index')
        ->name('project.tasks')
        ->can('view', 'project');

    Route::get('/projects/{project}/tasks/{task}', static function (Project $project, Task $task): RedirectResponse {
        return redirect()->route('project.tasks', ['project' => $project, 'task' => $task->id]);
    })
        ->name('show.task')
        ->scopeBindings()
        ->can('view', 'project')
        ->can('view', 'task');

    Route::livewire('/projects/{project}/tasks/{task}/runs/{run}', 'pages::projects.tasks.runs.show')
        ->name('show.agent-run')
        ->scopeBindings()
        ->can('view', 'project')
        ->can('view', 'task')
        ->can('view', 'run');

    Route::livewire('/projects/{project}/notebooks', 'pages::projects.notebooks.index')
        ->can('view', 'project')
        ->name('project.notebooks');
    Route::livewire('/projects/{project}/decisions', 'pages::projects.decisions.index')
        ->can('view', 'project')
        ->name('project.decisions');
    Route::livewire('/projects/{project}/decisions/{decision}', 'pages::projects.decisions.show')
        ->scopeBindings()
        ->can('view', 'project')
        ->can('view', 'decision')
        ->name('project.decisions.show');
    Route::livewire('/projects/{project}/ask/{conversation?}', 'pages::projects.ask')
        ->can('view', 'project')
        ->name('project.ask');
    Route::livewire('/projects/{project}/runs', 'pages::projects.runs.index')
        ->can('view', 'project')
        ->name('project.runs');
    Route::livewire('/projects/{project}/history', 'pages::projects.history.index')
        ->can('view', 'project')
        ->name('project.history');
    Route::livewire('/projects/{project}/files', 'pages::projects.files.index')
        ->can('view', 'project')
        ->name('project.files');
    Route::livewire('/projects/{project}/settings', 'pages::projects.settings')
        ->can('view', 'project')
        ->name('project.settings');
    Route::get('/projects/{project}/files/{projectFile}/preview', ProjectFilePreviewController::class)
        ->can('view', 'project')
        ->can('view', 'projectFile')
        ->name('project.files.preview');
    Route::livewire('/projects/{project}/notebooks/{notebook}/pages/{page}/edit', 'pages::projects.notebooks.pages.editor')
        ->scopeBindings()
        ->can('view', 'project')
        ->can('view', 'notebook')
        ->can('update', 'page')
        ->name('project.notebooks.pages.edit');
});

Route::livewire('/companion/pair', 'pages::companion.pair')
    ->middleware(['auth', 'verified'])
    ->name('companion.pair');

require __DIR__.'/settings.php';
