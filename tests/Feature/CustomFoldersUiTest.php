<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\User;
use App\Services\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomFoldersUiTest extends TestCase
{
    use RefreshDatabase;

    private function folderWithFile(User $owner): array
    {
        $category = Folder::where('slug', Folder::CUSTOM_FOLDERS_SLUG)->firstOrFail();
        $folder = app(FolderService::class)->createFolder($owner->id, 'Research', '#028a0f', $category->folder_id);
        $document = Document::create([
            'uploaded_by' => $owner->id, 'folder_id' => $folder->folder_id, 'document_title' => 'Research Proposal',
            'file_path' => 'documents/proposal.pdf', 'original_filename' => 'proposal.pdf', 'file_size' => 2048,
            'document_type' => 'pdf', 'category' => 'Other', 'version' => 2,
        ]);
        DocumentVersion::create([
            'document_id' => $document->document_id, 'version_number' => 1, 'document_title' => 'Research Proposal',
            'file_path' => 'documents/proposal-v1.pdf', 'original_filename' => 'proposal.pdf', 'file_size' => 1024,
            'document_type' => 'pdf', 'uploaded_by' => $owner->id, 'note' => 'First draft',
        ]);

        return [$folder, $document];
    }

    public function test_custom_folders_root_shows_folder_tiles_and_select_prompt(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();
        [$folder] = $this->folderWithFile($faculty);

        $this->actingAs($faculty)->get(route('faculty.documents', ['tab' => 'custom-folders']))
            ->assertOk()
            ->assertSee('doc-folders--custom', false)
            ->assertSee('New folder')
            ->assertSee('Research')
            ->assertSee('1 file')
            ->assertSee('data-folder-actions-trigger="'.$folder->folder_id.'"', false)
            ->assertSee('Select a folder to see its files')
            ->assertSee('This folder and subfolders')
            ->assertDontSee('id="documentsListTable"', false);
    }

    public function test_inside_a_custom_folder_files_have_text_actions_and_versions(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();
        [$folder, $document] = $this->folderWithFile($faculty);

        $response = $this->actingAs($faculty)->get(route('faculty.documents', ['tab' => 'custom-folders', 'folder' => $folder->folder_id]))
            ->assertOk()
            ->assertSee('doc-type-badge', false)
            ->assertSee('Research Proposal')
            ->assertSeeInOrder(['>View<', 'data-doc-menu-toggle', '>Download<', '>Edit<', '>Versions<', '>Share access<', '>Move to Recycle Bin<'], false)
            ->assertSee('id="docVersionsModal"', false)
            ->assertSee(route('faculty.delete-document', $document->document_id), false)
            ->assertDontSee('This folder and subfolders');

        $html = html_entity_decode($response->getContent());
        $this->assertStringContainsString('"current":2', $html);
        $this->assertStringContainsString('First draft', $html);
        $versionUrl = str_replace('/', '\\/', route('faculty.documents.version', $document->document_id));
        $this->assertStringContainsString($versionUrl, $html);

        // Another faculty member can't see this folder's file actions or upload versions.
        $other = User::create([
            'role_id' => $faculty->role_id, 'username' => 'faculty2', 'name' => 'Other Faculty',
            'password' => \Illuminate\Support\Facades\Hash::make('password123'), 'status' => 'Active', 'must_change_password' => false,
        ]);
        \App\Models\Employee::create(['user_id' => $other->id, 'employee_no' => 'FAC-TEST-2', 'full_name' => 'Other Faculty', 'program' => 'BSIT', 'position' => 'Faculty Employee']);
        $this->actingAs($other)->get(route('faculty.documents', ['tab' => 'custom-folders', 'folder' => $folder->folder_id]))
            ->assertDontSee($versionUrl, false);
    }
}
