<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgrammesMeetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_root_redirects_to_login(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_root_redirects_to_hub(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $response = $this->actingAs($user)->get('/');

        $response->assertRedirect(route('programmes.hub'));
    }

    /**
     * Test urgent bug fix: Leading numbers, percentages, and metrics must NEVER be stripped.
     */
    public function test_metrics_and_percentages_are_preserved_verbatim_in_bullet_parsing(): void
    {
        $text = "• 98% of girls passed\n100+ participants attended\n1 in 4 youth coaches certified\n• 24 youth placed into apprenticeships\n1. Standard ordered point\n• https://docs.google.com/document/d/123";

        $points = ActivityEntry::extractBulletPoints($text);

        $this->assertEquals('98% of girls passed', $points[0]);
        $this->assertEquals('100+ participants attended', $points[1]);
        $this->assertEquals('1 in 4 youth coaches certified', $points[2]);
        $this->assertEquals('24 youth placed into apprenticeships', $points[3]);
        $this->assertEquals('Standard ordered point', $points[4]);

        // HTML formatting tests
        $html1 = ActivityEntry::formatPointHtml('• 98% of girls passed');
        $this->assertStringContainsString('98% of girls passed', $html1);
        $this->assertNotEqualsIgnoringCase('of girls passed', $html1);

        $html2 = ActivityEntry::formatPointHtml('100+ participants attended');
        $this->assertStringContainsString('100+ participants attended', $html2);

        $html3 = ActivityEntry::formatPointHtml('1 in 4 youth coaches certified');
        $this->assertStringContainsString('1 in 4 youth coaches certified', $html3);

        // Plain text formatting tests
        $plain = ActivityEntry::formatPointText('• 98% of girls passed');
        $this->assertEquals('98% of girls passed', $plain);

        // ProjectSubmission model tests
        $legacySub = new ProjectSubmission([
            'achievements_milestones' => "• 98% of girls passed\n100+ youth reached\n1 in 4 coaches",
        ]);
        $legacyPts = $legacySub->getPoints('achievements_milestones');
        $this->assertEquals('98% of girls passed', $legacyPts[0]);
        $this->assertEquals('100+ youth reached', $legacyPts[1]);
        $this->assertEquals('1 in 4 coaches', $legacyPts[2]);
    }

    /**
     * Test rich text styling actions (Bold, Italics, Underline) are preserved and sanitized.
     */
    public function test_rich_text_styling_is_preserved_and_sanitized_in_bullet_points(): void
    {
        // 1. Bold, italics, and underline formatting preserved
        $styledPoint = '• Reached <strong>94% retention</strong> with <em>exemplary attendance</em> and <u>full compliance</u>.';
        $html = ActivityEntry::formatPointHtml($styledPoint);
        $this->assertStringContainsString('<strong>94% retention</strong>', $html);
        $this->assertStringContainsString('<em>exemplary attendance</em>', $html);
        $this->assertStringContainsString('<u>full compliance</u>', $html);

        // 2. Unsafe scripts are escaped / rendered harmless
        $xssPoint = '• Normal point <script>alert("hack")</script> with <strong>bold</strong>';
        $safeHtml = ActivityEntry::formatPointHtml($xssPoint);
        $this->assertStringNotContainsString('<script>', $safeHtml);
        $this->assertStringContainsString('&lt;script&gt;', $safeHtml);
        $this->assertStringContainsString('<strong>bold</strong>', $safeHtml);

        // 3. Plain text format strips HTML tags
        $plain = ActivityEntry::formatPointText($styledPoint);
        $this->assertEquals('Reached 94% retention with exemplary attendance and full compliance.', $plain);
    }

    /**
     * Test User Roles, Project Scoping, and Super Admin Controls.
     */
    public function test_roles_and_project_scoping_authorization(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $officer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);
        $otherOfficer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);

        $projectA = Project::create(['name' => 'Project Alpha', 'status' => 'active']);
        $projectB = Project::create(['name' => 'Project Beta', 'status' => 'active']);

        // Assign officer to Project A only
        $projectA->users()->attach($officer->id);

        $this->assertTrue($superAdmin->canAccessProject($projectA));
        $this->assertTrue($superAdmin->canAccessProject($projectB));
        $this->assertTrue($officer->canAccessProject($projectA));
        $this->assertFalse($officer->canAccessProject($projectB));

        // Super Admin can create projects
        $response = $this->actingAs($superAdmin)->post(route('programmes.projects.store'), [
            'name' => 'New Super Project',
            'code' => 'NSP',
            'user_ids' => [$officer->id],
        ]);
        $response->assertRedirect(route('programmes.hub', ['tab' => 'projects']));
        $this->assertDatabaseHas('projects', ['name' => 'New Super Project']);

        // Project Officer CANNOT create projects (403)
        $responseOfficer = $this->actingAs($officer)->post(route('programmes.projects.store'), [
            'name' => 'Unauthorized Project',
        ]);
        $responseOfficer->assertStatus(403);

        // Officer can log activity for assigned Project A
        $actResponse = $this->actingAs($officer)->post(route('programmes.activities.store'), [
            'project_id' => $projectA->id,
            'activity_title' => 'Weekly Coaching',
            'activity_date' => now()->toDateString(),
            'achievements_points' => '• 98% passed',
            'achievements_narrative' => 'Detailed explanation narrative',
        ]);
        $actResponse->assertRedirect(route('programmes.hub'));
        $this->assertDatabaseHas('activity_entries', ['activity_title' => 'Weekly Coaching']);

        // Officer CANNOT log activity for unassigned Project B (403)
        $unauthActResponse = $this->actingAs($officer)->post(route('programmes.activities.store'), [
            'project_id' => $projectB->id,
            'activity_title' => 'Unauthorized Activity',
            'activity_date' => now()->toDateString(),
        ]);
        $unauthActResponse->assertStatus(403);
    }

    /**
     * Test Super Admin User Account Management.
     */
    public function test_super_admin_can_create_and_manage_user_accounts(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Livingstone Health', 'status' => 'active']);

        $res = $this->actingAs($superAdmin)->post(route('programmes.users.store'), [
            'name' => 'Chanda Bwalya',
            'email' => 'chanda@pifzambia.org',
            'password' => 'secret123',
            'role' => User::ROLE_PROJECT_OFFICER,
            'project_ids' => [$project->id],
        ]);

        $res->assertRedirect(route('programmes.hub', ['tab' => 'staff']));
        $this->assertDatabaseHas('users', [
            'email' => 'chanda@pifzambia.org',
            'role' => User::ROLE_PROJECT_OFFICER,
        ]);

        $createdUser = User::where('email', 'chanda@pifzambia.org')->first();
        $this->assertTrue($createdUser->canAccessProject($project));
    }

    /**
     * Test MEAL Officer can create and manage projects and users.
     */
    public function test_meal_officer_can_create_projects_and_users(): void
    {
        $mealOfficer = User::factory()->create(['role' => User::ROLE_MEAL_OFFICER]);
        $officer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);

        // 1. MEAL Officer can create projects
        $projectResponse = $this->actingAs($mealOfficer)->post(route('programmes.projects.store'), [
            'name' => 'MEAL Monitoring Initiative',
            'code' => 'MMI',
            'location' => 'Livingstone',
            'user_ids' => [$officer->id],
        ]);
        $projectResponse->assertRedirect(route('programmes.hub', ['tab' => 'projects']));
        $this->assertDatabaseHas('projects', ['name' => 'MEAL Monitoring Initiative', 'code' => 'MMI']);

        $project = Project::where('code', 'MMI')->first();
        $this->assertTrue($mealOfficer->canAccessProject($project));

        // 2. MEAL Officer can edit projects
        $updateProjectRes = $this->actingAs($mealOfficer)->put(route('programmes.projects.update', $project->id), [
            'name' => 'MEAL Monitoring & Evaluation Hub',
            'code' => 'MMEH',
            'status' => 'active',
            'user_ids' => [$officer->id],
        ]);
        $updateProjectRes->assertRedirect(route('programmes.hub', ['tab' => 'projects']));
        $this->assertDatabaseHas('projects', ['name' => 'MEAL Monitoring & Evaluation Hub']);

        // 3. MEAL Officer can create users
        $userResponse = $this->actingAs($mealOfficer)->post(route('programmes.users.store'), [
            'name' => 'Lubinda Mutale',
            'email' => 'lubinda@pifzambia.org',
            'password' => 'password123',
            'role' => User::ROLE_PROJECT_ASSISTANT,
            'project_ids' => [$project->id],
        ]);
        $userResponse->assertRedirect(route('programmes.hub', ['tab' => 'staff']));
        $this->assertDatabaseHas('users', ['email' => 'lubinda@pifzambia.org', 'role' => 'project_assistant']);

        $createdUser = User::where('email', 'lubinda@pifzambia.org')->first();

        // 4. MEAL Officer can edit user accounts
        $updateUserRes = $this->actingAs($mealOfficer)->put(route('programmes.users.update', $createdUser->id), [
            'name' => 'Lubinda Mutale Senior',
            'email' => 'lubinda.senior@pifzambia.org',
            'role' => User::ROLE_PROJECT_OFFICER,
            'project_ids' => [$project->id],
        ]);
        $updateUserRes->assertRedirect(route('programmes.hub', ['tab' => 'staff']));
        $this->assertDatabaseHas('users', ['email' => 'lubinda.senior@pifzambia.org', 'role' => 'project_officer']);
    }

    /**
     * Test Continuous Activity Logging CRUD.
     */
    public function test_continuous_activity_logging_crud(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'GEM Project', 'status' => 'active']);

        // 1. Create Form loads
        $resCreate = $this->actingAs($user)->get(route('programmes.activities.create'));
        $resCreate->assertStatus(200);
        $resCreate->assertSee('GEM Project');
        $resCreate->assertSee('Key Milestones');
        $resCreate->assertSee('Detailed Narrative');

        // 2. Store
        $this->actingAs($user)->post(route('programmes.activities.store'), [
            'project_id' => $project->id,
            'activity_title' => 'Sister Circle Session',
            'activity_date' => '2026-06-10',
            'location' => 'Maramba',
            'reporting_period' => 'Quarter 2 April, May, June 2026',
            'achievements_points' => "• 98% attendance\n• 100+ kits distributed",
            'achievements_narrative' => 'Comprehensive narrative explanation of the circle.',
            'challenges_points' => '• Room conflict',
            'challenges_narrative' => 'Resolved by scheduling morning.',
        ]);

        $entry = ActivityEntry::where('activity_title', 'Sister Circle Session')->first();
        $this->assertNotNull($entry);
        $this->assertEquals('Maramba', $entry->location);

        // 3. Show Details
        $resShow = $this->actingAs($user)->get(route('programmes.activities.show', $entry->token));
        $resShow->assertStatus(200);
        $resShow->assertSee('Sister Circle Session');
        $resShow->assertSee('98% attendance');
        $resShow->assertSee('Comprehensive narrative explanation');

        // 4. Edit Form
        $resEdit = $this->actingAs($user)->get(route('programmes.activities.edit', $entry->token));
        $resEdit->assertStatus(200);
        $resEdit->assertSee('Sister Circle Session');

        // 5. Update
        $this->actingAs($user)->put(route('programmes.activities.update', $entry->token), [
            'project_id' => $project->id,
            'activity_title' => 'Sister Circle Session Updated',
            'activity_date' => '2026-06-11',
            'location' => 'Maramba Hall',
            'achievements_points' => '• 99% attendance',
        ]);
        $this->assertEquals('Sister Circle Session Updated', $entry->fresh()->activity_title);

        // 6. Delete
        $this->actingAs($user)->delete(route('programmes.activities.destroy', $entry->token));
        $this->assertDatabaseMissing('activity_entries', ['id' => $entry->id]);
    }

    /**
     * Test Dynamic Interval Filtering (Day, Month, Quarter, Year).
     */
    public function test_dynamic_interval_filtering(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Livingstone Sports', 'status' => 'active']);

        // Create activity on June 15, 2026 (Q2)
        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'June Match Day',
            'activity_date' => '2026-06-15',
            'achievements_points' => '• 98% pass rate in June',
        ]);

        // Create activity on January 10, 2026 (Q1)
        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'January Bootcamp',
            'activity_date' => '2026-01-10',
            'achievements_points' => '• 50 youth enrolled in January',
        ]);

        // Filter by Day (June 15, 2026)
        $resDay = $this->actingAs($user)->get(route('programmes.hub', ['interval' => 'day', 'date' => '2026-06-15']));
        $resDay->assertSee('June Match Day');
        $resDay->assertDontSee('January Bootcamp');

        // Filter by Month (June 2026)
        $resMonth = $this->actingAs($user)->get(route('programmes.hub', ['interval' => 'month', 'month' => 6, 'year' => 2026]));
        $resMonth->assertSee('June Match Day');
        $resMonth->assertDontSee('January Bootcamp');

        // Filter by Quarter (Q2 2026)
        $resQ2 = $this->actingAs($user)->get(route('programmes.hub', ['interval' => 'quarter', 'quarter' => 2, 'year' => 2026]));
        $resQ2->assertSee('June Match Day');
        $resQ2->assertDontSee('January Bootcamp');

        // Filter by Year (2026)
        $resYear = $this->actingAs($user)->get(route('programmes.hub', ['interval' => 'year', 'year' => 2026]));
        $resYear->assertSee('June Match Day');
        $resYear->assertSee('January Bootcamp');
    }

    /**
     * Test Isolated Single Project Exports (PDF, PPTX, Web Projector).
     */
    public function test_isolated_single_project_exports(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Single Project Demo', 'status' => 'active']);

        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'Single Proj Activity',
            'activity_date' => now()->toDateString(),
            'achievements_points' => '• 98% isolated metric',
        ]);

        // Isolated PDF
        $resPdf = $this->actingAs($user)->get(route('programmes.projects.export_pdf', $project->id));
        $resPdf->assertStatus(200);
        $resPdf->assertHeader('content-type', 'application/pdf');

        // Isolated PPTX
        $resPptx = $this->actingAs($user)->get(route('programmes.projects.export_pptx', $project->id));
        $resPptx->assertStatus(200);
        $resPptx->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.presentationml.presentation');

        // Isolated Projector
        $resProjector = $this->actingAs($user)->get(route('programmes.projects.projector', $project->id));
        $resProjector->assertStatus(200);
        $resProjector->assertSee('Single Project Demo');
    }

    /**
     * Test Consolidated Transposed Matrix Presentation Exports.
     */
    public function test_consolidated_transposed_matrix_projector_and_exports(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $p1 = Project::create(['name' => 'Project One', 'status' => 'active']);
        $p2 = Project::create(['name' => 'Project Two', 'status' => 'active']);

        ActivityEntry::create([
            'project_id' => $p1->id,
            'user_id' => $user->id,
            'activity_title' => 'P1 Activity',
            'activity_date' => now()->toDateString(),
            'achievements_points' => '• 98% of girls in P1 passed',
        ]);

        ActivityEntry::create([
            'project_id' => $p2->id,
            'user_id' => $user->id,
            'activity_title' => 'P2 Activity',
            'activity_date' => now()->toDateString(),
            'achievements_points' => '• 100+ youth in P2 attended',
        ]);

        // Transposed Projector View
        $resProjector = $this->actingAs($user)->get(route('programmes.projector'));
        $resProjector->assertStatus(200);
        $resProjector->assertSee('Project One');
        $resProjector->assertSee('Project Two');
        $resProjector->assertSee('98% of girls in P1 passed');
        $resProjector->assertSee('100+ youth in P2 attended');

        // Consolidated PDF Export
        $resPdf = $this->actingAs($user)->get(route('programmes.export_consolidated_pdf'));
        $resPdf->assertStatus(200);
        $resPdf->assertHeader('content-type', 'application/pdf');

        // Consolidated PPTX Export
        $resPptx = $this->actingAs($user)->get(route('programmes.export_consolidated_pptx'));
        $resPptx->assertStatus(200);
        $resPptx->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
    }

    /**
     * Test Discrete Pillar Sections (e.g. Milestones, Impact, Success Stories) and Qualitative Narratives in Presentations.
     */
    public function test_discrete_pillar_sections_and_qualitative_narratives_displayed_on_presentations(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Girls Academy Project', 'status' => 'active']);

        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'Quarterly Milestone Review',
            'activity_date' => now()->toDateString(),
            'achievements_milestones' => '• Completed 5 coach trainings',
            'achievements_impact' => '• 92% of schools reported improved attendance',
            'achievements_stories' => '• Chanda enrolled in university following scholarship',
            'achievements_narrative' => 'Comprehensive qualitative narrative highlighting the transformative community impact.',
        ]);

        // 1. Live Projector View (Summaries omitted for clean large-screen presentation)
        $resProjector = $this->actingAs($user)->get(route('programmes.projector'));
        $resProjector->assertStatus(200);
        $resProjector->assertSee('Girls Academy Project');
        $resProjector->assertSee('Key Milestones');
        $resProjector->assertSee('Quarterly Milestone Review: Completed 5 coach trainings');
        $resProjector->assertSee('Impact Evidence');
        $resProjector->assertSee('Quarterly Milestone Review: 92% of schools reported improved attendance');
        $resProjector->assertSee('Success Stories');
        $resProjector->assertSee('Quarterly Milestone Review: Chanda enrolled in university following scholarship');
        $resProjector->assertDontSee('Executive Pillar Synthesis');
        $resProjector->assertDontSee('Summary:');

        // 2. Consolidated PDF Export
        $resPdf = $this->actingAs($user)->get(route('programmes.export_consolidated_pdf'));
        $resPdf->assertStatus(200);
        $resPdf->assertHeader('content-type', 'application/pdf');

        // 3. Isolated Project PDF Export
        $resSinglePdf = $this->actingAs($user)->get(route('programmes.projects.export_pdf', $project->id));
        $resSinglePdf->assertStatus(200);
        $resSinglePdf->assertHeader('content-type', 'application/pdf');
    }

    /**
     * Test PDF exports reflect selected period query parameters.
     */
    public function test_pdf_exports_reflect_selected_period(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Youth Education', 'status' => 'active']);

        // 1. Quarter interval
        $resQuarterPdf = $this->actingAs($user)->get(route('programmes.export_consolidated_pdf', [
            'interval' => 'quarter',
            'quarter' => 3,
            'year' => 2026,
        ]));
        $resQuarterPdf->assertStatus(200);
        $resQuarterPdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('quarter-3-july-september-2026', strtolower($resQuarterPdf->headers->get('content-disposition')));

        // 2. Month interval
        $resMonthPdf = $this->actingAs($user)->get(route('programmes.projects.export_pdf', [
            'project' => $project->id,
            'interval' => 'month',
            'month' => 5,
            'year' => 2026,
        ]));
        $resMonthPdf->assertStatus(200);
        $resMonthPdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('may-2026', strtolower($resMonthPdf->headers->get('content-disposition')));
    }

    /**
     * Test that selecting a quarter on the dashboard persists interval=quarter and filters report links & data.
     */
    public function test_dashboard_quarter_selection_persists_and_filters_reports(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $project = Project::create(['name' => 'Quarter Scope Project', 'status' => 'active']);

        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'Q1 Activity',
            'activity_date' => '2026-02-15',
            'achievements_milestones' => '• Q1 milestone achieved',
        ]);

        ActivityEntry::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'activity_title' => 'Q2 Activity',
            'activity_date' => '2026-05-15',
            'achievements_milestones' => '• Q2 milestone achieved',
        ]);

        // Simulate selecting Q1 from dropdown (even without interval in query, or with interval=quarter)
        $resDash = $this->actingAs($user)->get(route('programmes.hub', [
            'tab' => 'dashboard',
            'year' => 2026,
            'quarter' => 1,
        ]));
        $resDash->assertStatus(200);
        $resDash->assertSee('Q1 2026');
        $resDash->assertSee('id="dashboard-interval-input" value="quarter"', false);
        $resDash->assertSee('interval=quarter', false);
        $resDash->assertSee('quarter=1', false);

        // Verify projector / report aggregation for Q1 only includes Q1 data and displays Q1 title
        $resProjectorQ1 = $this->actingAs($user)->get(route('programmes.projector', [
            'interval' => 'quarter',
            'year' => 2026,
            'quarter' => 1,
        ]));
        $resProjectorQ1->assertStatus(200);
        $resProjectorQ1->assertSee('Quarter 1 (January - March) 2026');
        $resProjectorQ1->assertSee('Q1 milestone achieved');
        $resProjectorQ1->assertDontSee('Q2 milestone achieved');
    }

    /**
     * Test Smart Dynamic Project-Scoped Entry Creation with Structured Pillar JSON.
     */
    public function test_smart_dynamic_project_scoped_entry_creation_and_structured_pillars(): void
    {
        $officer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);
        $project = Project::create(['name' => 'Empower Girls Zambia', 'status' => 'active']);
        $project->users()->attach($officer->id);

        // 1. Authenticated Project Officer can open project-scoped entry form
        $resForm = $this->actingAs($officer)->get(route('projects.entries.create', $project->id));
        $resForm->assertStatus(200);
        $resForm->assertSee('Empower Girls Zambia');
        $resForm->assertSee('Pillar 1: Project Achievements');
        $resForm->assertSee('Key Milestones');
        $resForm->assertSee('Impact Evidence');
        $resForm->assertSee('Success Stories');
        $resForm->assertSee('Detailed Summary');

        // 2. Submit structured JSON pillar payload
        $postData = [
            'project_id' => $project->id,
            'activity_title' => 'Leadership Academy Induction',
            'activity_date' => '2026-06-20',
            'location' => 'Livingstone Hub',
            'period_granularity' => 'quarter',
            'pillar_1_achievements' => [
                'milestones' => [
                    'points' => ['98% of girls passed entrance assessment', '40 leaders inducted'],
                    'narrative' => 'Milestones achieved ahead of schedule.',
                ],
                'impact' => [
                    'points' => ['100% attendance rate in week 1'],
                    'narrative' => 'High enthusiasm noted.',
                ],
                'stories' => [
                    'points' => ['Faith shared inspiring testimony of resilience'],
                    'narrative' => 'Faith joined the peer leadership cohort.',
                ],
            ],
            'pillar_1_narrative' => 'Pillar 1 full qualitative context with participant quotes and donor reflections.',
            'pillar_2_challenges' => [
                'operational' => [
                    'points' => ['Rain delay on day 2'],
                    'narrative' => 'Weather mitigation plans activated.',
                ],
                'resources' => [
                    'points' => ['Needed extra learning modules'],
                    'narrative' => 'Printed extra copies.',
                ],
                'risks' => [
                    'points' => ['Transportation logistical risks mitigated with local bus charter'],
                    'narrative' => 'Charter worked smoothly.',
                ],
            ],
            'pillar_2_narrative' => 'Pillar 2 full qualitative risk analysis.',
            'pillar_3_learning' => [
                'lessons' => [
                    'points' => ['Peer coaching increases retention'],
                    'narrative' => 'Plan to expand peer model.',
                ],
                'feedback' => [
                    'points' => ['Girls requested longer practical sessions'],
                    'narrative' => 'Extended workshop slots.',
                ],
                'innovation' => [
                    'points' => ['Introduced digital check-in tablets'],
                    'narrative' => 'Digitization pilot successful.',
                ],
            ],
            'pillar_3_narrative' => 'Pillar 3 learning synthesis and adaptation plans.',
            'pillar_4_monitoring' => [
                'performance' => [
                    'points' => ['On track with 95% target achievement'],
                    'narrative' => 'Targets met.',
                ],
                'data_quality' => [
                    'points' => ['Double-entry verification completed'],
                    'narrative' => 'Zero errors found.',
                ],
                'evaluation' => [
                    'points' => ['Mid-term evaluation scheduled for Q3'],
                    'narrative' => 'Survey tool drafted.',
                ],
            ],
            'pillar_4_narrative' => 'Pillar 4 data quality audit notes.',
            'pillar_5_collaboration' => [
                'project_collab' => [
                    'points' => ['Co-hosted workshop with Sports For Life'],
                    'narrative' => 'Shared field space.',
                ],
                'partnerships' => [
                    'points' => ['MoE signed agreement for facility usage'],
                    'narrative' => 'MOU finalized.',
                ],
                'cross_learning' => [
                    'points' => ['Shared safeguarding best practices across cohorts'],
                    'narrative' => 'Joint review held.',
                ],
            ],
            'pillar_5_narrative' => 'Pillar 5 multi-stakeholder partnership reflections.',
        ];

        $resPost = $this->actingAs($officer)->post(route('projects.entries.store', $project->id), $postData);
        $resPost->assertRedirect(route('programmes.hub'));

        // 3. Verify Database Storage and Bidirectional Sync
        $entry = ActivityEntry::where('activity_title', 'Leadership Academy Induction')->first();
        $this->assertNotNull($entry);
        $this->assertEquals($project->id, $entry->project_id);
        $this->assertEquals($officer->id, $entry->user_id);
        $this->assertEquals('quarter', $entry->period_granularity);

        // JSON Columns
        $this->assertIsArray($entry->pillar_1_achievements);
        $this->assertEquals('Milestones achieved ahead of schedule.', $entry->getSubPillarNarrative(1, 'milestones'));
        $this->assertContains('98% of girls passed entrance assessment', $entry->getPillarBullets(1, 'milestones'));
        $this->assertEquals('Pillar 1 full qualitative context with participant quotes and donor reflections.', $entry->pillar_1_narrative);

        // Synchronized Flat Bullet Points
        $milestoneBullets = $entry->getPoints('achievements_milestones');
        $this->assertContains('98% of girls passed entrance assessment', $milestoneBullets);

        $this->assertEquals('Pillar 1 full qualitative context with participant quotes and donor reflections.', $entry->achievements_narrative);
        $this->assertEquals('Pillar 2 full qualitative risk analysis.', $entry->challenges_narrative);

        // 4. Test Edit Form Pulls and Pre-fills all logged entries
        $resEditForm = $this->actingAs($officer)->get(route('programmes.activities.edit', $entry->token));
        $resEditForm->assertStatus(200);
        $resEditForm->assertSee('Leadership Academy Induction');
        $resEditForm->assertSee('98% of girls passed entrance assessment');
        $resEditForm->assertSee('Milestones achieved ahead of schedule.');
        $resEditForm->assertSee('Rain delay on day 2');
        $resEditForm->assertSee('Weather mitigation plans activated.');
        $resEditForm->assertSee('Faith shared inspiring testimony of resilience');
        $resEditForm->assertSee('Peer coaching increases retention');
        $resEditForm->assertSee('On track with 95% target achievement');
        $resEditForm->assertSee('Co-hosted workshop with Sports For Life');
        $resEditForm->assertSee('MoE signed agreement for facility usage');

        // 5. Test Unassigned Officer cannot access or post to this project
        $otherOfficer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);
        $resUnauthGet = $this->actingAs($otherOfficer)->get(route('projects.entries.create', $project->id));
        $resUnauthGet->assertStatus(403);

        $resUnauthPost = $this->actingAs($otherOfficer)->post(route('projects.entries.store', $project->id), $postData);
        $resUnauthPost->assertStatus(403);
    }

    /**
     * Test Drafts folder saves unfinished/partial logs and allows resuming where one left off.
     */
    public function test_drafts_folder_saves_unfinished_logs_and_resumes_to_submission(): void
    {
        $officer = User::factory()->create(['role' => User::ROLE_PROJECT_OFFICER]);
        $project = Project::create(['name' => 'Drafts Test Project', 'status' => 'active']);
        $project->users()->attach($officer->id);

        // 1. Autosave a completely partial draft (no project_id, no title, no date yet)
        $resDraft1 = $this->actingAs($officer)->postJson(route('programmes.activities.save_draft'), [
            'achievements_milestones' => '• Started drafting milestone notes',
        ]);
        $resDraft1->assertStatus(200)->assertJson(['success' => true]);
        $token = $resDraft1->json('token');
        $this->assertNotEmpty($token);

        // 2. Update the same draft with a title and project
        $resDraft2 = $this->actingAs($officer)->postJson(route('programmes.activities.save_draft'), [
            'draft_token' => $token,
            'project_id' => $project->id,
            'activity_title' => 'Unfinished Community Outreach',
            'achievements_milestones' => '• Started drafting milestone notes',
        ]);
        $resDraft2->assertStatus(200)->assertJson(['success' => true, 'token' => $token]);
        $this->assertEquals(1, ActivityEntry::where('token', $token)->count());

        // 3. Draft appears in Drafts folder, NOT in Activity Logs or Projector
        $resDraftsTab = $this->actingAs($officer)->get(route('programmes.hub', ['tab' => 'drafts']));
        $resDraftsTab->assertStatus(200);
        $resDraftsTab->assertSee('Unfinished Community Outreach');
        $resDraftsTab->assertSee('Continue Editing');

        $resActivitiesTab = $this->actingAs($officer)->get(route('programmes.hub', ['tab' => 'activities']));
        $resActivitiesTab->assertStatus(200);
        $resActivitiesTab->assertDontSee('Unfinished Community Outreach');

        $resProjector = $this->actingAs($officer)->get(route('programmes.projector'));
        $resProjector->assertStatus(200);
        $resProjector->assertDontSee('Started drafting milestone notes');

        // 4. Resume draft from edit route
        $resResume = $this->actingAs($officer)->get(route('programmes.activities.edit', $token));
        $resResume->assertStatus(200);
        $resResume->assertSee('Unfinished Community Outreach');
        $resResume->assertSee('Started drafting milestone notes');

        // 5. Submit the draft to promote it to a submitted activity
        $resSubmit = $this->actingAs($officer)->put(route('programmes.activities.update', $token), [
            'project_id' => $project->id,
            'activity_title' => 'Completed Community Outreach',
            'activity_date' => '2026-05-10',
            'achievements_milestones' => '• Completed milestone notes',
        ]);
        $resSubmit->assertRedirect(route('programmes.hub'));

        $entry = ActivityEntry::where('token', $token)->firstOrFail();
        $this->assertFalse($entry->isDraft());
        $this->assertEquals(ActivityEntry::STATUS_SUBMITTED, $entry->status);

        // No longer in Drafts folder; now in Activity Logs
        $resDraftsAfter = $this->actingAs($officer)->get(route('programmes.hub', ['tab' => 'drafts']));
        $resDraftsAfter->assertSee('0 drafts');
        $resDraftsAfter->assertSee('No saved drafts');
        $resDraftsAfter->assertDontSee('Continue Editing');

        $resActivitiesAfter = $this->actingAs($officer)->get(route('programmes.hub', ['tab' => 'activities']));
        $resActivitiesAfter->assertSee('Completed Community Outreach');
    }
}
