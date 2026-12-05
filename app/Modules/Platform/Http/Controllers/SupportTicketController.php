<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\SupportTicket;
use App\Modules\Platform\Models\SupportTicketReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SupportTicketController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $query = SupportTicket::query()
            ->with(['society:id,name,code', 'assignee:id,name,email'])
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->input('priority'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'society_id' => ['nullable', 'integer', 'exists:societies,id'],
            'subject' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:3000'],
            'category' => ['required', Rule::in(['billing', 'technical', 'onboarding', 'account', 'general'])],
            'priority' => ['required', Rule::in(['low', 'medium', 'high', 'urgent'])],
        ]);

        $ticket = SupportTicket::create([
            'ticket_number' => 'TKT-'.now()->format('Ymd').'-'.strtoupper(Str::random(5)),
            'society_id' => $validated['society_id'] ?? null,
            'reported_by' => $request->user()?->id,
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'category' => $validated['category'],
            'priority' => $validated['priority'],
            'status' => 'open',
        ]);

        $this->auditLogger->log('support_ticket.created', 'support', $request->user()?->id, $ticket->society_id, SupportTicket::class, $ticket->id, null, $ticket->toArray(), $request);

        return ApiResponse::created($ticket->load('society:id,name,code'), 'Support ticket created.');
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        $ticket->load(['society:id,name,code', 'reporter:id,name,email', 'assignee:id,name,email', 'replies.user:id,name,email']);

        return ApiResponse::success(['ticket' => $ticket]);
    }

    public function reply(Request $request, SupportTicket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:3000'],
            'is_internal_note' => ['boolean'],
        ]);

        $reply = SupportTicketReply::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()?->id,
            'message' => $validated['message'],
            'is_internal_note' => (bool) ($validated['is_internal_note'] ?? false),
        ]);

        if ($ticket->status === 'open') {
            $ticket->update(['status' => 'in_progress']);
        }

        return ApiResponse::created($reply->load('user:id,name,email'), 'Reply added.');
    }

    public function updateStatus(Request $request, SupportTicket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'])],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $payload = ['status' => $validated['status']];
        if (array_key_exists('assigned_to', $validated)) {
            $payload['assigned_to'] = $validated['assigned_to'];
        }
        if (in_array($validated['status'], ['resolved', 'closed'], true)) {
            $payload['resolved_at'] = now();
        }

        $ticket->update($payload);

        $this->auditLogger->log('support_ticket.updated', 'support', $request->user()?->id, $ticket->society_id, SupportTicket::class, $ticket->id, null, $payload, $request);

        return ApiResponse::success($ticket->fresh(['society:id,name,code', 'assignee:id,name,email']), 'Ticket updated.');
    }
}
