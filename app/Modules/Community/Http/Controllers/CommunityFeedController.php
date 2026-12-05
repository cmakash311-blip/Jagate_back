<?php

namespace App\Modules\Community\Http\Controllers;

use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Community\Models\CommunityPost;
use App\Modules\Community\Models\CommunityPostComment;
use App\Modules\Community\Models\CommunityPostLike;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommunityFeedController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
    ) {}

    public function posts(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $isModerator = $request->user()?->hasSocietyPermission($society->id, 'society.notices.manage') ?? false;

        $query = CommunityPost::query()
            ->with([
                'author:id,name',
                'flat:id,flat_number',
                'comments' => fn ($q) => $q->where('is_hidden', false)->with('author:id,name')->limit(10),
            ])
            ->orderByDesc('is_pinned')
            ->orderByDesc('id');

        if (! $isModerator) {
            $query->where('moderation_status', 'approved');
        } elseif ($request->filled('moderation_status')) {
            $query->where('moderation_status', (string) $request->input('moderation_status'));
        }

        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }

        return ApiResponse::success(['posts' => $query->limit(50)->get()]);
    }

    public function storePost(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'category' => ['required', Rule::in(['general', 'achievement', 'lost_found', 'photo', 'appreciation', 'safety'])],
            'title' => ['required', 'string', 'max:180'],
            'content' => ['required', 'string', 'max:5000'],
            'media' => ['nullable', 'file', 'max:2048'],
        ]);

        $mediaPath = null;
        if ($request->hasFile('media')) {
            $mediaPath = $this->fileStorage->storeSocietyFile(
                $request->file('media'),
                $society->id,
                'community',
                'public',
                ['image/jpeg', 'image/png', 'image/webp']
            );
        }

        $post = CommunityPost::create([
            'society_id' => $society->id,
            'author_user_id' => $request->user()?->id,
            'flat_id' => $validated['flat_id'] ?? null,
            'category' => $validated['category'],
            'title' => trim($validated['title']),
            'content' => trim($validated['content']),
            'media_path' => $mediaPath,
            'moderation_status' => 'approved',
        ]);

        return ApiResponse::created($post->load(['author:id,name', 'flat:id,flat_number']), 'Community post published.');
    }

    public function toggleLike(Request $request, CommunityPost $post): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $userId = $request->user()?->id;

        if ($post->moderation_status !== 'approved') {
            return ApiResponse::error('Cannot react to a non-approved post.', 422, 'POST_NOT_APPROVED');
        }

        $result = DB::transaction(function () use ($society, $post, $userId): array {
            $locked = CommunityPost::query()->lockForUpdate()->findOrFail($post->id);
            $existing = CommunityPostLike::query()
                ->where('community_post_id', $locked->id)
                ->where('user_id', $userId)
                ->first();

            $liked = false;
            if ($existing !== null) {
                $existing->delete();
                $locked->update(['likes_count' => max(0, $locked->likes_count - 1)]);
            } else {
                CommunityPostLike::create([
                    'society_id' => $society->id,
                    'community_post_id' => $locked->id,
                    'user_id' => $userId,
                ]);
                $locked->update(['likes_count' => $locked->likes_count + 1]);
                $liked = true;
            }

            return ['liked' => $liked, 'likes_count' => $locked->fresh()->likes_count];
        });

        return ApiResponse::success($result, $result['liked'] ? 'Post liked.' : 'Like removed.');
    }

    public function comment(Request $request, CommunityPost $post): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ($post->moderation_status !== 'approved') {
            return ApiResponse::error('Comments are disabled on non-approved posts.', 422, 'POST_NOT_APPROVED');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $comment = DB::transaction(function () use ($request, $society, $post, $validated): CommunityPostComment {
            $locked = CommunityPost::query()->lockForUpdate()->findOrFail($post->id);
            $comment = CommunityPostComment::create([
                'society_id' => $society->id,
                'community_post_id' => $locked->id,
                'user_id' => $request->user()?->id,
                'body' => trim($validated['body']),
            ]);
            $locked->update(['comments_count' => $locked->comments_count + 1]);

            return $comment->load('author:id,name');
        });

        return ApiResponse::created($comment, 'Comment added.');
    }

    public function moderatePost(Request $request, CommunityPost $post): JsonResponse
    {
        $validated = $request->validate([
            'moderation_status' => ['sometimes', Rule::in(['approved', 'flagged', 'rejected', 'pending'])],
            'is_pinned' => ['sometimes', 'boolean'],
        ]);

        $updates = [
            'moderated_by_user_id' => $request->user()?->id,
            'moderated_at' => now(),
        ];
        if (isset($validated['moderation_status'])) {
            $updates['moderation_status'] = $validated['moderation_status'];
        }
        if (array_key_exists('is_pinned', $validated)) {
            $updates['is_pinned'] = (bool) $validated['is_pinned'];
        }

        $post->update($updates);

        return ApiResponse::success($post->fresh(['author:id,name', 'flat:id,flat_number']), 'Post moderation updated.');
    }
}
