<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ComplianceAnalyticsService;
use App\Support\HelpTips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpTipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_help_text_is_short_and_titled(): void
    {
        foreach (HelpTips::TEXTS as $key => [$title, $text]) {
            $this->assertNotSame('', trim($title), $key);
            $this->assertNotSame('', trim($text), $key);
            $this->assertLessThanOrEqual(HelpTips::MAX_LENGTH, mb_strlen($text), $key.' is too long for a bubble');
        }
        $this->assertStringContainsString('within '.ComplianceAnalyticsService::NEAR_DUE_DAYS.' days', HelpTips::TEXTS['whoSubmitted'][1]);
    }

    public function test_every_key_used_in_views_exists(): void
    {
        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($files as $file) {
            if (!str_ends_with($file->getFilename(), '.blade.php')) continue;
            $blade = file_get_contents($file->getPathname());
            preg_match_all("/partials\\.ui\\.help', \\['key' => ([^\\]]+)\\]/", $blade, $includes);
            preg_match_all("/'help' => '(\\w+)'/", $blade, $tiles);
            foreach ($includes[1] as $expr) {
                preg_match_all("/(?<!\\[)'(\\w+)'/", $expr, $keys); // skip array lookups like $tile['help']
                array_push($used, ...$keys[1]);
            }
            array_push($used, ...$tiles[1]);
        }
        $this->assertNotEmpty($used);
        foreach (array_unique($used) as $key) {
            $this->assertArrayHasKey($key, HelpTips::TEXTS, "Help key '{$key}' is used in a view but has no text");
        }
    }

    public function test_help_button_markup(): void
    {
        $html = view('partials.ui.help', ['key' => 'terms'])->render();
        foreach (['class="help-tip"', 'data-help ', 'aria-expanded="false"', 'aria-label="Help: TOS &amp; TOQ by term"', '>?</button>'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
    }

    public function test_pages_show_their_help(): void
    {
        $dean = User::where('username', 'dean')->firstOrFail();
        $this->actingAs($dean);
        $this->get(route('teacher-loads.index'))->assertOk()->assertSee('Help: Draft, finalized, revision');
        $this->get(route('document-requests.index'))->assertOk()->assertSee('Help: Needs your action')->assertSee('Help: Filing destination');
        $this->get(route('dean.courses', ['view' => 'sections']))->assertOk()->assertSee('Help: Section status');
        $this->get(route('dean.recycle-bin.index'))->assertOk()->assertSee('Help: Deleted files');
        $this->get(route('password-reset-requests.index'))->assertOk()->assertSee('Help: Password reset requests');
        $this->get(route('dean.audit-trail'))->assertOk()->assertSee('Help: Reset and earlier records');

        $faculty = User::where('username', 'faculty')->firstOrFail();
        $this->actingAs($faculty)->get(route('teacher-loads.index'))->assertOk()
            ->assertSee('Help: Your teaching loads')->assertDontSee('Help: Draft, finalized, revision');
    }
}
