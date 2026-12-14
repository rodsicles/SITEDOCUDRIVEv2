<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\SchoolYear;
use Illuminate\Support\Facades\Schema;

class Folder extends Model
{
    public const CUSTOM_FOLDERS_SLUG = 'custom-folders';

    /** Built-in categories no longer offered (hidden tab, no new uploads; stored records are kept). */
    public const RETIRED_CATEGORY_SLUGS = ['academics'];

    /**
     * On-screen names for built-in categories. The stored folder_name stays the same because it is
     * also the documents.category value and the tab key (URLs, enum, history keep working).
     */
    public const DISPLAY_NAMES = ['event-letters' => 'Communication Letter'];

    public function getDisplayNameAttribute(): string
    {
        return $this->parent_id === null && isset(self::DISPLAY_NAMES[$this->slug])
            ? self::DISPLAY_NAMES[$this->slug]
            : (string) $this->folder_name;
    }

    protected $primaryKey = 'folder_id';

    protected $fillable = [
        'user_id',
        'folder_name',
        'color',
        'parent_id',
        'is_system',
        'is_private',
        'privacy_owner_id',
        'locked_at',
        'level',
        'sort_order',
        'slug',
        'school_year_id',
        'document_category_id',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'is_private' => 'boolean',
        'locked_at' => 'datetime',
    ];

    public function managedCategory(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id', 'category_id');
    }

    public function tabKey(): string
    {
        return $this->document_category_id ? 'category-'.$this->document_category_id : \Illuminate\Support\Str::slug($this->folder_name);
    }

    /**
     * Get the user that owns the folder
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function privacyOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'privacy_owner_id');
    }

    public function scopeVisibleTo($query, User $user)
    {
        // Deployments may briefly serve new code before migrations complete.
        // Keep Documents available during that window; privacy actions remain disabled.
        if (! Schema::hasColumn($this->getTable(), 'is_private')) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('is_private', false)
                ->orWhereNull('is_private')
                ->orWhere('privacy_owner_id', $user->id);
        });
    }

    public function isPrivateFor(User $user): bool
    {
        return (bool) $this->is_private && (int) $this->privacy_owner_id === (int) $user->id;
    }

    public function canBeViewedBy(User $user): bool
    {
        if (! Schema::hasColumn($this->getTable(), 'is_private')) {
            return true;
        }

        return ! $this->is_private || $this->isPrivateFor($user);
    }

    /**
     * Get the parent folder
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'parent_id', 'folder_id');
    }

    /**
     * Get child folders
     */
    public function children(): HasMany
    {
        return $this->hasMany(Folder::class, 'parent_id', 'folder_id')->orderBy('sort_order');
    }

    /**
     * Get all documents in this folder
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'folder_id', 'folder_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    /**
     * Get document count for this folder
     */
    public function getDocumentCountAttribute(): int
    {
        return $this->documents()->count();
    }

    /**
     * Scope: only system folders
     */
    public function scopeSystem($query)
    {
        return $query->where('is_system', true);
    }

    /**
     * Scope: top-level categories only
     */
    public function scopeTopLevel($query)
    {
        return $query->whereNull('parent_id');
    }

    public function isCustomFoldersCategory(): bool
    {
        return $this->slug === self::CUSTOM_FOLDERS_SLUG;
    }

    /** @return list<int> */
    public static function descendantIdsIncludingSelf(int $folderId): array
    {
        $ids = [$folderId];
        $frontier = [$folderId];

        while ($frontier !== []) {
            $children = self::query()->whereIn('parent_id', $frontier)->pluck('folder_id')->all();
            $children = array_values(array_diff($children, $ids));
            if ($children === []) {
                break;
            }
            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return $ids;
    }

    public function isCustomSubfolder(): bool
    {
        if ($this->is_system) {
            return false;
        }

        if (!$this->relationLoaded('parent')) {
            $this->load('parent');
        }

        return (bool) $this->parent?->isCustomFoldersCategory();
    }

    /**
     * Get ancestor chain for breadcrumbs (ordered from root to immediate parent)
     */
    public function getAncestors(): array
    {
        $ancestors = [];
        $current = $this->parent;
        while ($current) {
            array_unshift($ancestors, $current);
            $current = $current->parent;
        }
        return $ancestors;
    }

    /**
     * Get the root system category name for this folder (level-0 ancestor).
     */
    public function getTopLevelCategoryAttribute(): ?string
    {
        $folder = $this;
        while ($folder->parent_id !== null) {
            if (!$folder->relationLoaded('parent')) {
                $folder->load('parent');
            }
            $parent = $folder->parent;
            if (!$parent) {
                break;
            }
            $folder = $parent;
        }

        return $folder->folder_name;
    }

    /**
     * Get all descendant folder IDs (children + grandchildren)
     */
    public function getDescendantIds(): array
    {
        $ids = [];
        foreach ($this->children as $child) {
            $ids[] = $child->folder_id;
            $ids = array_merge($ids, $child->getDescendantIds());
        }
        return $ids;
    }
}
