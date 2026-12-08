<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLeadRequest;
use App\Http\Requests\UpdateLeadRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\FollowUpResource;
use App\Http\Resources\LeadResource;
use App\Http\Resources\SiteVisitResource;
use App\Models\Lead;
use App\Services\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LeadController extends Controller
{
    public function __construct(private LeadService $leadService) {}

    /**
     * GET /api/leads
     * Paginated list with search/filter/sort.
     * Admin sees all; employee sees only assigned.
     */
    public function index(Request $request): JsonResponse
    {
        $user  = auth('api')->user();
        $query = Lead::with(['assignedTo:id,name,email', 'project']);

        // Role/permission scope
        if (!$user->can('view-all-leads')) {
            $query->where('assigned_to', $user->id);
        }

        // Tab filter
        match ($request->input('tab')) {
            'my'         => $query->where('assigned_to', $user->id),
            'unassigned' => $query->whereNull('assigned_to'),
            'today'      => $query->createdToday(),
            default      => null,
        };

        // Search
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('lead_number', 'like', "%{$search}%");
            });
        }

        // Filters (accept comma-separated or array values)
        $filterFields = ['status', 'source', 'priority', 'property_type', 'assigned_to'];
        foreach ($filterFields as $field) {
            if ($values = $request->input($field)) {
                $values = is_array($values) ? $values : explode(',', $values);
                $query->whereIn($field, $values);
            }
        }

        // Date range
        if ($from = $request->input('date_from')) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->input('date_to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        // Budget range
        if ($min = $request->input('budget_min')) {
            $query->where('budget_max', '>=', $min);
        }
        if ($max = $request->input('budget_max')) {
            $query->where('budget_min', '<=', $max);
        }

        // Sort
        $sortBy  = in_array($request->input('sort_by'), ['created_at', 'updated_at', 'name', 'score', 'priority'])
            ? $request->input('sort_by')
            : 'created_at';
        $sortDir = $request->input('sort_dir', 'desc') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $limit = min((int) $request->input('limit', 25), 500);
        $leads = $query->paginate($limit);

        return response()->json([
            'success' => true,
            'message' => 'Leads retrieved.',
            'data'    => LeadResource::collection($leads->items()),
            'meta'    => [
                'page'        => $leads->currentPage(),
                'limit'       => $leads->perPage(),
                'total'       => $leads->total(),
                'total_pages' => $leads->lastPage(),
            ],
        ]);
    }

    /**
     * GET /api/leads/counts
     * Tab counts for the leads list header.
     */
    public function counts(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $base = !$user->can('view-all-leads')
            ? Lead::where('assigned_to', $user->id)
            : Lead::query();

        return response()->json([
            'success' => true,
            'data'    => [
                'all'        => (clone $base)->count(),
                'my'         => Lead::where('assigned_to', $user->id)->count(),
                'unassigned' => (clone $base)->whereNull('assigned_to')->count(),
                'today'      => (clone $base)->createdToday()->count(),
            ],
        ]);
    }

    /**
     * POST /api/leads
     */
    public function store(StoreLeadRequest $request): JsonResponse
    {
        $lead = $this->leadService->create(
            $request->validated(),
            auth('api')->id()
        );

        return response()->json([
            'success' => true,
            'message' => 'Lead created successfully.',
            'data'    => new LeadResource($lead),
        ], 201);
    }

    /**
     * GET /api/leads/{lead}
     */
    public function show(Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('view-all-leads') && $lead->assigned_to != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have access to this lead.'
            ], 403);
        }

        $lead->load('assignedTo:id,name,email', 'createdBy:id,name', 'project');

        return response()->json([
            'success' => true,
            'data'    => new LeadResource($lead),
        ]);
    }

    /**
     * PATCH /api/leads/{lead}
     */
    public function update(UpdateLeadRequest $request, Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('view-all-leads') && $lead->assigned_to != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have access to this lead.'
            ], 403);
        }

        $lead = $this->leadService->update($lead, $request->validated(), auth('api')->id());

        return response()->json([
            'success' => true,
            'message' => 'Lead updated.',
            'data'    => new LeadResource($lead),
        ]);
    }

    /**
     * DELETE /api/leads/{lead}
     */
    public function destroy(Request $request, Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('delete-leads') || (!$user->can('view-all-leads') && $lead->assigned_to != $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have permission to delete this lead.'
            ], 403);
        }

        $permanent = filter_var($request->query('permanent') ?? $request->input('permanent') ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($permanent) {
            if (!$user->hasRole('superadmin')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden. Only superadmins can permanently delete leads.'
                ], 403);
            }
            $lead->forceDelete();
            return response()->json([
                'success' => true,
                'message' => 'Lead permanently deleted.',
            ]);
        }

        $lead->delete();

        return response()->json([
            'success' => true,
            'message' => 'Lead deleted.',
        ]);
    }

    /**
     * DELETE /api/leads/bulk-delete
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('delete-leads')) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have permission to delete leads.'
            ], 403);
        }

        $validated = $request->validate([
            'lead_ids'   => ['required', 'array'],
            'lead_ids.*' => ['integer'],
            'permanent'  => ['nullable', 'boolean'],
        ]);

        $leadIds   = $validated['lead_ids'];
        $permanent = filter_var($validated['permanent'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($permanent && !$user->hasRole('superadmin')) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. Only superadmins can permanently delete leads.'
            ], 403);
        }

        $query = Lead::withTrashed()->whereIn('id', $leadIds);

        if (!$user->can('view-all-leads')) {
            $query->where('assigned_to', $user->id);
        }

        $leads = $query->get();

        if ($leads->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No leads found to delete.'
            ], 404);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($leads, $permanent, $user) {
            foreach ($leads as $lead) {
                if ($permanent) {
                    $lead->forceDelete();
                } else {
                    $lead->delete();

                    \App\Models\ActivityLog::create([
                        'lead_id'      => $lead->id,
                        'performed_by' => $user->id,
                        'type'         => 'deleted',
                        'description'  => 'Lead deleted (soft delete) via bulk action.',
                    ]);
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => $permanent ? 'Leads permanently deleted from database.' : 'Leads deleted successfully.',
        ]);
    }

    /**
     * GET /api/leads/{lead}/follow-ups
     */
    public function followUps(Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('view-all-leads') && $lead->assigned_to != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have access to this lead.'
            ], 403);
        }

        $followUps = $lead->followUps()
            ->with('assignedTo:id,name')
            ->orderByDesc('scheduled_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => FollowUpResource::collection($followUps),
        ]);
    }

    /**
     * GET /api/leads/{lead}/site-visits
     */
    public function siteVisits(Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('view-all-leads') && $lead->assigned_to != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have access to this lead.'
            ], 403);
        }

        $visits = $lead->siteVisits()
            ->with('attendedBy:id,name')
            ->orderByDesc('scheduled_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => SiteVisitResource::collection($visits),
        ]);
    }

    /**
     * GET /api/leads/{lead}/activity
     */
    public function activity(Lead $lead): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('view-all-leads') && $lead->assigned_to != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have access to this lead.'
            ], 403);
        }

        $logs = $lead->activityLogs()
            ->with('performedBy:id,name')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => ActivityLogResource::collection($logs),
        ]);
    }

    /**
     * PATCH /api/leads/bulk-assign
     */
    public function bulkAssign(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        if (!$user->can('assign-leads')) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. You do not have permission to assign leads.'
            ], 403);
        }

        $validated = $request->validate([
            'lead_ids'    => ['required', 'array'],
            'lead_ids.*'  => ['exists:leads,id'],
            'assigned_to' => ['nullable', 'exists:users,id'],
        ]);

        $leadIds    = $validated['lead_ids'];
        $assignedTo = $validated['assigned_to'];

        $assigneeName = null;
        if ($assignedTo) {
            $assignee = \App\Models\User::find($assignedTo);
            $assigneeName = $assignee?->name;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($leadIds, $assignedTo, $user, $assigneeName) {
            foreach ($leadIds as $id) {
                $lead = Lead::find($id);
                if ($lead) {
                    $lead->update([
                        'assigned_to'       => $assignedTo,
                        'assigned_at'       => $assignedTo ? now() : null,
                        'assignment_status' => $assignedTo ? 'pending' : null,
                        'sla_expires_at'    => $assignedTo ? now()->addMinutes(15) : null,
                    ]);

                    \App\Models\ActivityLog::create([
                        'lead_id'      => $lead->id,
                        'performed_by' => $user->id,
                        'type'         => 'assigned',
                        'description'  => $assignedTo 
                            ? "Lead assigned to {$assigneeName} via bulk action." 
                            : "Lead unassigned via bulk action.",
                        'metadata'     => [
                            'assigned_to' => $assignedTo,
                            'sla_expires_at' => $assignedTo ? $lead->sla_expires_at->toIso8601String() : null
                        ],
                    ]);
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Leads assignment updated successfully.',
        ]);
    }

    /**
     * POST /api/leads/check-duplicates
     * Batch check duplicate leads in the system.
     */
    public function checkDuplicates(Request $request): JsonResponse
    {
        $request->validate([
            'leads' => 'required|array',
            'leads.*.phone' => 'nullable|string',
            'leads.*.email' => 'nullable|string',
        ]);

        $incoming = $request->input('leads', []);
        $results = [];

        // Collect all phones and emails to do efficient queries
        $phones = [];
        $emails = [];
        foreach ($incoming as $item) {
            if (!empty($item['phone'])) {
                $phones[] = $item['phone'];
            }
            if (!empty($item['email'])) {
                $emails[] = $item['email'];
            }
        }

        // Query matching leads
        $existingLeads = collect();
        if (!empty($phones) || !empty($emails)) {
            $query = Lead::query();
            $query->where(function ($q) use ($phones, $emails) {
                if (!empty($phones)) {
                    $q->whereIn('phone', $phones)
                      ->orWhereIn('alternate_phone', $phones);
                }
                if (!empty($emails)) {
                    $q->orWhereIn('email', $emails);
                }
            });
            $existingLeads = $query->get(['id', 'lead_number', 'name', 'phone', 'alternate_phone', 'email']);
        }

        // Match them back to the incoming check items
        foreach ($incoming as $item) {
            $phone = $item['phone'] ?? null;
            $email = $item['email'] ?? null;
            $matched = null;

            foreach ($existingLeads as $lead) {
                if ($phone && ($lead->phone === $phone || $lead->alternate_phone === $phone)) {
                    $matched = $lead;
                    break;
                }
                if ($email && trim($email) !== '' && strtolower($lead->email) === strtolower(trim($email))) {
                    $matched = $lead;
                    break;
                }
            }

            if ($matched) {
                $results[] = [
                    'phone' => $phone,
                    'email' => $email,
                    'is_duplicate' => true,
                    'lead_id' => $matched->id,
                    'lead_number' => $matched->lead_number,
                    'lead_name' => $matched->name,
                ];
            } else {
                $results[] = [
                    'phone' => $phone,
                    'email' => $email,
                    'is_duplicate' => false,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => $results,
        ]);
    }

    /**
     * Accept a pending lead assignment.
     */
    public function accept(Lead $lead): \Illuminate\Http\JsonResponse
    {
        $userId = auth('api')->id();

        if ($lead->assigned_to !== $userId) {
            return response()->json([
                'success' => false,
                'message' => 'You are not assigned to this lead.',
            ], 403);
        }

        if ($lead->assignment_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => "Lead assignment cannot be accepted because its status is: {$lead->assignment_status}.",
            ], 400);
        }

        $lead->update([
            'assignment_status' => 'accepted',
            'accepted_at' => now(),
        ]);

        \App\Models\ActivityLog::create([
            'lead_id'      => $lead->id,
            'performed_by' => $userId,
            'type'         => 'accepted',
            'description'  => "Lead assignment accepted by " . auth('api')->user()->name,
        ]);

        $lead->load('assignedTo:id,name,email', 'createdBy:id,name', 'project');

        return response()->json([
            'success' => true,
            'message' => 'Lead assignment accepted successfully.',
            'data'    => new LeadResource($lead),
            'lead'    => $lead,
        ]);
    }

    /**
     * Reject a pending lead assignment, triggering auto-reassignment.
     */
    public function reject(Lead $lead, \App\Services\LeadAssignmentService $assignmentService): \Illuminate\Http\JsonResponse
    {
        $userId = auth('api')->id();

        if ($lead->assigned_to !== $userId) {
            return response()->json([
                'success' => false,
                'message' => 'You are not assigned to this lead.',
            ], 403);
        }

        if ($lead->assignment_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => "Lead assignment cannot be rejected because its status is: {$lead->assignment_status}.",
            ], 400);
        }

        $lead->update([
            'assignment_status' => 'rejected',
        ]);

        \App\Models\ActivityLog::create([
            'lead_id'      => $lead->id,
            'performed_by' => $userId,
            'type'         => 'rejected',
            'description'  => "Lead assignment rejected by " . auth('api')->user()->name,
        ]);

        // Reassign the lead immediately
        $newAgent = $assignmentService->reassignOnSlaExpiry($lead);

        return response()->json([
            'success' => true,
            'message' => 'Lead assignment rejected and reassigned successfully.',
            'reassigned_to' => $newAgent ? $newAgent->name : null,
        ]);
    }
}

