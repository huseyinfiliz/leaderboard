<?php

namespace HuseyinFiliz\Leaderboard\Listener;

use Flarum\Discussion\Event\Deleted as DiscussionDeleted;
use Flarum\Discussion\Event\Deleting as DiscussionDeleting;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Post;
use HuseyinFiliz\Leaderboard\Model\LeaderboardPoint;
use HuseyinFiliz\Leaderboard\Service\PointService;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;

class ContentDeletedListener
{
    public function __construct(protected PointService $pointService, protected ConnectionInterface $db)
    {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(PostDeleted::class, [$this, 'handlePostDeleted']);
        $events->listen(DiscussionDeleting::class, [$this, 'handleDiscussionDeleting']);
        $events->listen(DiscussionDeleted::class, [$this, 'handleDiscussionDeleted']);
    }

    public function handlePostDeleted(PostDeleted $event): void
    {
        $user = $event->post->user;

        if (! $user) {
            return;
        }

        $this->pointService->revoke(
            $user,
            'post_created',
            $event->post->id,
            'post'
        );

        // Also revoke any like/reaction/vote points tied to this post
        $this->revokeRelatedPoints($event->post->id);
    }

    public function handleDiscussionDeleting(DiscussionDeleting $event): void
    {
        // Run before the discussion is deleted so posts are still queryable prior to cascade deletion.
        $this->revokeDiscussionPostPoints($event->discussion->id);
    }

    public function handleDiscussionDeleted(DiscussionDeleted $event): void
    {
        $user = $event->discussion->user;

        if ($user) {
            $this->pointService->revoke(
                $user,
                'discussion_started',
                $event->discussion->id,
                'discussion'
            );
        }

        // Revoke best_answer points for this discussion (could belong to any user)
        $this->pointService->revokeBulkBySubject('best_answer', $event->discussion->id, 'discussion');

        // Flarum cascades post deletion via SQL (no PostDeleted events fired),
        // so we must bulk-revoke all post-level points for this discussion's posts.
        $this->revokeDiscussionPostPoints($event->discussion->id);
    }

    /**
     * Revoke engagement points for a single post (likes, reactions, votes).
     * These use revokeBulkBySubject because the points may belong to different users.
     */
    protected function revokeRelatedPoints(int $postId): void
    {
        $reasons = ['post_created', 'like_received', 'like_given', 'reaction_received', 'reaction_given', 'upvote_received', 'downvote_received'];

        foreach ($reasons as $reason) {
            $this->pointService->revokeBulkBySubject($reason, $postId, 'post');
        }
    }

    /**
     * When a discussion is deleted, Flarum cascades post deletion via SQL
     * without firing individual PostDeleted events. Bulk-revoke all post-level
     * points for the discussion's posts in chunks before cascade removes them.
     */
    protected function revokeDiscussionPostPoints(int $discussionId): void
    {
        $postReasons = [
            'post_created',
            'like_received',
            'like_given',
            'reaction_received',
            'reaction_given',
            'upvote_received',
            'downvote_received',
        ];

        $affectedUserIds = [];

        Post::where('discussion_id', $discussionId)
            ->select('id')
            ->chunkById(500, function ($posts) use ($postReasons, &$affectedUserIds) {
                $chunk = $posts->pluck('id')->all();

                if (empty($chunk)) {
                    return;
                }

                $chunkAffected = $this->db->transaction(function () use ($chunk, $postReasons) {
                    $rows = LeaderboardPoint::whereIn('subject_id', $chunk)
                        ->where('subject_type', 'post')
                        ->whereIn('reason', $postReasons)
                        ->selectRaw('user_id, reason, COUNT(*) as cnt')
                        ->groupBy('user_id', 'reason')
                        ->get();

                    $decrements = [];

                    foreach ($rows as $row) {
                        $pts = (int) $row->cnt * $this->pointService->getPointsForReason($row->reason);

                        if ($pts !== 0) {
                            $userId = (int) $row->user_id;
                            $decrements[$userId] = ($decrements[$userId] ?? 0) + $pts;
                        }
                    }

                    LeaderboardPoint::whereIn('subject_id', $chunk)
                        ->where('subject_type', 'post')
                        ->whereIn('reason', $postReasons)
                        ->delete();

                    $this->pointService->decrementTotalsBulk($decrements);

                    return array_keys($decrements);
                });

                foreach ($chunkAffected as $userId) {
                    $affectedUserIds[$userId] = true;
                }
            });

        $this->pointService->dispatchPointsUpdatedForUserIds(array_keys($affectedUserIds));
    }
}
