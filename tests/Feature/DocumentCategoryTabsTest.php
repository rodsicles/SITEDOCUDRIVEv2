<?php

namespace Tests\Feature;

use App\Models\Folder;
use App\Models\User;
use App\Services\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DocumentCategoryTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_academics_tab_is_hidden_and_event_letters_shows_as_communication_letter(): void
    {
        $this->withoutVite();
        $dean = User::where('username', 'dean')->firstOrFail();
        $tree = app(FolderService::class)->getSystemFolderTree($dean);

        $this->assertFalse($tree->contains('slug', 'academics'));
        $letters = $tree->firstWhere('slug', 'event-letters');
        $this->assertSame('Communication Letter', $letters->display_name);
        $this->assertSame('event-letters', $letters->tabKey(), 'Tab links stay the same');

        $this->actingAs($dean)->get(route('dean.documents', ['tab' => 'event-letters']))
            ->assertOk()->assertSee('Communication Letter')->assertDontSee('>Academics<', false);
    }

    public function test_uploads_into_the_retired_academics_category_are_refused(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();
        $leaf = Folder::where('slug', 'grading-sheets')->firstOrFail();

        $this->actingAs($faculty)
            ->post(route('faculty.upload-document'), ['folder_id' => $leaf->folder_id, 'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]])
            ->assertSessionHasErrors(['folder_id' => 'This category is no longer used. Choose another category.']);
    }
}
