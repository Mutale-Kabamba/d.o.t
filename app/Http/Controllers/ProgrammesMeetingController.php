<?php

namespace App\Http\Controllers;

use App\Models\ActivityEntry;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Services\PptxParserService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProgrammesMeetingController extends Controller
{
    /**
     * 5 Thematic Pillars Configuration matching organizational standards.
     */
    public static array $slidesConfig = [
        'achievements' => [
            'number' => 1,
            'title' => 'Project Achievements',
            'icon' => 'trophy',
            'points_field' => 'achievements_points',
            'narrative_field' => 'achievements_narrative',
            'items' => [
                'achievements_milestones' => [
                    'title' => 'Key Milestones',
                    'prompt' => 'Major milestones since our last review and how they align with the overall project objectives.',
                    'placeholder' => "• Key milestone reached with direct alignment to project goal\n• 98% of target participants completed foundational training\n• 100+ youth leaders mobilized across community zones",
                ],
                'achievements_impact' => [
                    'title' => 'Impact Evidence',
                    'prompt' => 'What evidence do we have that the interventions on each project are creating meaningful change/impact in the communities we serve.',
                    'placeholder' => "• Concrete qualitative & quantitative evidence of change\n• 88% knowledge retention and measurable community adoption\n• Verified reduction in key target risk indicators",
                ],
                'achievements_stories' => [
                    'title' => 'Success Stories',
                    'prompt' => 'Share examples of positive success - attach a story.',
                    'placeholder' => '• Narrative spotlight: Direct personal testimonial or case study demonstrating individual transformation.',
                ],
            ],
        ],
        'challenges' => [
            'number' => 2,
            'title' => 'Challenges & Risks',
            'icon' => 'shield-alert',
            'points_field' => 'challenges_points',
            'narrative_field' => 'challenges_narrative',
            'items' => [
                'challenges_operational' => [
                    'title' => 'Operational Challenges',
                    'prompt' => 'Challenges faced during implementation of the project activities and how they were addressed.',
                    'placeholder' => '• Logistical bottleneck encountered and adaptive measures deployed to resolve it.',
                ],
                'challenges_resources' => [
                    'title' => 'Resource Gaps',
                    'prompt' => 'Addressing critical gaps across human, financial, and technical resources.',
                    'placeholder' => '• Specific technical, staffing, or material deficit identified with mitigation requisition.',
                ],
                'challenges_risks' => [
                    'title' => 'Risk Monitoring',
                    'prompt' => 'Continuous tracking of identified risks and execution of timely mitigation strategies.',
                    'placeholder' => '• Monitored environmental/safeguarding risks with active mitigation protocols in place.',
                ],
            ],
        ],
        'learning' => [
            'number' => 3,
            'title' => 'Learning and Adaptation',
            'icon' => 'lightbulb',
            'points_field' => 'learning_points',
            'narrative_field' => 'learning_narrative',
            'items' => [
                'learning_lessons' => [
                    'title' => 'Lessons Learned',
                    'prompt' => 'Identifying and documenting key insights gained from project activities to guide future implementation.',
                    'placeholder' => '• Strategic discovery and operational insight to incorporate into subsequent programming cycles.',
                ],
                'learning_feedback' => [
                    'title' => 'Community Feedback',
                    'prompt' => 'Are we actively and systematically incorporating feedback from our key stakeholders and participants?',
                    'placeholder' => '• Direct community and participant feedback synthesized into actionable enhancements.',
                ],
                'learning_innovation' => [
                    'title' => 'Innovation',
                    'prompt' => 'Any innovative approaches we should explore and consider to continuously enhance the overall effectiveness of the project.',
                    'placeholder' => '• Novel pedagogical tool or tech-enabled method piloted to accelerate impact.',
                ],
            ],
        ],
        'mne' => [
            'number' => 4,
            'title' => 'Monitoring & Evaluation',
            'icon' => 'chart-bar',
            'points_field' => 'mne_points',
            'narrative_field' => 'mne_narrative',
            'items' => [
                'mne_performance' => [
                    'title' => 'Performance',
                    'prompt' => 'How are we performing against our plans?',
                    'placeholder' => '• Target vs actual metrics: Tracked 94% achievement against quarterly workplan.',
                ],
                'mne_data_quality' => [
                    'title' => 'Data Quality',
                    'prompt' => 'Data quality check systems to ensure accuracy, completeness, and reliability.',
                    'placeholder' => '• Multi-tiered verification protocol conducted with 100% data audit compliance.',
                ],
                'mne_evaluation_plans' => [
                    'title' => 'Evaluation Plans',
                    'prompt' => 'Any evaluation plan for the projects to measure long-term outcomes and impacts.',
                    'placeholder' => '• End-of-cycle evaluation roadmap and longitudinal outcome assessment scheduled.',
                ],
            ],
        ],
        'collab' => [
            'number' => 5,
            'title' => 'Collaboration and Coordination',
            'icon' => 'users',
            'points_field' => 'collab_points',
            'narrative_field' => 'collab_narrative',
            'items' => [
                'collab_projects' => [
                    'title' => 'Project Collaboration',
                    'prompt' => 'How are we collaborating across projects to maximize alignment and shared resources?',
                    'placeholder' => '• Resource-pooling and joint session delivery with adjacent project teams.',
                ],
                'collab_partnerships' => [
                    'title' => 'Partnerships',
                    'prompt' => 'Are there key opportunities to strengthen partnerships with local organisations and stakeholders?',
                    'placeholder' => '• Formalized collaborative agreement with local civic and community partners.',
                ],
                'collab_cross_learning' => [
                    'title' => 'Cross Learning',
                    'prompt' => 'Share critical knowledge and best practices across all active projects to improve programming.',
                    'placeholder' => '• Best practice dissemination workshop held across cross-functional project leads.',
                ],
            ],
        ],
    ];

    /**
     * Show the Project Brief / Quick Activity Entry Form.
     */
    public function index(): View
    {
        $this->ensureDatabaseReady();

        $user = Auth::user();
        $projects = $user 
            ? Project::active()->forUser($user)->orderBy('name')->get() 
            : Project::active()->orderBy('name')->get();

        return view('programmes.project_brief', [
            'slidesConfig' => self::$slidesConfig,
            'projects' => $projects,
            'defaultPeriod' => 'Quarter 2 April, May, June 2026',
        ]);
    }

    /**
     * Store public/quick submission (compatible with both ActivityEntry & legacy ProjectSubmission).
     */
    public function store(Request $request): JsonResponse
    {
        $this->ensureDatabaseReady();

        $validated = $request->validate([
            'project_name' => 'required|string|max:255',
            'officer_name' => 'required|string|max:255',
            'location' => 'nullable|string|max:255',
            'reporting_period' => 'required|string|max:255',

            'achievements_milestones' => 'nullable|string',
            'achievements_impact' => 'nullable|string',
            'achievements_stories' => 'nullable|string',

            'challenges_operational' => 'nullable|string',
            'challenges_resources' => 'nullable|string',
            'challenges_risks' => 'nullable|string',

            'learning_lessons' => 'nullable|string',
            'learning_feedback' => 'nullable|string',
            'learning_innovation' => 'nullable|string',

            'mne_performance' => 'nullable|string',
            'mne_data_quality' => 'nullable|string',
            'mne_evaluation_plans' => 'nullable|string',

            'collab_projects' => 'nullable|string',
            'collab_partnerships' => 'nullable|string',
            'collab_cross_learning' => 'nullable|string',
        ]);

        try {
            // Save to legacy table
            $submission = ProjectSubmission::create($validated);

            // Also create or find Project and create ActivityEntry
            $project = Project::firstOrCreate(
                ['name' => $validated['project_name']],
                ['location' => $validated['location'] ?? null, 'status' => 'active']
            );

            // Combine sub-fields into clean thematic presentation points
            $achievements = array_filter([
                $validated['achievements_milestones'] ?? '',
                $validated['achievements_impact'] ?? '',
                $validated['achievements_stories'] ?? '',
            ]);
            $challenges = array_filter([
                $validated['challenges_operational'] ?? '',
                $validated['challenges_resources'] ?? '',
                $validated['challenges_risks'] ?? '',
            ]);
            $learning = array_filter([
                $validated['learning_lessons'] ?? '',
                $validated['learning_feedback'] ?? '',
                $validated['learning_innovation'] ?? '',
            ]);
            $mne = array_filter([
                $validated['mne_performance'] ?? '',
                $validated['mne_data_quality'] ?? '',
                $validated['mne_evaluation_plans'] ?? '',
            ]);
            $collab = array_filter([
                $validated['collab_projects'] ?? '',
                $validated['collab_partnerships'] ?? '',
                $validated['collab_cross_learning'] ?? '',
            ]);

            ActivityEntry::create([
                'project_id' => $project->id,
                'user_id' => Auth::id(),
                'activity_title' => 'Programmes Review Activity Log',
                'activity_date' => now()->toDateString(),
                'location' => $validated['location'] ?? $project->location,
                'reporting_period' => $validated['reporting_period'],

                'achievements_milestones' => $validated['achievements_milestones'] ?? null,
                'achievements_impact' => $validated['achievements_impact'] ?? null,
                'achievements_stories' => $validated['achievements_stories'] ?? null,
                'achievements_points' => implode("\n", $achievements),
                'achievements_narrative' => $request->input('achievements_narrative') ?: implode("\n\n", $achievements),

                'challenges_operational' => $validated['challenges_operational'] ?? null,
                'challenges_resources' => $validated['challenges_resources'] ?? null,
                'challenges_risks' => $validated['challenges_risks'] ?? null,
                'challenges_points' => implode("\n", $challenges),
                'challenges_narrative' => $request->input('challenges_narrative') ?: implode("\n\n", $challenges),

                'learning_lessons' => $validated['learning_lessons'] ?? null,
                'learning_feedback' => $validated['learning_feedback'] ?? null,
                'learning_innovation' => $validated['learning_innovation'] ?? null,
                'learning_points' => implode("\n", $learning),
                'learning_narrative' => $request->input('learning_narrative') ?: implode("\n\n", $learning),

                'mne_performance' => $validated['mne_performance'] ?? null,
                'mne_data_quality' => $validated['mne_data_quality'] ?? null,
                'mne_evaluation_plans' => $validated['mne_evaluation_plans'] ?? null,
                'mne_points' => implode("\n", $mne),
                'mne_narrative' => $request->input('mne_narrative') ?: implode("\n\n", $mne),

                'collab_projects' => $validated['collab_projects'] ?? null,
                'collab_partnerships' => $validated['collab_partnerships'] ?? null,
                'collab_cross_learning' => $validated['collab_cross_learning'] ?? null,
                'collab_points' => implode("\n", $collab),
                'collab_narrative' => $request->input('collab_narrative') ?: implode("\n\n", $collab),
            ]);

            return response()->json([
                'success' => true,
                'token' => $submission->token,
                'message' => 'Project submission saved successfully.',
                'redirect_url' => route('programmes.success', ['token' => $submission->token]),
            ]);
        } catch (\Throwable $e) {
            Log::error('Project submission error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to save submission: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Confirmation page with single project slide download.
     */
    public function success(string $token): View
    {
        $submission = ProjectSubmission::where('token', $token)->firstOrFail();

        return view('programmes.success', [
            'submission' => $submission,
            'slidesConfig' => self::$slidesConfig,
        ]);
    }

    /**
     * Supervisor Hub: Unified dashboard with Interval Filters, Project Scoping, and Continuous Activity Logging.
     */
    public function hub(Request $request): View
    {
        $this->ensureDatabaseReady();

        $user = Auth::user();
        $isSuperAdmin = $user && $user->hasAdminAccess();

        // 1. Projects Scoping
        $projectsQuery = Project::query()->with(['users', 'parent', 'children', 'activityEntries']);
        if (!$isSuperAdmin && $user) {
            $projectsQuery->forUser($user);
        }
        $projects = $projectsQuery->orderBy('name')->get();
        $departments = Project::where('is_department', true)->with(['children.activityEntries', 'children.users', 'users', 'activityEntries'])->orderBy('name')->get();

        // 2. Interval & Project Filtering
        $interval = $request->query('interval'); // 'all', 'day', 'month', 'quarter', 'year', 'custom'
        if (!$interval) {
            if ($request->has('quarter')) {
                $interval = 'quarter';
            } elseif ($request->has('month')) {
                $interval = 'month';
            } elseif ($request->has('from_date') && $request->has('to_date')) {
                $interval = 'custom';
            } elseif ($request->has('date')) {
                $interval = 'day';
            } else {
                $interval = 'all';
            }
        }
        $selectedProjectId = $request->query('project_id');
        $search = $request->query('q');

        $activitiesQuery = ActivityEntry::with(['project.parent', 'user'])->submitted()->latest('activity_date');

        if (!$isSuperAdmin && $user) {
            $activitiesQuery->forUser($user);
        }

        if ($selectedProjectId && $selectedProjectId !== 'all') {
            $selectedProj = Project::with('children')->find($selectedProjectId);
            if ($selectedProj && $selectedProj->isDepartment()) {
                $activitiesQuery->whereIn('project_id', $selectedProj->descendantProjectIds());
            } else {
                $activitiesQuery->where('project_id', $selectedProjectId);
            }
        }

        if ($search) {
            $activitiesQuery->where(function ($q) use ($search) {
                $q->where('activity_title', 'like', "%{$search}%")
                  ->orWhere('activity_type', 'like', "%{$search}%")
                  ->orWhere('location', 'like', "%{$search}%")
                  ->orWhere('achievements_points', 'like', "%{$search}%")
                  ->orWhere('challenges_points', 'like', "%{$search}%")
                  ->orWhereHas('project', fn($pq) => $pq->where('name', 'like', "%{$search}%"));
            });
        }

        // Apply interval filtering
        $filterParams = [
            'date' => $request->query('date', now()->toDateString()),
            'month' => (int) $request->query('month', now()->month),
            'quarter' => (int) $request->query('quarter', ceil(now()->month / 3)),
            'year' => (int) $request->query('year', now()->year),
            'from_date' => $request->query('from_date'),
            'to_date' => $request->query('to_date'),
        ];
        if ($interval !== 'all') {
            $activitiesQuery->filterInterval($interval, $filterParams);
        }

        $activities = $activitiesQuery->paginate(15)->withQueryString();

        // Legacy submissions (for backward compatibility display if needed)
        $submissions = ProjectSubmission::latest()->get();

        // All users for Super Admin management features
        $allUsers = $isSuperAdmin ? User::with('projects')->orderBy('name')->get() : collect();

        // Active Tab (dashboard, activities, drafts, projects, staff, matrix)
        $currentTab = $request->query('tab', 'dashboard');

        // User's Drafts Folder (all unfinished/saved drafts)
        $drafts = ActivityEntry::with(['project.parent', 'user'])
            ->drafts()
            ->when($user, fn($q) => $q->where('user_id', $user->id))
            ->latest('updated_at')
            ->paginate(15, ['*'], 'drafts_page')
            ->withQueryString();

        // 3. Compute High-Level Metrics for Key Metric Cards
        $allActivitiesInScope = ActivityEntry::with(['project', 'user'])->submitted();
        if (!$isSuperAdmin && $user) {
            $allActivitiesInScope->forUser($user);
        }
        if ($selectedProjectId && $selectedProjectId !== 'all') {
            $selectedProj = Project::with('children')->find($selectedProjectId);
            if ($selectedProj && $selectedProj->isDepartment()) {
                $allActivitiesInScope->whereIn('project_id', $selectedProj->descendantProjectIds());
            } else {
                $allActivitiesInScope->where('project_id', $selectedProjectId);
            }
        }
        if ($interval !== 'all') {
            $allActivitiesInScope->filterInterval($interval, $filterParams);
        }
        $filteredActivities = $allActivitiesInScope->get();

        $operationalProjects = $projects->where('is_department', false);
        $activeProjectsList = $operationalProjects->where('status', 'active');
        $totalActiveProjects = $activeProjectsList->count();
        $fullyReportedProjects = 0;
        $totalPillarsPossible = $totalActiveProjects * 5;
        $totalPillarsReported = 0;

        foreach ($activeProjectsList as $proj) {
            $projActivities = $filteredActivities->where('project_id', $proj->id);

            $p1 = $projActivities->sum(fn($a) => count($a->getPoints('achievements_points'))) > 0;
            $p2 = $projActivities->sum(fn($a) => count($a->getPoints('challenges_points'))) > 0;
            $p3 = $projActivities->sum(fn($a) => count($a->getPoints('learning_points'))) > 0;
            $p4 = $projActivities->sum(fn($a) => count($a->getPoints('mne_points'))) > 0;
            $p5 = $projActivities->sum(fn($a) => count($a->getPoints('collab_points'))) > 0;

            $pillarsCovered = ($p1 ? 1 : 0) + ($p2 ? 1 : 0) + ($p3 ? 1 : 0) + ($p4 ? 1 : 0) + ($p5 ? 1 : 0);
            $totalPillarsReported += $pillarsCovered;
            if ($pillarsCovered === 5) {
                $fullyReportedProjects++;
            }
        }

        $reportingCoverageRate = $totalPillarsPossible > 0 
            ? (int) round(($totalPillarsReported / $totalPillarsPossible) * 100) 
            : 0;

        $metrics = [
            'total_activities' => $filteredActivities->count(),
            'total_projects' => $operationalProjects->count(),
            'active_projects' => $totalActiveProjects,
            'total_departments' => $departments->count(),
            'reporting_coverage_rate' => $reportingCoverageRate,
            'fully_reported_projects' => $fullyReportedProjects,
            'total_pillars_reported' => $totalPillarsReported,
            'total_pillars_possible' => $totalPillarsPossible,
            'total_staff' => $allUsers->count(),
            'total_officers' => $allUsers->where('role', User::ROLE_PROJECT_OFFICER)->count(),
            'total_achievements' => $filteredActivities->sum(fn($a) => count($a->getPoints('achievements_points'))),
            'total_challenges' => $filteredActivities->sum(fn($a) => count($a->getPoints('challenges_points'))),
            'total_learning' => $filteredActivities->sum(fn($a) => count($a->getPoints('learning_points'))),
            'total_mne' => $filteredActivities->sum(fn($a) => count($a->getPoints('mne_points'))),
            'total_collab' => $filteredActivities->sum(fn($a) => count($a->getPoints('collab_points'))),
            'latest_activities' => $filteredActivities->sortByDesc('activity_date')->take(5),
            'project_counts' => $projects->mapWithKeys(fn($p) => [$p->id => $filteredActivities->where('project_id', $p->id)->count()]),
        ];

        return view('programmes.dashboard', [
            'projects' => $projects,
            'departments' => $departments,
            'activities' => $activities,
            'drafts' => $drafts,
            'submissions' => $submissions,
            'slidesConfig' => self::$slidesConfig,
            'interval' => $interval,
            'filterParams' => $filterParams,
            'selectedProjectId' => $selectedProjectId,
            'search' => $search,
            'isSuperAdmin' => $isSuperAdmin,
            'allUsers' => $allUsers,
            'currentUser' => $user,
            'currentTab' => $currentTab,
            'metrics' => $metrics,
        ]);
    }

    /**
     * Show form to log a new continuous activity entry.
     */
    public function createActivity(Request $request): View
    {
        $this->ensureDatabaseReady();

        $user = Auth::user();
        $projects = $user->hasAdminAccess()
            ? Project::active()->with(['parent', 'children'])->orderBy('name')->get()
            : Project::active()->with(['parent', 'children'])->forUser($user)->orderBy('name')->get();

        $preselectedProject = $request->query('project_id') 
            ? $projects->firstWhere('id', $request->query('project_id'))
            : $projects->first();

        return view('projects.entries.form', [
            'projects' => $projects,
            'preselectedProject' => $preselectedProject,
            'slidesConfig' => self::$slidesConfig,
            'activity' => null,
            'isEdit' => false,
            'recentSubmittedEntries' => $this->getRecentSubmittedEntries($user, $projects),
        ]);
    }

    /**
     * Show entry form pre-scoped for a specific project.
     */
    public function createActivityForProject(Request $request, Project $project): View
    {
        $this->ensureDatabaseReady();
        $user = Auth::user();

        if ($user && !$user->canAccessProject($project->id)) {
            abort(403, 'Unauthorized. You are not assigned to this project.');
        }

        $projects = $user->hasAdminAccess()
            ? Project::active()->with(['parent', 'children'])->orderBy('name')->get()
            : Project::active()->with(['parent', 'children'])->forUser($user)->orderBy('name')->get();

        return view('projects.entries.form', [
            'projects' => $projects,
            'preselectedProject' => $project,
            'slidesConfig' => self::$slidesConfig,
            'activity' => null,
            'isEdit' => false,
            'recentSubmittedEntries' => $this->getRecentSubmittedEntries($user, $projects),
        ]);
    }

    /**
     * Helper to fetch recent submitted activity entries across accessible projects.
     */
    protected function getRecentSubmittedEntries($user, $projects)
    {
        if (!$user) return collect();
        return ActivityEntry::with('project')
            ->when(!$user->hasAdminAccess(), fn($q) => $q->whereIn('project_id', $projects->pluck('id')))
            ->latest('activity_date')
            ->latest('created_at')
            ->take(15)
            ->get();
    }

    /**
     * Store new continuous activity entry scoped to a specific project.
     */
    public function storeActivityForProject(Request $request, Project $project): RedirectResponse
    {
        $request->merge(['project_id' => $project->id]);
        return $this->storeActivity($request);
    }

    /**
     * Store new continuous activity entry.
     */
    public function storeActivity(Request $request): RedirectResponse
    {
        $this->ensureDatabaseReady();
        $user = Auth::user();

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'activity_title' => 'required|string|max:255',
            'activity_type' => 'nullable|string|max:50',
            'period_type' => 'nullable|string|max:50',
            'activity_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'period_cadence' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:255',
            'venue' => 'nullable|string|max:255',
            'reporting_period' => 'nullable|string|max:255',
            'period_granularity' => 'nullable|string|in:day,month,quarter,year',

            // Structured JSON Pillar Arrays
            'pillar_1_achievements' => 'nullable|array',
            'pillar_1_narrative' => 'nullable|string',
            'pillar_2_challenges' => 'nullable|array',
            'pillar_2_narrative' => 'nullable|string',
            'pillar_3_learning' => 'nullable|array',
            'pillar_3_narrative' => 'nullable|string',
            'pillar_4_monitoring' => 'nullable|array',
            'pillar_4_narrative' => 'nullable|string',
            'pillar_5_collaboration' => 'nullable|array',
            'pillar_5_narrative' => 'nullable|string',

            // 1. Project Achievements (3 respective sections)
            'achievements_milestones' => 'nullable|string',
            'achievements_impact' => 'nullable|string',
            'achievements_stories' => 'nullable|string',
            'achievements_points' => 'nullable|string',
            'achievements_narrative' => 'nullable|string',

            // 2. Challenges & Risks (3 respective sections)
            'challenges_operational' => 'nullable|string',
            'challenges_resources' => 'nullable|string',
            'challenges_risks' => 'nullable|string',
            'challenges_points' => 'nullable|string',
            'challenges_narrative' => 'nullable|string',

            // 3. Learning & Adaptation (3 respective sections)
            'learning_lessons' => 'nullable|string',
            'learning_feedback' => 'nullable|string',
            'learning_innovation' => 'nullable|string',
            'learning_points' => 'nullable|string',
            'learning_narrative' => 'nullable|string',

            // 4. Monitoring & Evaluation (3 respective sections)
            'mne_performance' => 'nullable|string',
            'mne_data_quality' => 'nullable|string',
            'mne_evaluation_plans' => 'nullable|string',
            'mne_points' => 'nullable|string',
            'mne_narrative' => 'nullable|string',

            // 5. Collaboration & Coordination (3 respective sections)
            'collab_projects' => 'nullable|string',
            'collab_partnerships' => 'nullable|string',
            'collab_cross_learning' => 'nullable|string',
            'collab_points' => 'nullable|string',
            'collab_narrative' => 'nullable|string',
        ]);

        // Scoping check: non-super-admins can only log for assigned projects or their parents
        if (!$user->canAccessProject($validated['project_id'])) {
            abort(403, 'Unauthorized. You are not assigned to this project.');
        }

        $validated['location'] = $validated['location'] ?? $request->input('venue') ?? null;
        unset($validated['venue']);
        $validated['user_id'] = $user->id;
        $validated['activity_type'] = $validated['activity_type'] ?? 'activity';
        if (empty($validated['start_date'])) {
            $validated['start_date'] = $validated['activity_date'] ?? now()->toDateString();
        }
        if (empty($validated['activity_date'])) {
            $validated['activity_date'] = $validated['start_date'] ?? now()->toDateString();
        }
        if (empty($validated['period_type'])) {
            $validated['period_type'] = in_array($validated['activity_type'], ['session', 'class', 'training']) && !empty($validated['end_date'])
                ? 'date_range'
                : 'single_day';
        }
        $validated['status'] = ActivityEntry::STATUS_SUBMITTED;

        $draftToken = $request->input('draft_token');
        if ($draftToken) {
            $existingDraft = ActivityEntry::drafts()
                ->where('token', $draftToken)
                ->where('user_id', $user->id)
                ->first();
            if ($existingDraft) {
                $existingDraft->update($validated);
                return redirect()->route('programmes.hub')->with('success', "Activity '{$existingDraft->activity_title}' logged successfully.");
            }
        }

        $entry = ActivityEntry::create($validated);

        return redirect()->route('programmes.hub')->with('success', "Activity '{$entry->activity_title}' logged successfully.");
    }

    /**
     * Save or autosave an unfinished activity entry into the Drafts folder.
     */
    public function saveDraft(Request $request)
    {
        $this->ensureDatabaseReady();
        $user = Auth::user();

        $validated = $request->validate([
            'project_id' => 'nullable|exists:projects,id',
            'activity_title' => 'nullable|string|max:255',
            'activity_type' => 'nullable|string|max:50',
            'period_type' => 'nullable|string|max:50',
            'activity_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'period_cadence' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:255',
            'venue' => 'nullable|string|max:255',
            'reporting_period' => 'nullable|string|max:255',
            'period_granularity' => 'nullable|string|in:day,month,quarter,year',

            'pillar_1_achievements' => 'nullable|array',
            'pillar_1_narrative' => 'nullable|string',
            'pillar_2_challenges' => 'nullable|array',
            'pillar_2_narrative' => 'nullable|string',
            'pillar_3_learning' => 'nullable|array',
            'pillar_3_narrative' => 'nullable|string',
            'pillar_4_monitoring' => 'nullable|array',
            'pillar_4_narrative' => 'nullable|string',
            'pillar_5_collaboration' => 'nullable|array',
            'pillar_5_narrative' => 'nullable|string',

            'achievements_milestones' => 'nullable|string',
            'achievements_impact' => 'nullable|string',
            'achievements_stories' => 'nullable|string',
            'achievements_points' => 'nullable|string',
            'achievements_narrative' => 'nullable|string',

            'challenges_operational' => 'nullable|string',
            'challenges_resources' => 'nullable|string',
            'challenges_risks' => 'nullable|string',
            'challenges_points' => 'nullable|string',
            'challenges_narrative' => 'nullable|string',

            'learning_lessons' => 'nullable|string',
            'learning_feedback' => 'nullable|string',
            'learning_innovation' => 'nullable|string',
            'learning_points' => 'nullable|string',
            'learning_narrative' => 'nullable|string',

            'mne_performance' => 'nullable|string',
            'mne_data_quality' => 'nullable|string',
            'mne_evaluation_plans' => 'nullable|string',
            'mne_points' => 'nullable|string',
            'mne_narrative' => 'nullable|string',

            'collab_projects' => 'nullable|string',
            'collab_partnerships' => 'nullable|string',
            'collab_cross_learning' => 'nullable|string',
            'collab_points' => 'nullable|string',
            'collab_narrative' => 'nullable|string',
        ]);

        if (!empty($validated['project_id']) && !$user->canAccessProject($validated['project_id'])) {
            abort(403, 'Unauthorized. You are not assigned to this project.');
        }

        $validated['location'] = $validated['location'] ?? $request->input('venue') ?? null;
        unset($validated['venue']);
        $validated['user_id'] = $user->id;
        $validated['status'] = ActivityEntry::STATUS_DRAFT;
        $validated['activity_type'] = $validated['activity_type'] ?? 'activity';

        $draftToken = $request->input('draft_token') ?: $request->input('token');
        $entry = null;

        if ($draftToken) {
            $entry = ActivityEntry::drafts()
                ->where('token', $draftToken)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                    if ($user->hasAdminAccess()) {
                        $q->orWhereNotNull('id');
                    }
                })
                ->first();
        }

        if ($entry) {
            $entry->update($validated);
        } else {
            $entry = ActivityEntry::create($validated);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'token' => $entry->token,
                'saved_at' => $entry->updated_at->format('H:i'),
                'edit_url' => route('programmes.activities.edit', $entry->token),
            ]);
        }

        return redirect()->route('programmes.hub', ['tab' => 'drafts'])
            ->with('success', 'Draft saved to your Drafts folder.');
    }

    /**
     * Show single activity entry narrative and presentation points.
     */
    public function showActivity(string $token): View
    {
        $user = Auth::user();
        $activity = ActivityEntry::with(['project', 'user'])->where('token', $token)->firstOrFail();

        if ($user && !$user->canAccessProject($activity->project_id)) {
            abort(403, 'Unauthorized.');
        }

        return view('programmes.activity_show', [
            'activity' => $activity,
            'slidesConfig' => self::$slidesConfig,
        ]);
    }

    /**
     * Edit activity entry.
     */
    public function editActivity(string $token): View
    {
        $user = Auth::user();
        $activity = ActivityEntry::with('project')->where('token', $token)->firstOrFail();

        if ($user) {
            $canAccess = $activity->project_id
                ? $user->canAccessProject($activity->project_id)
                : ($activity->user_id === $user->id || $user->hasAdminAccess());
            if (!$canAccess) {
                abort(403, 'Unauthorized.');
            }
        }

        $projects = $user->hasAdminAccess()
            ? Project::active()->with(['parent', 'children'])->orderBy('name')->get()
            : Project::active()->with(['parent', 'children'])->forUser($user)->orderBy('name')->get();

        return view('projects.entries.form', [
            'projects' => $projects,
            'preselectedProject' => $activity->project,
            'slidesConfig' => self::$slidesConfig,
            'activity' => $activity,
            'isEdit' => true,
            'recentSubmittedEntries' => $this->getRecentSubmittedEntries($user, $projects),
        ]);
    }

    /**
     * Update activity entry.
     */
    public function updateActivity(Request $request, string $token): RedirectResponse
    {
        $user = Auth::user();
        $activity = ActivityEntry::where('token', $token)->firstOrFail();

        $canAccess = $activity->project_id
            ? $user->canAccessProject($activity->project_id)
            : ($activity->user_id === $user->id || $user->hasAdminAccess());
        if (!$canAccess) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'activity_title' => 'required|string|max:255',
            'activity_type' => 'nullable|string|max:50',
            'period_type' => 'nullable|string|max:50',
            'activity_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'period_cadence' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:255',
            'venue' => 'nullable|string|max:255',
            'reporting_period' => 'nullable|string|max:255',
            'period_granularity' => 'nullable|in:day,month,quarter,year',

            // Structured Pillars (JSON format)
            'pillar_1_achievements' => 'nullable|array',
            'pillar_1_narrative' => 'nullable|string',
            'pillar_2_challenges' => 'nullable|array',
            'pillar_2_narrative' => 'nullable|string',
            'pillar_3_learning' => 'nullable|array',
            'pillar_3_narrative' => 'nullable|string',
            'pillar_4_monitoring' => 'nullable|array',
            'pillar_4_narrative' => 'nullable|string',
            'pillar_5_collaboration' => 'nullable|array',
            'pillar_5_narrative' => 'nullable|string',

            // 1. Project Achievements (3 respective sections)
            'achievements_milestones' => 'nullable|string',
            'achievements_impact' => 'nullable|string',
            'achievements_stories' => 'nullable|string',
            'achievements_points' => 'nullable|string',
            'achievements_narrative' => 'nullable|string',

            // 2. Challenges & Risks (3 respective sections)
            'challenges_operational' => 'nullable|string',
            'challenges_resources' => 'nullable|string',
            'challenges_risks' => 'nullable|string',
            'challenges_points' => 'nullable|string',
            'challenges_narrative' => 'nullable|string',

            // 3. Learning & Adaptation (3 respective sections)
            'learning_lessons' => 'nullable|string',
            'learning_feedback' => 'nullable|string',
            'learning_innovation' => 'nullable|string',
            'learning_points' => 'nullable|string',
            'learning_narrative' => 'nullable|string',

            // 4. Monitoring & Evaluation (3 respective sections)
            'mne_performance' => 'nullable|string',
            'mne_data_quality' => 'nullable|string',
            'mne_evaluation_plans' => 'nullable|string',
            'mne_points' => 'nullable|string',
            'mne_narrative' => 'nullable|string',

            // 5. Collaboration & Coordination (3 respective sections)
            'collab_projects' => 'nullable|string',
            'collab_partnerships' => 'nullable|string',
            'collab_cross_learning' => 'nullable|string',
            'collab_points' => 'nullable|string',
            'collab_narrative' => 'nullable|string',
        ]);

        if (!$user->canAccessProject($validated['project_id'])) {
            abort(403, 'Unauthorized project selected.');
        }

        $validated['location'] = $validated['location'] ?? $request->input('venue') ?? null;
        unset($validated['venue']);
        $validated['activity_type'] = $validated['activity_type'] ?? 'activity';
        if (empty($validated['start_date'])) {
            $validated['start_date'] = $validated['activity_date'] ?? now()->toDateString();
        }
        if (empty($validated['activity_date'])) {
            $validated['activity_date'] = $validated['start_date'] ?? now()->toDateString();
        }
        if (empty($validated['period_type'])) {
            $validated['period_type'] = in_array($validated['activity_type'], ['session', 'class', 'training']) && !empty($validated['end_date'])
                ? 'date_range'
                : 'single_day';
        }

        $wasDraft = $activity->isDraft();
        $validated['status'] = ActivityEntry::STATUS_SUBMITTED;

        $activity->update($validated);

        $msg = $wasDraft
            ? "Draft '{$activity->activity_title}' submitted successfully."
            : "Activity '{$activity->activity_title}' updated successfully.";

        return redirect()->route('programmes.hub')->with('success', $msg);
    }

    /**
     * Delete activity entry.
     */
    public function destroyActivity(string $token): RedirectResponse
    {
        $user = Auth::user();
        $activity = ActivityEntry::where('token', $token)->firstOrFail();

        $canAccess = $activity->project_id
            ? $user->canAccessProject($activity->project_id)
            : ($activity->user_id === $user->id || $user->hasAdminAccess());
        if (!$canAccess) {
            abort(403, 'Unauthorized.');
        }

        $wasDraft = $activity->isDraft();
        $activity->delete();

        $fallback = $wasDraft
            ? route('programmes.hub', ['tab' => 'drafts'])
            : route('programmes.hub', ['tab' => 'activities']);

        return redirect()->back(fallback: $fallback)->with('success', $wasDraft ? 'Draft deleted successfully.' : 'Activity entry deleted successfully.');
    }

    /**
     * Super Admin / MEAL Officer: Create new project.
     */
    public function storeProject(Request $request): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can create projects.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:projects,name',
            'code' => 'nullable|string|max:50',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:projects,id',
            'is_department' => 'nullable|boolean',
            'link_group' => 'nullable|string|max:100',
            'linked_project_id' => 'nullable|exists:projects,id',
            'linked_project_ids' => 'nullable|array',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $isDept = $request->boolean('is_department');
        $linkGroup = $validated['link_group'] ?? null;

        $project = Project::create([
            'name' => $validated['name'],
            'code' => $validated['code'] ?? null,
            'location' => $validated['location'] ?? null,
            'description' => $validated['description'] ?? null,
            'parent_id' => $parentId,
            'link_group' => $linkGroup,
            'is_department' => $isDept,
            'status' => 'active',
        ]);

        // Link with selected sibling project if provided
        $linkedWithIds = array_filter((array) ($request->input('linked_project_ids', [])));
        if ($request->input('linked_project_id')) {
            $linkedWithIds[] = $request->input('linked_project_id');
        }
        $linkedWithIds = array_diff($linkedWithIds, [$project->id]);

        if (!empty($linkedWithIds) && $parentId && !$isDept) {
            $existingGroup = Project::whereIn('id', $linkedWithIds)->whereNotNull('link_group')->value('link_group');
            $grp = $existingGroup ?: ('grp_' . Str::random(8));
            $project->update(['link_group' => $grp]);
            Project::whereIn('id', $linkedWithIds)->where('parent_id', $parentId)->update(['link_group' => $grp]);
        }

        if (!empty($validated['user_ids'])) {
            $project->users()->sync($validated['user_ids']);
        }

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'projects']))->with('success', "Project '{$project->name}' created successfully.");
    }

    /**
     * Super Admin / MEAL Officer: Update project details and team assignments.
     */
    public function updateProject(Request $request, Project $project): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can edit projects.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:projects,name,' . $project->id,
            'code' => 'nullable|string|max:50',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:projects,id',
            'is_department' => 'nullable|boolean',
            'link_group' => 'nullable|string|max:100',
            'linked_project_id' => 'nullable',
            'linked_project_ids' => 'nullable|array',
            'status' => 'required|in:active,archived',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $parentId = $validated['parent_id'] ?? null;
        if ($parentId && (int) $parentId === (int) $project->id) {
            $parentId = null;
        }
        $isDept = $request->boolean('is_department');
        $linkGroup = $validated['link_group'] ?? $project->link_group;

        // Process link with sibling projects under the parent
        $linkedWithIds = array_filter((array) ($request->input('linked_project_ids', [])));
        if ($request->filled('linked_project_id')) {
            $linkedWithIds[] = $request->input('linked_project_id');
        }
        $linkedWithIds = array_diff($linkedWithIds, [$project->id]);

        if (!empty($linkedWithIds) && $parentId && !$isDept) {
            $existingGroup = Project::whereIn('id', array_merge([$project->id], $linkedWithIds))
                ->whereNotNull('link_group')
                ->value('link_group');
            $linkGroup = $existingGroup ?: ('grp_' . Str::random(8));

            Project::whereIn('id', $linkedWithIds)
                ->where('parent_id', $parentId)
                ->update(['link_group' => $linkGroup]);
        } elseif ($request->has('linked_project_id') || $request->has('linked_project_ids')) {
            // User explicitly cleared the link
            $oldGroup = $project->link_group;
            $linkGroup = null;
            if ($oldGroup) {
                $rem = Project::where('link_group', $oldGroup)->where('id', '!=', $project->id)->get();
                if ($rem->count() <= 1) {
                    Project::where('link_group', $oldGroup)->update(['link_group' => null]);
                }
            }
        }

        $project->update([
            'name' => $validated['name'],
            'code' => $validated['code'] ?? null,
            'location' => $validated['location'] ?? null,
            'description' => $validated['description'] ?? null,
            'parent_id' => $parentId,
            'link_group' => $linkGroup,
            'is_department' => $isDept,
            'status' => $validated['status'],
        ]);

        $project->users()->sync($validated['user_ids'] ?? []);

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'projects']))->with('success', "Project '{$project->name}' updated successfully.");
    }

    /**
     * Super Admin / MEAL Officer: Toggle project status (active/archived).
     */
    public function toggleProjectStatus(Project $project): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can archive/restore projects.');
        }

        $newStatus = $project->status === 'active' ? 'archived' : 'active';
        $project->update(['status' => $newStatus]);

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'projects']))->with('success', "Project '{$project->name}' marked as {$newStatus}.");
    }

    /**
     * Super Admin / MEAL Officer: Delete project.
     */
    public function destroyProject(Project $project): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can delete projects.');
        }

        $name = $project->name;
        $project->users()->detach();
        $project->delete();

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'projects']))->with('success', "Project '{$name}' deleted.");
    }

    /**
     * Super Admin / MEAL Officer: Assign/unassign user to project.
     */
    public function assignUserToProject(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'project_id' => 'required|exists:projects,id',
            'user_ids' => 'present|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $project = Project::findOrFail($request->input('project_id'));
        $project->users()->sync($request->input('user_ids'));

        return response()->json([
            'success' => true,
            'message' => "Team assigned to '{$project->name}' successfully.",
        ]);
    }

    /**
     * Super Admin: Create new user account with role and project assignments.
     */
    public function storeUser(Request $request): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can create user accounts.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:6',
            'role' => 'required|in:super_admin,meal_officer,project_officer,project_assistant',
            'project_ids' => 'nullable|array',
            'project_ids.*' => 'exists:projects,id',
        ]);

        $newUser = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
        ]);

        if (!empty($validated['project_ids'])) {
            $newUser->projects()->sync($validated['project_ids']);
        }

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'staff']))->with('success', "User account for '{$newUser->name}' ({$newUser->role_label}) created successfully.");
    }

    /**
     * Super Admin / MEAL Officer: Update existing user account details, credentials, and project assignments.
     */
    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $currentUser = Auth::user();
        if (!$currentUser || !$currentUser->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can edit user accounts.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'password' => 'nullable|string|min:6',
            'role' => 'required|in:super_admin,meal_officer,project_officer,project_assistant',
            'project_ids' => 'nullable|array',
            'project_ids.*' => 'exists:projects,id',
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->role = $validated['role'];

        if (!empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        $user->projects()->sync($validated['project_ids'] ?? []);

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'staff']))->with('success', "User account for '{$user->name}' updated successfully.");
    }

    /**
     * Super Admin / MEAL Officer: Delete user account.
     */
    public function destroyUser(User $user): RedirectResponse
    {
        $currentUser = Auth::user();
        if (!$currentUser || !$currentUser->hasAdminAccess()) {
            abort(403, 'Only Super Admins and MEAL Officers can delete user accounts.');
        }

        if ($user->id === $currentUser->id) {
            return redirect()->back(fallback: route('programmes.hub', ['tab' => 'staff']))->with('error', 'You cannot delete your own account.');
        }

        $name = $user->name;
        $user->projects()->detach();
        $user->delete();

        return redirect()->back(fallback: route('programmes.hub', ['tab' => 'staff']))->with('success', "User account for '{$name}' removed.");
    }

    /**
     * Helper to aggregate presentation data (transposed matrix ready) for Consolidated or Single Project views.
     */
    public function getAggregatedPresentationData(Request $request, ?Project $singleProject = null): array
    {
        $this->ensureDatabaseReady();
        $user = Auth::user();

        // 1. Determine projects to include (excluding parent departments that have child projects)
        if ($singleProject) {
            if ($singleProject->isDepartment() && $singleProject->children()->exists()) {
                $projects = $singleProject->children()->where('status', 'active')->with(['users', 'parent'])->orderBy('name')->get();
            } elseif ($singleProject->isLinked()) {
                $projects = $singleProject->linkedSiblingProjects()->where('status', 'active')->load(['users', 'parent']);
            } else {
                $projects = collect([$singleProject]);
            }
        } else {
            $projectQuery = Project::active()->with(['users', 'parent', 'children']);
            if ($user && !$user->hasAdminAccess()) {
                $projectQuery->forUser($user);
            }
            if ($pId = $request->query('project_id')) {
                if ($pId !== 'all') {
                    $selectedProj = Project::find($pId);
                    if ($selectedProj && $selectedProj->isDepartment()) {
                        $projectQuery->whereIn('id', $selectedProj->descendantProjectIds());
                    } else {
                        $projectQuery->where('id', $pId);
                    }
                }
            }
            $allFetched = $projectQuery->orderBy('name')->get();

            // The parent Project/Departments should not be counted as projects or presented as standalone empty slides
            $projects = $allFetched->filter(function ($p) {
                return !$p->isDepartment() || !$p->children()->exists();
            })->values();
        }

        // 2. Determine interval filter
        $interval = $request->query('interval');
        if (!$interval) {
            if ($request->has('quarter')) {
                $interval = 'quarter';
            } elseif ($request->has('month')) {
                $interval = 'month';
            } elseif ($request->has('from_date') && $request->has('to_date')) {
                $interval = 'custom';
            } elseif ($request->has('date')) {
                $interval = 'day';
            } else {
                $interval = 'all';
            }
        }
        $filterParams = [
            'date' => $request->query('date', now()->toDateString()),
            'month' => (int) $request->query('month', now()->month),
            'quarter' => (int) $request->query('quarter', ceil(now()->month / 3)),
            'year' => (int) $request->query('year', now()->year),
            'from_date' => $request->query('from_date'),
            'to_date' => $request->query('to_date'),
        ];

        // 3. Group linked child projects into composite presentation units
        $groupedUnits = $projects->groupBy(function ($project) {
            if ($project->parent_id && !empty($project->link_group)) {
                return "parent_{$project->parent_id}_group_{$project->link_group}";
            }
            return "project_{$project->id}";
        });

        $projectDataList = [];

        $itemSubKeyMap = [
            'achievements_milestones' => 'milestones',
            'achievements_impact' => 'impact',
            'achievements_stories' => 'stories',
            'challenges_operational' => 'operational',
            'challenges_resources' => 'resources',
            'challenges_risks' => 'risks',
            'learning_lessons' => 'lessons',
            'learning_feedback' => 'feedback',
            'learning_innovation' => 'innovation',
            'mne_performance' => 'performance',
            'mne_data_quality' => 'data_quality',
            'mne_evaluation_plans' => 'evaluation',
            'collab_projects' => 'project_collab',
            'collab_partnerships' => 'partnerships',
            'collab_cross_learning' => 'cross_learning',
        ];

        foreach ($groupedUnits as $unitKey => $unitProjects) {
            $isLinkedGroup = $unitProjects->count() > 1 || ($unitProjects->first()->isLinked());
            $primaryProject = $unitProjects->first();
            $parent = $primaryProject->parent;

            // Formulate composite title: e.g. "Education (Literacy & After Class)"
            if ($isLinkedGroup && $parent) {
                $names = $unitProjects->pluck('name')->all();
                $last = array_pop($names);
                $joined = !empty($names) ? implode(', ', $names) . ' & ' . $last : $last;
                $displayName = "{$parent->name} ({$joined})";
            } elseif ($parent) {
                $displayName = "{$parent->name} ↳ {$primaryProject->name}";
            } else {
                $displayName = $primaryProject->name;
            }

            $officerNames = $unitProjects->flatMap(function ($p) {
                return $p->users->pluck('name');
            })->unique()->filter()->implode(', ');

            if (empty($officerNames)) {
                $officerNames = $primaryProject->lead_officer_name;
            }

            $location = $primaryProject->location ?? $parent?->location ?? 'Zambia';

            // Structure to hold aggregated bullet points, 3 sub-sections, and narrative per theme
            $themePoints = [
                'achievements' => [],
                'challenges' => [],
                'learning' => [],
                'mne' => [],
                'collab' => [],
            ];
            $themeSections = [];
            $themeNarratives = [
                'achievements' => [],
                'challenges' => [],
                'learning' => [],
                'mne' => [],
                'collab' => [],
            ];
            $themeNarrativeText = [];

            foreach (self::$slidesConfig as $themeKey => $themeConfig) {
                $themeSections[$themeKey] = [];
                foreach ($themeConfig['items'] as $itemKey => $item) {
                    $themeSections[$themeKey][$itemKey] = [
                        'title' => $item['title'],
                        'prompt' => $item['prompt'],
                        'points' => [],
                        'narratives' => [],
                        'narrative' => '',
                    ];
                }
            }

            $totalEntriesCount = 0;

            foreach ($unitProjects as $pItem) {
                $entriesQuery = $pItem->activityEntries()->submitted();
                if ($interval !== 'all') {
                    $entriesQuery->filterInterval($interval, $filterParams);
                }
                $entries = $entriesQuery->get();
                $totalEntriesCount += $entries->count();

                foreach ($entries as $entry) {
                    $actTitle = trim($entry->activity_title ?? '');

                    foreach (self::$slidesConfig as $themeKey => $themeConfig) {
                        $pField = $themeConfig['points_field'];
                        $nField = $themeConfig['narrative_field'];
                        $pillarNum = $themeConfig['number'];

                        // Aggregate per sub-section
                        foreach ($themeConfig['items'] as $itemKey => $item) {
                            $subKey = $itemSubKeyMap[$itemKey] ?? null;

                            if ($subKey) {
                                $subPts = $entry->getPillarBullets($pillarNum, $subKey);
                                if (!empty($subPts)) {
                                    foreach ($subPts as $pt) {
                                        $formattedPt = $isLinkedGroup
                                            ? Project::formatLinkedBullet($pt, $actTitle, $pItem->name)
                                            : (!empty($actTitle) && !str_starts_with($pt, "{$actTitle}:") ? "{$actTitle}: {$pt}" : $pt);
                                        $themeSections[$themeKey][$itemKey]['points'][] = $formattedPt;
                                    }
                                }

                                $subNarrative = $entry->getSubPillarNarrative($pillarNum, $subKey);
                                if (!empty($subNarrative)) {
                                    $narrWithProj = $isLinkedGroup ? "{$pItem->name}: {$subNarrative}" : $subNarrative;
                                    if (!in_array($narrWithProj, $themeSections[$themeKey][$itemKey]['narratives'])) {
                                        $themeSections[$themeKey][$itemKey]['narratives'][] = $narrWithProj;
                                    }
                                }
                            } elseif (!empty($entry->{$itemKey})) {
                                $pts = ActivityEntry::extractBulletPoints($entry->{$itemKey});
                                if (!empty($pts)) {
                                    foreach ($pts as $pt) {
                                        $formattedPt = $isLinkedGroup
                                            ? Project::formatLinkedBullet($pt, $actTitle, $pItem->name)
                                            : (!empty($actTitle) && !str_starts_with($pt, "{$actTitle}:") ? "{$actTitle}: {$pt}" : $pt);
                                        $themeSections[$themeKey][$itemKey]['points'][] = $formattedPt;
                                    }
                                }
                            }
                        }

                        // Also aggregate general points
                        $pts = $entry->getPoints($pField);
                        if (!empty($pts)) {
                            foreach ($pts as $pt) {
                                $formattedPt = $isLinkedGroup
                                    ? Project::formatLinkedBullet($pt, $actTitle, $pItem->name)
                                    : (!empty($actTitle) && !str_starts_with($pt, "{$actTitle}:") ? "{$actTitle}: {$pt}" : $pt);
                                $themePoints[$themeKey][] = $formattedPt;
                            }
                        }

                        if (!empty($entry->{$nField})) {
                            $narrativeVal = trim($entry->{$nField});
                            if (!empty($narrativeVal)) {
                                $narrWithProj = $isLinkedGroup ? "{$pItem->name}: {$narrativeVal}" : $narrativeVal;
                                if (!in_array($narrWithProj, $themeNarratives[$themeKey])) {
                                    $themeNarratives[$themeKey][] = $narrWithProj;
                                }
                            }
                        }
                    }
                }

                // Fallback to legacy project_submission if no continuous entries found yet
                if ($entries->isEmpty()) {
                    $legacy = ProjectSubmission::where('project_name', $pItem->name)->first();
                    if ($legacy) {
                        foreach (self::$slidesConfig as $themeKey => $themeConfig) {
                            foreach ($themeConfig['items'] as $itemKey => $item) {
                                $pts = $legacy->getPoints($itemKey);
                                if (!empty($pts)) {
                                    foreach ($pts as $pt) {
                                        $formattedPt = $isLinkedGroup
                                            ? Project::formatLinkedBullet($pt, '', $pItem->name)
                                            : $pt;
                                        $themeSections[$themeKey][$itemKey]['points'][] = $formattedPt;
                                        $themePoints[$themeKey][] = $formattedPt;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // De-duplicate points preserving order and compile narrative texts
            foreach (self::$slidesConfig as $themeKey => $themeConfig) {
                $themePoints[$themeKey] = array_values(array_unique($themePoints[$themeKey]));
                foreach ($themeConfig['items'] as $itemKey => $item) {
                    $themeSections[$themeKey][$itemKey]['points'] = array_values(array_unique($themeSections[$themeKey][$itemKey]['points']));
                    $themeSections[$themeKey][$itemKey]['narrative'] = implode("\n\n", array_unique(array_filter($themeSections[$themeKey][$itemKey]['narratives'])));
                }
                $themeNarrativeText[$themeKey] = implode("\n\n", array_unique(array_filter($themeNarratives[$themeKey])));
            }

            $projectDataList[] = [
                'project' => $primaryProject,
                'projects' => $unitProjects,
                'is_linked_group' => $isLinkedGroup,
                'project_name' => $displayName,
                'officer_name' => $officerNames,
                'location' => $location,
                'theme_points' => $themePoints,
                'theme_sections' => $themeSections,
                'theme_narratives' => $themeNarratives,
                'theme_narrative_text' => $themeNarrativeText,
                'entries_count' => $totalEntriesCount,
            ];
        }

        // Period title for slides and exports
        $periodTitle = match ($interval) {
            'day' => 'Day: ' . Carbon::parse($filterParams['date'])->format('d M Y'),
            'month' => Carbon::create($filterParams['year'], $filterParams['month'], 1)->format('F Y'),
            'quarter' => (function () use ($filterParams) {
                $q = (int) ($filterParams['quarter'] ?? ceil(now()->month / 3));
                $qMonths = match ($q) {
                    1 => 'January - March',
                    2 => 'April - June',
                    3 => 'July - September',
                    4 => 'October - December',
                    default => '',
                };
                return "Quarter {$q}" . ($qMonths ? " ({$qMonths})" : '') . " {$filterParams['year']}";
            })(),
            'year' => "Annual {$filterParams['year']}",
            'custom' => (!empty($filterParams['from_date']) && !empty($filterParams['to_date']))
                ? Carbon::parse($filterParams['from_date'])->format('d M Y') . ' — ' . Carbon::parse($filterParams['to_date'])->format('d M Y')
                : 'Custom Date Range',
            'all' => 'All Time Comprehensive Review' . (!empty($filterParams['year']) && $request->has('year') ? " ({$filterParams['year']})" : ''),
            default => 'All Time Comprehensive Review',
        };

        return [
            'projects' => $projects,
            'projectDataList' => $projectDataList,
            'slidesConfig' => self::$slidesConfig,
            'periodTitle' => $periodTitle,
            'interval' => $interval,
            'isSingleProject' => (bool) $singleProject,
            'singleProject' => $singleProject,
        ];
    }

    /**
     * Build balanced, paginated slide batches for Consolidated Presentation PDF to prevent DomPDF overflow/blank pages.
     */
    public static function buildConsolidatedSlideBatches(array $projectDataList, array $slidesConfig, int $maxPointsPerSection = 4): array
    {
        $projectPairs = !empty($projectDataList) ? array_chunk($projectDataList, 2) : [[]];
        $slideDeck = [];

        foreach ($slidesConfig as $slideKey => $slide) {
            foreach ($projectPairs as $pairIdx => $pairProjects) {
                $maxParts = 1;
                foreach ($pairProjects as $pData) {
                    $sections = $pData['theme_sections'][$slideKey] ?? [];
                    foreach ($sections as $sec) {
                        $cnt = count($sec['points'] ?? []);
                        $parts = (int) ceil($cnt / $maxPointsPerSection);
                        if ($parts > $maxParts) {
                            $maxParts = $parts;
                        }
                    }
                    $themePts = $pData['theme_points'][$slideKey] ?? [];
                    $ptsParts = (int) ceil(count($themePts) / ($maxPointsPerSection * 2));
                    if ($ptsParts > $maxParts) {
                        $maxParts = $ptsParts;
                    }
                }

                for ($part = 0; $part < $maxParts; $part++) {
                    $chunkProjectsData = [];
                    foreach ($pairProjects as $pData) {
                        $pCopy = $pData;
                        $pCopy['theme_sections'][$slideKey] = [];
                        $sections = $pData['theme_sections'][$slideKey] ?? [];

                        foreach ($sections as $itemKey => $sec) {
                            $allPts = $sec['points'] ?? [];
                            $slicePts = array_slice($allPts, $part * $maxPointsPerSection, $maxPointsPerSection);
                            $secCopy = $sec;
                            $secCopy['points'] = $slicePts;

                            if ($part !== $maxParts - 1) {
                                $secCopy['media_links'] = [];
                            }
                            if ($part < $maxParts - 1) {
                                $secCopy['narrative'] = '';
                            }
                            $pCopy['theme_sections'][$slideKey][$itemKey] = $secCopy;
                        }

                        $themePts = $pData['theme_points'][$slideKey] ?? [];
                        $pCopy['theme_points'][$slideKey] = array_slice($themePts, $part * ($maxPointsPerSection * 2), $maxPointsPerSection * 2);

                        if ($part < $maxParts - 1) {
                            $pCopy['theme_narrative_text'][$slideKey] = '';
                        }

                        $chunkProjectsData[] = $pCopy;
                    }

                    $slideDeck[] = [
                        'slideKey' => $slideKey,
                        'slide' => $slide,
                        'pairIdx' => $pairIdx,
                        'totalPairs' => count($projectPairs),
                        'part' => $part + 1,
                        'totalParts' => $maxParts,
                        'projects' => $chunkProjectsData,
                    ];
                }
            }
        }

        return $slideDeck;
    }

    /**
     * Build balanced, paginated slide batches for Single Isolated Project PDF to prevent overflow.
     */
    public static function buildSingleProjectSlideBatches(array $pData, array $slidesConfig, int $maxPointsPerSection = 6): array
    {
        $slideDeck = [];

        foreach ($slidesConfig as $slideKey => $slide) {
            $sections = $pData['theme_sections'][$slideKey] ?? [];
            $maxParts = 1;
            foreach ($sections as $sec) {
                $cnt = count($sec['points'] ?? []);
                $parts = (int) ceil($cnt / $maxPointsPerSection);
                if ($parts > $maxParts) {
                    $maxParts = $parts;
                }
            }

            for ($part = 0; $part < $maxParts; $part++) {
                $pCopy = $pData;
                $pCopy['theme_sections'][$slideKey] = [];

                foreach ($sections as $itemKey => $sec) {
                    $allPts = $sec['points'] ?? [];
                    $slicePts = array_slice($allPts, $part * $maxPointsPerSection, $maxPointsPerSection);
                    $secCopy = $sec;
                    $secCopy['points'] = $slicePts;

                    if ($part !== $maxParts - 1) {
                        $secCopy['media_links'] = [];
                    }
                    if ($part < $maxParts - 1) {
                        $secCopy['narrative'] = '';
                    }
                    $pCopy['theme_sections'][$slideKey][$itemKey] = $secCopy;
                }

                if ($part < $maxParts - 1) {
                    $pCopy['theme_narrative_text'][$slideKey] = '';
                }

                $slideDeck[] = [
                    'slideKey' => $slideKey,
                    'slide' => $slide,
                    'part' => $part + 1,
                    'totalParts' => $maxParts,
                    'pData' => $pCopy,
                ];
            }
        }

        return $slideDeck;
    }

    /**
     * Live Fullscreen Web Projector Mode (Transposed Matrix Layout: Columns = Projects, Rows = Thematic Sub-items).
     */
    public function projector(Request $request): View
    {
        $data = $this->getAggregatedPresentationData($request);

        return view('programmes.projector', [
            'projects' => $data['projects'],
            'projectDataList' => $data['projectDataList'],
            'slidesConfig' => $data['slidesConfig'],
            'quarter' => $data['periodTitle'],
            'interval' => $data['interval'],
            'isSingleProject' => false,
        ]);
    }

    /**
     * Live Fullscreen Web Projector Mode for Single Isolated Project.
     */
    public function singleProjector(Request $request, Project $project): View
    {
        $user = Auth::user();
        if ($user && !$user->canAccessProject($project)) {
            abort(403, 'Unauthorized.');
        }

        $data = $this->getAggregatedPresentationData($request, $project);

        return view('programmes.projector', [
            'projects' => $data['projects'],
            'projectDataList' => $data['projectDataList'],
            'slidesConfig' => $data['slidesConfig'],
            'quarter' => $data['periodTitle'],
            'interval' => $data['interval'],
            'isSingleProject' => true,
            'singleProject' => $project,
        ]);
    }

    /**
     * Export Consolidated PowerPoint (.pptx) Presentation with Transposed Matrix Layout.
     */
    public function exportConsolidatedPptx(Request $request): StreamedResponse
    {
        $data = $this->getAggregatedPresentationData($request);
        return $this->buildPptxPresentationStream($data, 'PIFZ_Consolidated_Programmes_Meeting');
    }

    /**
     * Export Isolated Single Project PowerPoint (.pptx) Presentation.
     */
    public function exportSingleProjectPptx(Request $request, Project $project): StreamedResponse
    {
        $user = Auth::user();
        if ($user && !$user->canAccessProject($project)) {
            abort(403, 'Unauthorized.');
        }

        $data = $this->getAggregatedPresentationData($request, $project);
        $slug = Str::slug($project->name . '_Presentation');
        return $this->buildPptxPresentationStream($data, $slug);
    }

    /**
     * Core PPTX Builder with Transposed Matrix ($X \leftrightarrow Y$) Layout.
     */
    protected function buildPptxPresentationStream(array $data, string $filenamePrefix): StreamedResponse
    {
        $ppt = new \PhpOffice\PhpPresentation\PhpPresentation();
        $ppt->getLayout()->setDocumentLayout(\PhpOffice\PhpPresentation\DocumentLayout::LAYOUT_SCREEN_16X9);

        $projectDataList = $data['projectDataList'];
        $slidesConfig = $data['slidesConfig'];
        $periodTitle = $data['periodTitle'];

        // Slide 1: Cover Slide
        $cover = $ppt->getActiveSlide();

        $bar = $cover->createRichTextShape();
        $bar->setOffsetX(0)->setOffsetY(0)->setWidth(15)->setHeight(540);
        $bar->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));

        if (file_exists(public_path('logos/logo3.png'))) {
            $logoShape = new \PhpOffice\PhpPresentation\Shape\Drawing\File();
            $logoShape->setName('Logo 3')
                      ->setPath(public_path('logos/logo3.png'))
                      ->setHeight(48)
                      ->setOffsetX(50)
                      ->setOffsetY(35);
            $cover->addShape($logoShape);
        }

        $titleShape = $cover->createRichTextShape();
        $titleShape->setOffsetX(50)->setOffsetY(95)->setWidth(860)->setHeight(55);
        $t1 = $titleShape->createTextRun('Play It Forward Zambia');
        $t1->getFont()->setBold(true)->setSize(34)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF0F172A'));

        $subShape = $cover->createRichTextShape();
        $subShape->setOffsetX(50)->setOffsetY(155)->setWidth(860)->setHeight(40);
        $t2 = $subShape->createTextRun($data['isSingleProject'] ? $data['singleProject']->name : 'Programmes Meeting');
        $t2->getFont()->setBold(true)->setSize(22)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));

        $periodShape = $cover->createRichTextShape();
        $periodShape->setOffsetX(50)->setOffsetY(200)->setWidth(860)->setHeight(35);
        $t3 = $periodShape->createTextRun($periodTitle);
        $t3->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF1D4ED8'));

        $projBox = $cover->createRichTextShape();
        $projBox->setOffsetX(50)->setOffsetY(250)->setWidth(840)->setHeight(230);
        $projBox->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FFF8FAFC'));
        $projBox->getBorder()->setColor(new \PhpOffice\PhpPresentation\Style\Color('FFE2E8F0'))->setLineStyle(\PhpOffice\PhpPresentation\Style\Border::LINE_SINGLE);

        $pHeader = $projBox->createTextRun("Compiled Active Projects (" . count($projectDataList) . " Projects):\n\n");
        $pHeader->getFont()->setBold(true)->setSize(12)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF64748B'));

        foreach ($projectDataList as $pData) {
            $pRun = $projBox->createTextRun("• {$pData['project_name']} ({$pData['officer_name']})\n");
            $pRun->getFont()->setSize(11)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF1E293B'));
        }

        $projectColors = ['FF2563EB', 'FF059669', 'FF7C3AED', 'FFD97706', 'FF0891B2', 'FFE11D48'];
        $projectChunks = !empty($projectDataList) ? array_chunk($projectDataList, 2) : [[]];
        $totalChunks = count($projectChunks);

        // Slides: 5 Thematic Pillars (2 Projects Per Slide)
        foreach ($slidesConfig as $slideKey => $slideConfig) {
            foreach ($projectChunks as $chunkIdx => $chunkProjects) {
                $slide = $ppt->createSlide();

                // Left Bar
                $sBar = $slide->createRichTextShape();
                $sBar->setOffsetX(0)->setOffsetY(0)->setWidth(15)->setHeight(540);
                $sBar->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));

                // Top Right Logo 3
                if (file_exists(public_path('logos/logo3.png'))) {
                    $logo3Shape = new \PhpOffice\PhpPresentation\Shape\Drawing\File();
                    $logo3Shape->setName('Logo 3')
                               ->setPath(public_path('logos/logo3.png'))
                               ->setHeight(32)
                               ->setOffsetX(800)
                               ->setOffsetY(18);
                    $slide->addShape($logo3Shape);
                }

                // Slide Header
                $hShape = $slide->createRichTextShape();
                $hShape->setOffsetX(45)->setOffsetY(18)->setWidth(740)->setHeight(65);
                $partSuffix = $totalChunks > 1 ? " • PART " . ($chunkIdx + 1) . " OF {$totalChunks}" : "";
                $metaRun = $hShape->createTextRun("PILLAR {$slideConfig['number']} OF 5 • " . strtoupper($periodTitle) . "{$partSuffix}\n");
                $metaRun->getFont()->setBold(true)->setSize(9)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));
                $titleRun = $hShape->createTextRun($slideConfig['title']);
                $titleRun->getFont()->setBold(true)->setSize(20)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF0F172A'));

                // Dynamic 2-Column Transposed Layout:
                $chunkCount = max(1, count($chunkProjects));
                $availableWidth = 880;
                $startX = 45;
                $gap = 16;
                $colWidth = ($chunkCount === 1) ? 880 : ($availableWidth - $gap) / 2;

                // Project Column Headers (2 Projects Per Slide)
                foreach ($chunkProjects as $pIdx => $pData) {
                    $globalIdx = ($chunkIdx * 2) + $pIdx;
                    $pColor = $projectColors[$globalIdx % count($projectColors)];
                    $curX = $startX + ($pIdx * ($colWidth + $gap));

                    $colHeader = $slide->createRichTextShape();
                    $colHeader->setOffsetX($curX)->setOffsetY(85)->setWidth($colWidth)->setHeight(45);
                    $colHeader->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FFF8FAFC'));
                    $colHeader->getBorder()->setColor(new \PhpOffice\PhpPresentation\Style\Color('FFCBD5E1'))->setLineStyle(\PhpOffice\PhpPresentation\Style\Border::LINE_SINGLE);

                    $projTitleRun = $colHeader->createTextRun($pData['project_name'] . "\n");
                    $projTitleRun->getFont()->setBold(true)->setSize(11.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color($pColor));

                    $officerText = "Lead: " . $pData['officer_name'] . (!empty($pData['location']) ? " • " . $pData['location'] : "");
                    $officerRun = $colHeader->createTextRun($officerText);
                    $officerRun->getFont()->setSize(9)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF64748B'));
                }

                // Project Content Cells (Rows = Content / Presentation Points per project)
                $currY = 138;
                $cellHeight = 360;

                foreach ($chunkProjects as $pIdx => $pData) {
                    $globalIdx = ($chunkIdx * 2) + $pIdx;
                    $pColor = $projectColors[$globalIdx % count($projectColors)];
                    $curX = $startX + ($pIdx * ($colWidth + $gap));

                    $cell = $slide->createRichTextShape();
                    $cell->setOffsetX($curX)->setOffsetY($currY)->setWidth($colWidth)->setHeight($cellHeight);
                    $cell->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FFFFFFFF'));
                    $cell->getBorder()->setColor(new \PhpOffice\PhpPresentation\Style\Color('FFE2E8F0'))->setLineStyle(\PhpOffice\PhpPresentation\Style\Border::LINE_SINGLE);

                    $sections = $pData['theme_sections'][$slideKey] ?? [];
                    $hasAnySectionPoints = false;

                    foreach ($sections as $itemKey => $section) {
                        if (!empty($section['points']) || !empty($section['narrative'])) {
                            $hasAnySectionPoints = true;
                            $sTitleRun = $cell->createTextRun("▶ {$section['title']}\n");
                            $sTitleRun->getFont()->setBold(true)->setSize(9.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color($pColor));

                            foreach ($section['points'] as $pt) {
                                $cleanPt = ActivityEntry::formatPointText($pt);
                                $ptRun = $cell->createTextRun("  • {$cleanPt}\n");
                                $ptRun->getFont()->setSize(8.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF1E293B'));
                            }

                            if (!empty($section['narrative'])) {
                                $cleanNarr = ActivityEntry::formatPointText($section['narrative']);
                                $narrRun = $cell->createTextRun("  [Summary: {$cleanNarr}]\n");
                                $narrRun->getFont()->setItalic(true)->setSize(7.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF64748B'));
                            }

                            $cell->createTextRun("\n");
                        }
                    }

                    // Fallback to theme_points if sections were empty
                    if (!$hasAnySectionPoints) {
                        $pts = $pData['theme_points'][$slideKey] ?? [];
                        if (!empty($pts)) {
                            foreach ($pts as $pt) {
                                $cleanPt = ActivityEntry::formatPointText($pt);
                                $ptRun = $cell->createTextRun("• {$cleanPt}\n\n");
                                $ptRun->getFont()->setSize(8.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF1E293B'));
                            }
                        } else {
                            $emptyRun = $cell->createTextRun("No key presentation points recorded for this period.\n\n");
                            $emptyRun->getFont()->setItalic(true)->setSize(8.5)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF94A3B8'));
                        }
                    }
                }
            }
        }

        // Slide 7: Thank You Slide
        $thankSlide = $ppt->createSlide();
        $tBar = $thankSlide->createRichTextShape();
        $tBar->setOffsetX(0)->setOffsetY(0)->setWidth(15)->setHeight(540);
        $tBar->getFill()->setFillType(\PhpOffice\PhpPresentation\Style\Fill::FILL_SOLID)->setStartColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));

        if (file_exists(public_path('logos/logo3.png'))) {
            $tLogo = new \PhpOffice\PhpPresentation\Shape\Drawing\File();
            $tLogo->setName('Thank You Logo')
                  ->setPath(public_path('logos/logo3.png'))
                  ->setHeight(60)
                  ->setOffsetX(420)
                  ->setOffsetY(100);
            $thankSlide->addShape($tLogo);
        }

        $tyShape = $thankSlide->createRichTextShape();
        $tyShape->setOffsetX(100)->setOffsetY(180)->setWidth(760)->setHeight(240);

        $tyText = $tyShape->createTextRun("Thank You!\n");
        $tyText->getFont()->setBold(true)->setSize(40)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF0F172A'));

        $tySub = $tyShape->createTextRun("Play It Forward Zambia\n\n");
        $tySub->getFont()->setBold(true)->setSize(22)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF2563EB'));

        $tyQuote = $tyShape->createTextRun("Inspiring and empowering young people and their communities through the power of education, health, and sport.\n\n");
        $tyQuote->getFont()->setSize(14)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF475569'));

        $tyPeriod = $tyShape->createTextRun($periodTitle);
        $tyPeriod->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpPresentation\Style\Color('FF1D4ED8'));

        $filename = $filenamePrefix . '_' . date('Ymd_His') . '.pptx';

        $oWriter = \PhpOffice\PhpPresentation\IOFactory::createWriter($ppt, 'PowerPoint2007');

        return response()->streamDownload(function () use ($oWriter) {
            $oWriter->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Export Consolidated Programmes Report PDF (Standard A4 Portrait).
     */
    public function exportConsolidatedPresentation(Request $request): Response
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $fontDir = storage_path('fonts');
        if (!is_dir($fontDir)) {
            @mkdir($fontDir, 0775, true);
        }

        $data = $this->getAggregatedPresentationData($request);

        $logo3Path = public_path('logos/logo3.png');
        $logo3Base64 = file_exists($logo3Path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logo3Path)) : '';

        $chrootPaths = array_values(array_filter([
            realpath(base_path()) ?: base_path(),
            base_path(),
            public_path(),
            storage_path(),
            sys_get_temp_dir(),
        ]));

        $pdf = Pdf::loadView('pdf.consolidated_presentation_pdf', [
            'projects' => $data['projects'],
            'projectDataList' => $data['projectDataList'],
            'slidesConfig' => $data['slidesConfig'],
            'meetingTitle' => 'Play It Forward Zambia',
            'meetingSubtitle' => 'Programmes Report',
            'quarter' => $data['periodTitle'],
            'generatedDate' => now()->format('F j, Y'),
            'isSingleProject' => false,
            'logo3Base64' => $logo3Base64,
        ])->setPaper('a4', 'portrait')
          ->setOption([
              'isHtml5ParserEnabled' => true,
              'isRemoteEnabled' => true,
              'defaultFont' => 'Helvetica',
              'fontDir' => $fontDir,
              'fontCache' => $fontDir,
              'tempDir' => sys_get_temp_dir(),
              'chroot' => $chrootPaths,
          ]);

        $periodSlug = Str::slug($data['periodTitle']);
        $filename = 'PIFZ_Programmes_Report_' . ($periodSlug ? $periodSlug . '_' : '') . date('Ymd_His') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Export Isolated Single Project Report PDF (Standard A4 Portrait).
     */
    public function exportSingleProjectPdf(Request $request, Project $project): Response
    {
        $user = Auth::user();
        if ($user && !$user->canAccessProject($project)) {
            abort(403, 'Unauthorized.');
        }

        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $fontDir = storage_path('fonts');
        if (!is_dir($fontDir)) {
            @mkdir($fontDir, 0775, true);
        }

        $data = $this->getAggregatedPresentationData($request, $project);

        $logo3Path = public_path('logos/logo3.png');
        $logo3Base64 = file_exists($logo3Path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logo3Path)) : '';

        $chrootPaths = array_values(array_filter([
            realpath(base_path()) ?: base_path(),
            base_path(),
            public_path(),
            storage_path(),
            sys_get_temp_dir(),
        ]));

        $pdf = Pdf::loadView('pdf.single_project_presentation_pdf', [
            'project' => $project,
            'projectDataList' => $data['projectDataList'],
            'slidesConfig' => $data['slidesConfig'],
            'periodTitle' => $data['periodTitle'],
            'generatedDate' => now()->format('d M Y, H:i'),
            'logo3Base64' => $logo3Base64,
        ])->setPaper('a4', 'portrait')
          ->setOption([
              'isHtml5ParserEnabled' => true,
              'isRemoteEnabled' => true,
              'defaultFont' => 'Helvetica',
              'fontDir' => $fontDir,
              'fontCache' => $fontDir,
              'tempDir' => sys_get_temp_dir(),
              'chroot' => $chrootPaths,
          ]);

        $periodSlug = Str::slug($data['periodTitle']);
        $filename = Str::slug($project->name . '_Report') . '_' . ($periodSlug ? $periodSlug . '_' : '') . date('Ymd_His') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Legacy Single PDF export by token (Standard A4 Portrait).
     */
    public function exportSinglePdfByToken(string $token): Response
    {
        $submission = ProjectSubmission::where('token', $token)->firstOrFail();

        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $fontDir = storage_path('fonts');
        if (!is_dir($fontDir)) {
            @mkdir($fontDir, 0775, true);
        }

        $logo3Path = public_path('logos/logo3.png');
        $logo3Base64 = file_exists($logo3Path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logo3Path)) : '';

        $chrootPaths = array_values(array_filter([
            realpath(base_path()) ?: base_path(),
            base_path(),
            public_path(),
            storage_path(),
            sys_get_temp_dir(),
        ]));

        $pdf = Pdf::loadView('pdf.single_project_presentation_pdf', [
            'submission' => $submission,
            'slidesConfig' => self::$slidesConfig,
            'periodTitle' => $submission->reporting_period ?? 'All Time Comprehensive Review',
            'generatedDate' => now()->format('d M Y, H:i'),
            'logo3Base64' => $logo3Base64,
        ])->setPaper('a4', 'portrait')
          ->setOption([
              'isHtml5ParserEnabled' => true,
              'isRemoteEnabled' => true,
              'defaultFont' => 'Helvetica',
              'fontDir' => $fontDir,
              'fontCache' => $fontDir,
              'tempDir' => sys_get_temp_dir(),
              'chroot' => $chrootPaths,
          ]);

        $filename = Str::slug($submission->project_name . '_Report') . '_' . date('Ymd_His') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Parse PowerPoint file and return JSON to autofill brief.
     */
    public function parsePptx(Request $request, PptxParserService $parser): JsonResponse
    {
        $request->validate([
            'pptx_file' => 'required|file|max:51200',
        ]);

        try {
            $file = $request->file('pptx_file');
            $parsedProjects = $parser->parse($file->getRealPath());

            if (empty($parsedProjects)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No matching project slide data could be parsed from the uploaded PowerPoint file.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'project' => $parsedProjects[0],
                'all_projects' => $parsedProjects,
                'message' => 'PowerPoint parsed successfully! Form fields populated.',
            ]);
        } catch (\Throwable $e) {
            Log::error('PPTX Parse Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to parse PowerPoint file: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Import PowerPoint presentation into Hub (creates/updates projects & activity entries).
     */
    public function importPptx(Request $request, PptxParserService $parser): RedirectResponse
    {
        $request->validate([
            'pptx_file' => 'required|file|max:51200',
        ]);

        $this->ensureDatabaseReady();

        try {
            $file = $request->file('pptx_file');
            $parsedProjects = $parser->parse($file->getRealPath());

            if (empty($parsedProjects)) {
                return redirect()->route('programmes.hub')->with('error', 'No project slide data could be parsed from the uploaded PowerPoint file.');
            }

            $importedCount = 0;
            foreach ($parsedProjects as $data) {
                if (empty($data['project_name'])) {
                    continue;
                }

                // 1. Create or update Project
                $project = Project::firstOrCreate(
                    ['name' => $data['project_name']],
                    ['status' => 'active']
                );

                // 2. Create Continuous Activity Entry
                ActivityEntry::create([
                    'project_id' => $project->id,
                    'user_id' => Auth::id(),
                    'activity_title' => 'Imported Presentation Deck',
                    'activity_date' => now()->toDateString(),
                    'reporting_period' => $data['reporting_period'] ?? 'Quarter 2 April, May, June 2026',
                    'achievements_points' => implode("\n", array_filter([$data['achievements_milestones'] ?? '', $data['achievements_impact'] ?? '', $data['achievements_stories'] ?? ''])),
                    'challenges_points' => implode("\n", array_filter([$data['challenges_operational'] ?? '', $data['challenges_resources'] ?? '', $data['challenges_risks'] ?? ''])),
                    'learning_points' => implode("\n", array_filter([$data['learning_lessons'] ?? '', $data['learning_feedback'] ?? '', $data['learning_innovation'] ?? ''])),
                    'mne_points' => implode("\n", array_filter([$data['mne_performance'] ?? '', $data['mne_data_quality'] ?? '', $data['mne_evaluation_plans'] ?? ''])),
                    'collab_points' => implode("\n", array_filter([$data['collab_projects'] ?? '', $data['collab_partnerships'] ?? '', $data['collab_cross_learning'] ?? ''])),
                ]);

                // 3. Keep legacy ProjectSubmission updated
                ProjectSubmission::updateOrCreate(
                    ['project_name' => $data['project_name']],
                    $data
                );

                $importedCount++;
            }

            return redirect()->route('programmes.hub')->with('success', "Successfully imported {$importedCount} project presentation(s) from PowerPoint.");
        } catch (\Throwable $e) {
            Log::error('PPTX Import Error: ' . $e->getMessage());
            return redirect()->route('programmes.hub')->with('error', 'Failed to import PowerPoint file: ' . $e->getMessage());
        }
    }

    /**
     * Delete a single legacy submission.
     */
    public function destroy(string $token): RedirectResponse
    {
        $submission = ProjectSubmission::where('token', $token)->firstOrFail();
        $submission->delete();

        return redirect()->route('programmes.hub')->with('success', "Project '{$submission->project_name}' removed.");
    }

    /**
     * Seed sample projects and continuous activity entries for instant testing.
     */
    public function seedSample(): RedirectResponse
    {
        $this->ensureDatabaseReady();
        $this->seedSampleProjectsData();

        return redirect()->route('programmes.hub')->with('success', 'Sample projects and continuous activity logs seeded successfully.');
    }

    /**
     * Ensure database tables and initial user/role configuration exist.
     */
    protected function ensureDatabaseReady(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        try {
            if (config('database.default') === 'sqlite') {
                $dbPath = config('database.connections.sqlite.database');
                if ($dbPath && $dbPath !== ':memory:' && !file_exists($dbPath)) {
                    $dbDir = dirname($dbPath);
                    if (!is_dir($dbDir)) {
                        @mkdir($dbDir, 0755, true);
                    }
                    @touch($dbPath);
                }
            }

            // Create users table
            if (!Schema::hasTable('users')) {
                Schema::create('users', function (Blueprint $table) {
                    $table->id();
                    $table->string('name');
                    $table->string('email')->unique();
                    $table->string('role')->default('project_officer');
                    $table->timestamp('email_verified_at')->nullable();
                    $table->string('password');
                    $table->rememberToken();
                    $table->timestamps();
                });
            }

            // Create projects table
            if (!Schema::hasTable('projects')) {
                Schema::create('projects', function (Blueprint $table) {
                    $table->id();
                    $table->string('name');
                    $table->string('code')->nullable();
                    $table->text('description')->nullable();
                    $table->string('location')->nullable();
                    $table->string('status')->default('active');
                    $table->timestamps();
                });
            }

            // Create project_user pivot table
            if (!Schema::hasTable('project_user')) {
                Schema::create('project_user', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('project_id')->constrained()->cascadeOnDelete();
                    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                    $table->timestamps();
                    $table->unique(['project_id', 'user_id']);
                });
            }

            // Create activity_entries table
            if (!Schema::hasTable('activity_entries')) {
                Schema::create('activity_entries', function (Blueprint $table) {
                    $table->id();
                    $table->uuid('token')->unique();
                    $table->foreignId('project_id')->constrained()->cascadeOnDelete();
                    $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                    $table->string('activity_title');
                    $table->date('activity_date');
                    $table->string('location')->nullable();
                    $table->string('reporting_period')->nullable();

                    $table->text('achievements_points')->nullable();
                    $table->text('achievements_narrative')->nullable();

                    $table->text('challenges_points')->nullable();
                    $table->text('challenges_narrative')->nullable();

                    $table->text('learning_points')->nullable();
                    $table->text('learning_narrative')->nullable();

                    $table->text('mne_points')->nullable();
                    $table->text('mne_narrative')->nullable();

                    $table->text('collab_points')->nullable();
                    $table->text('collab_narrative')->nullable();

                    $table->timestamps();
                });
            }

            // Ensure new columns exist on projects
            if (Schema::hasTable('projects')) {
                Schema::table('projects', function (Blueprint $table) {
                    if (!Schema::hasColumn('projects', 'parent_id')) {
                        $table->foreignId('parent_id')->nullable()->after('id')->constrained('projects')->nullOnDelete();
                    }
                    if (!Schema::hasColumn('projects', 'is_department')) {
                        $table->boolean('is_department')->default(false)->after('parent_id');
                    }
                });
            }

            // Ensure new columns exist on activity_entries
            if (Schema::hasTable('activity_entries')) {
                Schema::table('activity_entries', function (Blueprint $table) {
                    if (!Schema::hasColumn('activity_entries', 'activity_type')) {
                        $table->string('activity_type')->default('activity')->after('activity_title');
                    }
                    if (!Schema::hasColumn('activity_entries', 'period_type')) {
                        $table->string('period_type')->default('single_day')->after('activity_type');
                    }
                    if (!Schema::hasColumn('activity_entries', 'start_date')) {
                        $table->date('start_date')->nullable()->after('activity_date');
                    }
                    if (!Schema::hasColumn('activity_entries', 'end_date')) {
                        $table->date('end_date')->nullable()->after('start_date');
                    }
                    if (!Schema::hasColumn('activity_entries', 'period_cadence')) {
                        $table->string('period_cadence')->nullable()->after('end_date');
                    }
                });
            }
        } catch (\Throwable $e) {
            Log::warning('Database auto-initialization note: ' . $e->getMessage());
        }
    }

    /**
     * Seed realistic sample projects, officers, assistants, and continuous activity entries.
     */
    protected function seedSampleProjectsData(): void
    {
        // 1. Seed standard role users
        $superAdmin = User::firstOrCreate(
            ['email' => 'admin@dot.org'],
            ['name' => 'Supervisor', 'password' => Hash::make('password'), 'role' => User::ROLE_SUPER_ADMIN]
        );

        $officerMwila = User::firstOrCreate(
            ['email' => 'mwila@dot.org'],
            ['name' => 'Mwila Tembo', 'password' => Hash::make('password'), 'role' => User::ROLE_PROJECT_OFFICER]
        );

        $officerFaith = User::firstOrCreate(
            ['email' => 'faith@dot.org'],
            ['name' => 'Faith Musonda', 'password' => Hash::make('password'), 'role' => User::ROLE_PROJECT_OFFICER]
        );

        $officerKelvin = User::firstOrCreate(
            ['email' => 'kelvin@dot.org'],
            ['name' => 'Kelvin Phiri', 'password' => Hash::make('password'), 'role' => User::ROLE_PROJECT_OFFICER]
        );

        $assistantCaristo = User::firstOrCreate(
            ['email' => 'caristo@dot.org'],
            ['name' => 'Caristo Maambo', 'password' => Hash::make('password'), 'role' => User::ROLE_PROJECT_ASSISTANT]
        );

        // 2. Seed Projects and assign users
        $proj1 = Project::firstOrCreate(
            ['name' => 'Football for Health & Life Skills'],
            [
                'code' => 'F4H',
                'location' => 'Livingstone Urban',
                'description' => 'Youth empowerment and health education using structured sports programming.',
                'status' => 'active',
            ]
        );
        $proj1->users()->syncWithoutDetaching([$officerMwila->id, $assistantCaristo->id]);

        $proj2 = Project::firstOrCreate(
            ['name' => 'Girls Empowerment & Mentorship (GEM)'],
            [
                'code' => 'GEM',
                'location' => 'Maramba & Dambwa',
                'description' => 'Safe space circles, menstrual hygiene management, and peer leadership for adolescent girls.',
                'status' => 'active',
            ]
        );
        $proj2->users()->syncWithoutDetaching([$officerFaith->id]);

        $proj3 = Project::firstOrCreate(
            ['name' => 'Youth Leadership & Enterprise Incubator'],
            [
                'code' => 'YLE',
                'location' => 'Zambezi Basin Hub',
                'description' => 'Entrepreneurship incubation, apprenticeship placement, and micro-grant financing for youth.',
                'status' => 'active',
            ]
        );
        $proj3->users()->syncWithoutDetaching([$officerKelvin->id]);

        // 2b. Seed Department: Digital Skills, and sub-projects: Ehub, Going Beyond, Secondary School
        $deptDigitalSkills = Project::firstOrCreate(
            ['name' => 'Digital Skills'],
            [
                'code' => 'DSK',
                'location' => 'Livingstone Innovation Hub',
                'description' => 'Department for digital literacy, innovation laboratories, and youth tech employment.',
                'status' => 'active',
                'is_department' => true,
            ]
        );
        $deptDigitalSkills->users()->syncWithoutDetaching([$officerMwila->id, $officerKelvin->id]);

        $subProjEhub = Project::firstOrCreate(
            ['name' => 'Ehub'],
            [
                'code' => 'EHUB',
                'parent_id' => $deptDigitalSkills->id,
                'location' => 'Livingstone Innovation Hub - Lab 1',
                'description' => 'Ehub digital innovation and co-working workspace for youth freelancers and developers.',
                'status' => 'active',
                'is_department' => false,
            ]
        );
        $subProjEhub->users()->syncWithoutDetaching([$officerMwila->id]);

        $subProjGoingBeyond = Project::firstOrCreate(
            ['name' => 'Going Beyond'],
            [
                'code' => 'GB',
                'parent_id' => $deptDigitalSkills->id,
                'location' => 'Livingstone & Kazungula Centers',
                'description' => 'Advanced digital competencies, coding bootcamp, and remote job placement initiative.',
                'status' => 'active',
                'is_department' => false,
            ]
        );
        $subProjGoingBeyond->users()->syncWithoutDetaching([$officerKelvin->id]);

        $subProjSecondary = Project::firstOrCreate(
            ['name' => 'Secondary School'],
            [
                'code' => 'SS-DIGI',
                'parent_id' => $deptDigitalSkills->id,
                'location' => 'Livingstone Secondary Schools',
                'description' => 'Secondary school computer club curriculum, robotics, and STEM career guidance.',
                'status' => 'active',
                'is_department' => false,
            ]
        );
        $subProjSecondary->users()->syncWithoutDetaching([$assistantCaristo->id]);

        // 3. Seed continuous activity entries for each project
        $activities = [
            [
                'project_id' => $proj1->id,
                'user_id' => $officerMwila->id,
                'activity_title' => 'Community Health Match Day & Coach Clinic',
                'activity_type' => 'activity',
                'period_type' => 'single_day',
                'activity_date' => Carbon::now()->subDays(12)->toDateString(),
                'start_date' => Carbon::now()->subDays(12)->toDateString(),
                'location' => 'Livingstone Urban Pitch A',
                'reporting_period' => 'Quarter 2 April, May, June 2026',
                'achievements_points' => "• 98% of girls passed foundational health module\n• 100+ youth participants in attendance\n• 1 in 4 coaches completed refresher certification",
                'achievements_narrative' => 'Successfully hosted the weekly life-skills session and certified coaches with 98% attendance compliance.',
                'challenges_points' => "• Unpredictable pitch access during rain\n• Shortage of size 4 footballs",
                'challenges_narrative' => 'Rainfall required moving sessions to partner school halls.',
                'learning_points' => "• Pairing female coaches increased girl enrollment by 40%\n• Introduced 'Fair Play' merit cards",
                'learning_narrative' => 'Co-designing sessions around school timetables doubled girl participation.',
                'mne_points' => "• 95% on track against Q2 milestones\n• Digital attendance verified with 99.2% accuracy",
                'mne_narrative' => 'Bi-weekly M&E spot checks showed zero discrepancy in participant logs.',
                'collab_points' => "• Shared transport logistics with Youth Leadership team\n• MoU signed with District Health Office",
                'collab_narrative' => 'Partnered with local health clinic for free quarterly screenings.',
            ],
            [
                'project_id' => $proj2->id,
                'user_id' => $officerFaith->id,
                'activity_title' => 'Sister Circle Safe Space & Dignity Kit Distribution',
                'activity_type' => 'activity',
                'period_type' => 'single_day',
                'activity_date' => Carbon::now()->subDays(6)->toDateString(),
                'start_date' => Carbon::now()->subDays(6)->toDateString(),
                'location' => 'Maramba Community Hall',
                'reporting_period' => 'Quarter 2 April, May, June 2026',
                'achievements_points' => "• Established 8 safe space circles for 420 girls\n• Delivered 12 menstrual hygiene workshops\n• Distributed 400 dignity kits",
                'achievements_narrative' => 'Dignity kits and mentoring sessions delivered with zero dropouts.',
                'challenges_points' => "• Venue scheduling conflicts with adult evening classes\n• Need additional dignity kit replenishment",
                'challenges_narrative' => 'Community center evening schedule conflicts were resolved by moving to morning slots.',
                'learning_points' => "• Involving mothers in orientations reduced absenteeism\n• Launched 'Sister Circle' peer accountability pairs",
                'learning_narrative' => 'Parental engagement proved vital for adolescent girl consistency.',
                'mne_points' => "• Target reached 105% of quarterly girl goal\n• Bi-weekly register audits completed",
                'mne_narrative' => 'Evaluation shows 76% increase in participant self-efficacy.',
                'collab_points' => "• Partnered with CAMFED for bursary referrals\n• Safeguarding training delivered across all officers",
                'collab_narrative' => 'Cross-programme safeguarding refresher completed for all staff.',
            ],
            [
                'project_id' => $proj3->id,
                'user_id' => $officerKelvin->id,
                'activity_title' => 'Micro-Enterprise Pitch & Grant Disbursement Day',
                'activity_type' => 'activity',
                'period_type' => 'single_day',
                'activity_date' => Carbon::now()->subDays(2)->toDateString(),
                'start_date' => Carbon::now()->subDays(2)->toDateString(),
                'location' => 'Zambezi Hub Training Center',
                'reporting_period' => 'Quarter 2 April, May, June 2026',
                'achievements_points' => "• Graduated 65 youth leaders from business bootcamps\n• Disbursed 18 micro-grants totaling ZMW 45,000\n• 24 youth placed into apprenticeships",
                'achievements_narrative' => 'Youth enterprise cohort pitch day concluded with 18 viable micro-businesses financed.',
                'challenges_points' => "• PACRA registration delays for youth groups\n• High demand for seed grant capital",
                'challenges_narrative' => 'Navigating business licensing delays through Chamber of Commerce linkage.',
                'learning_points' => "• Group-based micro-enterprises showed highest resilience\n• Created WhatsApp peer mastermind network",
                'learning_narrative' => 'Peer accountability groups improved loan repayment by 35%.',
                'mne_points' => "• 100% of planned workshops delivered\n• Monthly cloud financial ledger reconciliation active",
                'mne_narrative' => 'Tracking active cash-flow across all 18 funded youth enterprises.',
                'collab_points' => "• Enterprise alumni supplied tournament sports bibs to Football programme\n• Partnership with Livingstone Chamber of Commerce",
                'collab_narrative' => 'Alumni businesses integrated into organizational procurement supply chain.',
            ],
            [
                'project_id' => $subProjGoingBeyond->id,
                'user_id' => $officerKelvin->id,
                'activity_title' => 'Web Development & Cloud Computing 4-Week Training',
                'activity_type' => 'training',
                'period_type' => 'date_range',
                'activity_date' => Carbon::now()->subWeeks(4)->toDateString(),
                'start_date' => Carbon::now()->subWeeks(4)->toDateString(),
                'end_date' => Carbon::now()->subWeeks(1)->toDateString(),
                'period_cadence' => 'Weekly (4 Weeks)',
                'location' => 'Livingstone Innovation Hub - Lab 1',
                'reporting_period' => 'Quarter 2 April, May, June 2026',
                'achievements_points' => "• 45 students completed 4-week full-stack web training\n• 38 live portfolio projects deployed to Vercel\n• 12 students shortlisted for international remote internships",
                'achievements_narrative' => 'Intensive 4-week ongoing technical training successfully concluded with high project completion rates.',
                'challenges_points' => "• Power outages interrupted online lab tests\n• Limited high-spec laptops for mobile app emulation",
                'challenges_narrative' => 'Generator power was utilized during load-shedding to maintain training continuity.',
                'learning_points' => "• Peer code-reviews accelerated student debugging skill by 50%\n• Hands-on group capstones produced better retention than solo exercises",
                'learning_narrative' => 'Pair programming structure produced remarkable student retention and portfolio results.',
                'mne_points' => "• 93% weekly attendance across the 4-week period\n• 100% pre- and post-test assessment compliance",
                'mne_narrative' => 'Post-training skill evaluations demonstrated a 140% improvement in computational literacy.',
                'collab_points' => "• Partnered with Zambia ICT Authority (ZICTA) for guest masterclasses\n• Shared training labs with Ehub members during weekends",
                'collab_narrative' => 'Guest tech industry mentors provided weekly industry review sessions.',
            ],
            [
                'project_id' => $subProjEhub->id,
                'user_id' => $officerMwila->id,
                'activity_title' => 'Digital Freelancing Mentorship & Masterclass Series',
                'activity_type' => 'session',
                'period_type' => 'date_range',
                'activity_date' => Carbon::now()->subDays(10)->toDateString(),
                'start_date' => Carbon::now()->subDays(10)->toDateString(),
                'end_date' => Carbon::now()->subDays(3)->toDateString(),
                'period_cadence' => '7-Day Intensive Session',
                'location' => 'Ehub Co-working Center, Livingstone',
                'reporting_period' => 'Quarter 2 April, May, June 2026',
                'achievements_points' => "• 30 youth registered on Upwork and Fiverr\n• 8 first-time freelance contracts secured worth $1,200\n• 100% profile optimization score achieved",
                'achievements_narrative' => 'Ongoing series of mentorship sessions enabled youth freelancers to secure international gigs.',
                'challenges_points' => "• Foreign currency withdrawal friction for local banks\n• Unreliable internet during afternoon peak hours",
                'challenges_narrative' => 'Provided Starlink backup link to guarantee connection stability.',
                'learning_points' => "• Mock client interviews doubled pitch win rate\n• Specializing in niche CRM setup yielded faster contracts",
                'learning_narrative' => 'Niche skill specialization proved far more effective than generic virtual assistance.',
                'mne_points' => "• Daily milestone checklists logged by participants\n• 28 of 30 participants verified with active gig accounts",
                'mne_narrative' => 'Verified tangible economic empowerment outputs within one week.',
                'collab_points' => "• Cross-collaboration with Secondary School teachers for youth awareness\n• Ehub alumni volunteering as junior mentors",
                'collab_narrative' => 'Senior freelancers returned to mentor current cohort.',
            ],
        ];

        foreach ($activities as $actData) {
            ActivityEntry::firstOrCreate(
                [
                    'project_id' => $actData['project_id'],
                    'activity_title' => $actData['activity_title'],
                    'activity_date' => $actData['activity_date'],
                ],
                $actData
            );
        }
    }
}
