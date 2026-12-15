<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskDetailsDialogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_task_titles_open_a_dialog_with_the_full_details_for_each_role(): void
    {
        $dean = User::where('username', 'dean')->firstOrFail();
        $faculty = User::where('username', 'faculty')->firstOrFail();
        $long = 'Provide at least 5 years of capstone titles with the names of the advisers and panel members for the PAASCU visit.';
        Task::create([
            'assigned_by' => $dean->id, 'assigned_to' => $faculty->id, 'task_title' => 'For PAASCU Accreditation',
            'task_description' => $long, 'due_date' => now()->addDays(2), 'status' => 'Pending', 'allow_late_submission' => true,
        ]);

        foreach ([[$faculty, 'faculty.tasks'], [$dean, 'dean.tasks']] as [$user, $route]) {
            $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('class="task-title-link"', $html, $route);
            $this->assertStringContainsString('id="taskDetailsDialog"', $html, $route);
            $data = html_entity_decode($html, ENT_QUOTES);
            $this->assertStringContainsString('"title":"For PAASCU Accreditation"', $data, $route);
            $this->assertStringContainsString(json_encode($long), $data, $route);
            $this->assertStringContainsString('"allowLate":true', $data, $route);
        }
    }

    public function test_task_details_escape_html(): void
    {
        $dean = User::where('username', 'dean')->firstOrFail();
        $faculty = User::where('username', 'faculty')->firstOrFail();
        Task::create([
            'assigned_by' => $dean->id, 'assigned_to' => $faculty->id, 'task_title' => '<b>Bold</b> \'quoted\'',
            'task_description' => '<script>alert(1)</script>', 'due_date' => now()->addDay(), 'status' => 'Pending',
        ]);

        $html = $this->actingAs($faculty)->get(route('faculty.tasks'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
    }
}
