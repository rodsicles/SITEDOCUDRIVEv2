<?php

namespace Tests\Feature;

use App\Models\DashboardLog;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Folder;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Services\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DocumentShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function user(string $username): User
    {
        return User::where('username', $username)->with('employee', 'role')->firstOrFail();
    }

    private function person(string $role, string $username, string $program, string $status = 'Active'): User
    {
        $user = User::create(['role_id' => Role::idFor($role), 'username' => $username, 'name' => ucfirst($username), 'password' => Hash::make('password123'), 'status' => $status, 'must_change_password' => false]);
        Employee::create(['user_id' => $user->id, 'employee_no' => 'SHR-'.$username, 'full_name' => ucfirst($username).' Person', 'program' => $program, 'position' => $role]);

        return $user->fresh(['employee', 'role']);
    }

    private function sharedFilesFolder(): Folder
    {
        return Folder::where('folder_name', 'Documents')
            ->whereHas('managedCategory', fn ($q) => $q->where('name_key', 'shared files'))
            ->firstOrFail();
    }

    private function file(User $owner, ?Folder $folder = null, string $category = 'Shared Files'): Document
    {
        $folder ??= $this->sharedFilesFolder();

        return Document::create([
            'uploaded_by' => $owner->id, 'folder_id' => $folder->folder_id, 'document_title' => 'Seminar Notes',
            'file_path' => 'documents/notes.pdf', 'original_filename' => 'notes.pdf', 'file_size' => 1024,
            'document_type' => 'pdf', 'category' => $category, 'category_id' => $folder->document_category_id,
        ]);
    }

    public function test_shared_files_category_exists_with_a_documents_folder(): void
    {
        $folder = $this->sharedFilesFolder();
        $this->assertFalse((bool) $folder->is_private);
        $this->assertSame('Shared Files', $folder->parent->folder_name);
        $this->assertTrue((bool) $folder->managedCategory->is_active);
    }

    public function test_faculty_can_share_across_programs_with_coordinators_and_dean(): void
    {
        $owner = $this->user('faculty');
        $cpe = $this->person(Role::FACULTY, 'cpefac', 'BSCpE');
        $blisCoordinator = $this->person(Role::COORDINATOR, 'bliscoord', 'BLIS');
        $dean = $this->user('dean');
        $doc = $this->file($owner);

        $this->assertFalse($doc->canView($cpe));

        $people = $this->actingAs($owner)->getJson(route('documents.share.show', $doc->document_id))
            ->assertOk()->assertJsonPath('title', 'Seminar Notes')->json('people');
        $ids = collect($people)->pluck('id');
        $this->assertTrue($ids->contains($cpe->id) && $ids->contains($blisCoordinator->id) && $ids->contains($dean->id));
        $this->assertFalse($ids->contains($owner->id));
        $this->assertSame('Coordinator', collect($people)->firstWhere('id', $blisCoordinator->id)['group']);
        $this->assertSame('BSCpE', collect($people)->firstWhere('id', $cpe->id)['program']);

        $this->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => [$cpe->id, $blisCoordinator->id, $dean->id]])
            ->assertOk()->assertJsonPath('added', 3)->assertJsonPath('total', 3);

        $this->assertTrue($doc->fresh()->canView($cpe));
        $this->assertTrue($doc->fresh()->canView($blisCoordinator));
        $this->assertSame(1, Notification::where('user_id', $cpe->id)->where('message', 'like', '%shared a file with you%')->count());
        $this->assertStringContainsString('/faculty/documents/'.$doc->document_id.'/view', (string) Notification::where('user_id', $cpe->id)->value('action_url'));
        $this->assertTrue(DashboardLog::where('user_id', $owner->id)->where('activity_type', 'document_shared')->exists());

        // Shared with me lists it for the recipient.
        $this->actingAs($cpe)->get(route('faculty.documents', ['browse' => 'shared']))
            ->assertOk()->assertSee('Shared with me (1)')->assertSee('Seminar Notes');

        // Recipient can view but cannot delete it or change who has access.
        $this->actingAs($cpe)->delete(route('faculty.delete-document', $doc->document_id));
        $this->assertNotNull(Document::find($doc->document_id));
        $this->actingAs($cpe)->getJson(route('documents.share.show', $doc->document_id))->assertForbidden();
        $this->actingAs($cpe)->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => [$cpe->id]])->assertForbidden();

        // Removing someone takes their access away.
        $this->actingAs($owner)->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => [$dean->id]])
            ->assertOk()->assertJsonPath('removed', 2)->assertJsonPath('total', 1);
        $this->assertFalse($doc->fresh()->canView($cpe));
        $this->actingAs($cpe)->get(route('faculty.documents', ['browse' => 'shared']))->assertOk()->assertSee('Shared with me (0)');
    }

    public function test_cannot_share_private_board_or_others_files_and_only_active_people(): void
    {
        $owner = $this->user('faculty');
        $other = $this->person(Role::FACULTY, 'otherfac', 'BSIT');
        $inactive = $this->person(Role::FACULTY, 'gonefac', 'BLIS', 'Inactive');

        // Private folder.
        $custom = Folder::where('slug', Folder::CUSTOM_FOLDERS_SLUG)->firstOrFail();
        $private = app(FolderService::class)->createFolder($owner->id, 'Mine', '#028a0f', $custom->folder_id);
        $private->update(['is_private' => true, 'privacy_owner_id' => $owner->id]);
        $privateDoc = $this->file($owner, $private, 'Other');
        $this->actingAs($owner)->getJson(route('documents.share.show', $privateDoc->document_id))
            ->assertForbidden()->assertJsonPath('message', 'This file is in a private folder. Make the folder public first.');

        // Teaching Guide file.
        $tg = $this->file($owner, null, 'Teaching Guides');
        $this->actingAs($owner)->putJson(route('documents.share.update', $tg->document_id), ['user_ids' => [$other->id]])->assertForbidden();
        $this->assertSame(0, $tg->recipients()->count());

        // Someone else's file.
        $theirs = $this->file($other);
        $this->actingAs($owner)->putJson(route('documents.share.update', $theirs->document_id), ['user_ids' => [$owner->id]])->assertForbidden();

        // Inactive people and the owner are rejected, and the list never offers them.
        $doc = $this->file($owner);
        $ids = collect($this->actingAs($owner)->getJson(route('documents.share.show', $doc->document_id))->json('people'))->pluck('id');
        $this->assertFalse($ids->contains($inactive->id));
        $this->actingAs($owner)->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => [$inactive->id]])->assertUnprocessable();
        $this->actingAs($owner)->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => [$owner->id]])->assertUnprocessable();
        $this->assertSame(0, $doc->recipients()->count());
    }

    public function test_guests_cannot_use_share_endpoints(): void
    {
        $doc = $this->file($this->user('faculty'));
        $this->getJson(route('documents.share.show', $doc->document_id))->assertUnauthorized();
        $this->putJson(route('documents.share.update', $doc->document_id), ['user_ids' => []])->assertUnauthorized();
    }

    public function test_more_menu_items_follow_permissions(): void
    {
        $owner = $this->user('faculty');
        $doc = $this->file($owner);
        $folder = $this->sharedFilesFolder();

        $html = $this->actingAs($owner)->get(route('faculty.documents', ['folder' => $folder->folder_id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-doc-menu-toggle', $html);
        $this->assertStringContainsString(route('documents.share.show', $doc->document_id), $html);
        $this->assertStringContainsString('id="docShareDialog"', $html);
        $this->assertStringNotContainsString('>Delete permanently<', $html);

        $dean = $this->user('dean');
        $deanHtml = $this->actingAs($dean)->get(route('dean.documents', ['folder' => $folder->folder_id]))->assertOk()->getContent();
        $this->assertStringContainsString('>Delete permanently<', $deanHtml);
        $this->assertStringNotContainsString(route('documents.share.show', $doc->document_id), $deanHtml, 'The Dean does not own this file');
    }
}
