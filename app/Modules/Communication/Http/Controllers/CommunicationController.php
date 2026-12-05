<?php

namespace App\Modules\Communication\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Communication\Models\DiscussionPost;
use App\Modules\Communication\Models\DiscussionThread;
use App\Modules\Communication\Models\Notice;
use App\Modules\Communication\Models\NoticeAcknowledgement;
use App\Modules\Communication\Models\Poll;
use App\Modules\Communication\Models\PollOption;
use App\Modules\Communication\Models\PollVote;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommunicationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function notices(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $isManager = $user->hasSocietyPermission($society->id, 'society.notices.manage');
        $query = Notice::query()
            ->with(['publisher:id,name', 'building:id,name,code', 'flat:id,flat_number'])
            ->orderByDesc('is_pinned')
            ->orderByDesc('id');

        if (! $isManager) {
            $flats = Flat::query()
                ->whereIn('id', function ($q) use ($user): void {
                    $q->select('flat_id')
                        ->from('residents')
                        ->where('account_status', 'active')
                        ->where(function ($r) use ($user): void {
                            $r->where('user_id', $user->id);
                            if ($user->phone) {
                                $r->orWhere('mobile', $user->phone);
                            }
                        });
                })
                ->get(['id', 'building_id']);

            $flatIds = $flats->pluck('id')->all();
            $buildingIds = $flats->pluck('building_id')->unique()->all();

            $query->where('is_published', true)
                ->where(function ($q) use ($flatIds, $buildingIds): void {
                    $q->where('target_scope', 'all');
                    if ($buildingIds !== []) {
                        $q->orWhere(fn ($b) => $b->where('target_scope', 'building')->whereIn('target_building_id', $buildingIds));
                    }
                    if ($flatIds !== []) {
                        $q->orWhere(fn ($f) => $f->where('target_scope', 'flat')->whereIn('target_flat_id', $flatIds));
                    }
                });
        }

        return ApiResponse::success(['notices' => $query->limit(50)->get()]);
    }

    public function storeNotice(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string', 'max:10000'],
            'category' => ['nullable', Rule::in(['general', 'maintenance', 'emergency', 'event', 'meeting', 'financial'])],
            'priority' => ['nullable', Rule::in(['info', 'warning', 'critical'])],
            'target_scope' => ['required', Rule::in(['all', 'building', 'flat'])],
            'target_building_id' => ['required_if:target_scope,building', 'nullable', 'integer', Rule::exists('buildings', 'id')->where('society_id', $society->id)],
            'target_flat_id' => ['required_if:target_scope,flat', 'nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'is_pinned' => ['boolean'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $notice = Notice::create([
            'society_id' => $society->id,
            'published_by_user_id' => $request->user()?->id,
            'title' => $validated['title'],
            'content' => $validated['content'],
            'category' => $validated['category'] ?? 'general',
            'priority' => $validated['priority'] ?? 'info',
            'target_scope' => $validated['target_scope'],
            'target_building_id' => $validated['target_scope'] === 'building' ? ($validated['target_building_id'] ?? null) : null,
            'target_flat_id' => $validated['target_scope'] === 'flat' ? ($validated['target_flat_id'] ?? null) : null,
            'is_pinned' => (bool) ($validated['is_pinned'] ?? false),
            'is_published' => true,
            'expires_at' => $validated['expires_at'] ?? null,
        ]);

        $this->auditLogger->log('notice.published', 'notices', $request->user()?->id, $society->id, Notice::class, $notice->id, null, ['target_scope' => $notice->target_scope], $request);

        return ApiResponse::created($notice->load(['publisher:id,name', 'building:id,name', 'flat:id,flat_number']), 'Notice published.');
    }

    public function acknowledgeNotice(Request $request, Notice $notice): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        /** @var User $user */
        $user = $request->user();

        $ack = NoticeAcknowledgement::query()->firstOrCreate(
            ['notice_id' => $notice->id, 'user_id' => $user->id],
            ['society_id' => $society->id, 'acknowledged_at' => now()]
        );

        return ApiResponse::success(['acknowledgement' => $ack], 'Notice acknowledged.');
    }

    public function polls(Request $request): JsonResponse
    {
        $polls = Poll::query()
            ->with(['options:id,poll_id,option_text,votes_count', 'creator:id,name'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return ApiResponse::success(['polls' => $polls]);
    }

    public function storePoll(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'question' => ['required', 'string', 'max:250'],
            'description' => ['nullable', 'string', 'max:500'],
            'allow_multiple' => ['boolean'],
            'is_anonymous' => ['boolean'],
            'eligible_voters' => ['nullable', Rule::in(['all_residents', 'owners_only'])],
            'closes_at' => ['nullable', 'date', 'after:now'],
            'options' => ['required', 'array', 'min:2', 'max:10'],
            'options.*' => ['required', 'string', 'max:180'],
        ]);

        $poll = DB::transaction(function () use ($validated, $society, $request): Poll {
            $poll = Poll::create([
                'society_id' => $society->id,
                'created_by_user_id' => $request->user()?->id,
                'question' => $validated['question'],
                'description' => $validated['description'] ?? null,
                'allow_multiple' => (bool) ($validated['allow_multiple'] ?? false),
                'is_anonymous' => (bool) ($validated['is_anonymous'] ?? false),
                'eligible_voters' => $validated['eligible_voters'] ?? 'all_residents',
                'closes_at' => $validated['closes_at'] ?? null,
                'status' => 'active',
            ]);

            foreach ($validated['options'] as $optText) {
                PollOption::create([
                    'society_id' => $society->id,
                    'poll_id' => $poll->id,
                    'option_text' => trim($optText),
                    'votes_count' => 0,
                ]);
            }

            return $poll;
        });

        return ApiResponse::created($poll->load('options:id,poll_id,option_text,votes_count'), 'Poll created.');
    }

    public function votePoll(Request $request, Poll $poll): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ($poll->status !== 'active' || ($poll->closes_at !== null && $poll->closes_at->isPast())) {
            return ApiResponse::error('This poll is closed.', 422, 'POLL_CLOSED');
        }

        if ($poll->eligible_voters === 'owners_only') {
            $isOwner = Resident::query()
                ->where(function ($q) use ($user): void {
                    $q->where('user_id', $user->id);
                    if ($user->phone) {
                        $q->orWhere('mobile', $user->phone);
                    }
                })
                ->whereIn('resident_type', ['owner', 'co_owner'])
                ->where('account_status', 'active')
                ->exists();

            if (! $isOwner) {
                return ApiResponse::error('Only flat owners can vote in this poll.', 403, 'POLL_OWNERS_ONLY');
            }
        }

        $validated = $request->validate([
            'option_id' => ['required', 'integer', Rule::exists('poll_options', 'id')->where('poll_id', $poll->id)->where('society_id', $society->id)],
        ]);

        if (! $poll->allow_multiple) {
            $alreadyVoted = PollVote::query()
                ->where('poll_id', $poll->id)
                ->where('user_id', $user->id)
                ->exists();

            if ($alreadyVoted) {
                return ApiResponse::error('You have already voted in this poll.', 422, 'ALREADY_VOTED');
            }
        } else {
            $alreadyVotedOption = PollVote::query()
                ->where('poll_id', $poll->id)
                ->where('poll_option_id', (int) $validated['option_id'])
                ->where('user_id', $user->id)
                ->exists();

            if ($alreadyVotedOption) {
                return ApiResponse::error('Option already selected.', 422, 'ALREADY_VOTED');
            }
        }

        DB::transaction(function () use ($poll, $validated, $user, $society): void {
            PollVote::create([
                'society_id' => $society->id,
                'poll_id' => $poll->id,
                'poll_option_id' => (int) $validated['option_id'],
                'user_id' => $user->id,
                'created_at' => now(),
            ]);

            PollOption::query()
                ->where('id', (int) $validated['option_id'])
                ->increment('votes_count');
        });

        return ApiResponse::success($poll->fresh('options:id,poll_id,option_text,votes_count'), 'Vote recorded.');
    }

    public function closePoll(Poll $poll): JsonResponse
    {
        $poll->update(['status' => 'closed']);

        return ApiResponse::success($poll->fresh('options:id,poll_id,option_text,votes_count'), 'Poll closed.');
    }

    public function threads(Request $request): JsonResponse
    {
        $query = DiscussionThread::query()
            ->with('author:id,name')
            ->orderByDesc('id');

        if ($request->filled('channel')) {
            $query->where('channel', (string) $request->input('channel'));
        }

        return ApiResponse::success(['threads' => $query->limit(50)->get()]);
    }

    public function storeThread(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'channel' => ['nullable', Rule::in(['general', 'committee', 'maintenance', 'events'])],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $thread = DiscussionThread::create([
            'society_id' => $society->id,
            'created_by_user_id' => $request->user()?->id,
            'title' => $validated['title'],
            'channel' => $validated['channel'] ?? 'general',
            'body' => $validated['body'],
            'is_locked' => false,
            'posts_count' => 0,
        ]);

        return ApiResponse::created($thread->load('author:id,name'), 'Discussion thread created.');
    }

    public function threadPosts(DiscussionThread $thread): JsonResponse
    {
        $posts = DiscussionPost::query()
            ->with('user:id,name')
            ->where('thread_id', $thread->id)
            ->orderBy('id')
            ->get();

        return ApiResponse::success([
            'thread' => $thread->load('author:id,name'),
            'posts' => $posts,
        ]);
    }

    public function addThreadPost(Request $request, DiscussionThread $thread): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ($thread->is_locked) {
            return ApiResponse::error('This discussion thread is locked.', 422, 'THREAD_LOCKED');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:3000'],
        ]);

        $post = DB::transaction(function () use ($thread, $validated, $society, $request): DiscussionPost {
            $post = DiscussionPost::create([
                'society_id' => $society->id,
                'thread_id' => $thread->id,
                'user_id' => $request->user()?->id,
                'body' => $validated['body'],
                'created_at' => now(),
            ]);

            $thread->increment('posts_count');

            return $post;
        });

        return ApiResponse::created($post->load('user:id,name'), 'Reply posted.');
    }
}
