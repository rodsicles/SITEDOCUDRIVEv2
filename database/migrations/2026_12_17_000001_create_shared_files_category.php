<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the "Shared Files" system category (same shape as a system category made in Manage Categories:
 * category row + root folder + "Documents" subfolder). Files placed here can be shared with
 * "Share access". Skipped when a system category with that name already exists or no user exists yet.
 */
return new class extends Migration
{
    private const NAME = 'Shared Files';

    public function up(): void
    {
        if (DB::table('document_categories')->where('scope_key', 'system')->where('name_key', 'shared files')->exists()) {
            return;
        }

        $creator = DB::table('users')
            ->join('roles', 'roles.role_id', '=', 'users.role_id')
            ->where('roles.role_name', 'Dean')
            ->orderBy('users.id')
            ->value('users.id')
            ?? DB::table('users')->orderBy('id')->value('id');
        if (! $creator) {
            return;
        }

        DB::transaction(function () use ($creator) {
            $now = now();
            $categoryId = DB::table('document_categories')->insertGetId([
                'category_name' => self::NAME,
                'description' => 'Files you upload here can be shared with any employee using Share access.',
                'created_by' => $creator,
                'owner_id' => null,
                'scope_key' => 'system',
                'name_key' => 'shared files',
                'color' => '#0d5c3b',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], 'category_id');

            $rootId = DB::table('folders')->insertGetId([
                'folder_name' => self::NAME,
                'user_id' => $creator,
                'is_system' => true,
                'is_private' => false,
                'privacy_owner_id' => null,
                'slug' => 'managed-category-'.$categoryId,
                'level' => 0,
                'sort_order' => (int) DB::table('folders')->max('sort_order') + 1,
                'document_category_id' => $categoryId,
                'created_at' => $now,
                'updated_at' => $now,
            ], 'folder_id');

            DB::table('folders')->insert([
                'folder_name' => 'Documents',
                'parent_id' => $rootId,
                'user_id' => $creator,
                'is_system' => true,
                'is_private' => false,
                'privacy_owner_id' => null,
                'slug' => 'managed-category-'.$categoryId.'-documents',
                'level' => 1,
                'sort_order' => 0,
                'document_category_id' => $categoryId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        $category = DB::table('document_categories')->where('scope_key', 'system')->where('name_key', 'shared files')->first();
        if (! $category) {
            return;
        }
        // Only remove it while it is still empty, so no uploaded file is ever orphaned.
        if (DB::table('documents')->where('category_id', $category->category_id)->exists()) {
            return;
        }
        DB::table('folders')->where('document_category_id', $category->category_id)->whereNotNull('parent_id')->delete();
        DB::table('folders')->where('document_category_id', $category->category_id)->delete();
        DB::table('document_categories')->where('category_id', $category->category_id)->delete();
    }
};
