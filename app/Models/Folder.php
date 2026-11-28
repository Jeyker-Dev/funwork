<?php

namespace App\Models;

use App\Exceptions\Files\CannotMoveFolderIntoDescendant;
use App\Exceptions\Files\SameDestinationFolder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'project_id',
    'parent_id',
    'created_by',
    'name',
])]
class Folder extends Model
{
    use HasFactory, SoftDeletes;

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Folder::class, 'parent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ProjectFile::class, 'folder_id');
    }

    /**
     * @return list<self>
     */
    public function getBreadcrumbsAttribute(): array
    {
        $breadcrumbs = [];
        $folder = $this;

        while ($folder !== null) {
            array_unshift($breadcrumbs, $folder);
            $folder = $folder->parent;
        }

        return $breadcrumbs;
    }

    public function isSameOrDescendantOf(self $candidateAncestor): bool
    {
        $current = $this;

        while ($current !== null) {
            if ($current->id === $candidateAncestor->id) {
                return true;
            }

            $current = $current->parent;
        }

        return false;
    }

    /**
     * @throws CannotMoveFolderIntoDescendant
     * @throws SameDestinationFolder
     */
    public function moveTo(?self $targetFolder, string $name): void
    {
        $targetFolderId = $targetFolder?->id;

        if ($this->parent_id === $targetFolderId) {
            throw SameDestinationFolder::create();
        }

        if ($targetFolder !== null && $targetFolder->isSameOrDescendantOf($this)) {
            throw CannotMoveFolderIntoDescendant::forFolder($this);
        }

        $this->update([
            'parent_id' => $targetFolderId,
            'name' => $name,
        ]);
    }
}
