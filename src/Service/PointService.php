<?php

namespace HuseyinFiliz\Leaderboard\Service;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use HuseyinFiliz\Leaderboard\Event\PointsUpdated;
use HuseyinFiliz\Leaderboard\Model\LeaderboardPoint;
use HuseyinFiliz\Leaderboard\Model\LeaderboardUserTotal;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;

class PointService
{
    protected array $defaults = [
        'discussion_started' => 1,
        'post_created' => 1,
        'daily_login' => 1,
        'like_received' => 1,
        'like_given' => 0,
        'reaction_received' => 1,
        'reaction_given' => 0,
        'best_answer' => 2,
        'badge_earned' => 3,
        'upvote_received' => 1,
        'downvote_received' => -1,
    ];

    public function __construct(protected SettingsRepositoryInterface $settings, protected Cache $cache, protected ConnectionInterface $db, protected ExtensionManager $extensions, protected ?Dispatcher $events = null)
    {
    }

    public function award(User $user, int $points, string $reason, ?int $subjectId = null, ?string $subjectType = null, ?int $actorId = null): void
    {
        if ($points === 0) {
            return;
        }

        $this->db->transaction(function () use ($user, $points, $reason, $subjectId, $subjectType, $actorId) {
            $this->ensureUserTotal($user);

            LeaderboardPoint::create([
                'user_id' => $user->id,
                'reason' => $reason,
                'subject_id' => $subjectId,
                'subject_type' => $subjectType,
                'actor_id' => $actorId,
                'created_at' => Carbon::now(),
            ]);

            LeaderboardUserTotal::where('user_id', $user->id)
                ->increment('points_total', $points);
        });

        $this->events?->dispatch(new PointsUpdated($user));

        if ($reason !== 'daily_login') {
            $this->checkDailyLogin($user);
        }
    }

    public function revoke(User $user, string $reason, ?int $subjectId = null, ?string $subjectType = null, ?int $actorId = null): void
    {
        $changed = $this->db->transaction(function () use ($user, $reason, $subjectId, $subjectType, $actorId) {
            $query = LeaderboardPoint::where('user_id', $user->id)
                ->where('reason', $reason);

            if ($subjectId !== null) {
                $query->where('subject_id', $subjectId);
            }

            if ($subjectType !== null) {
                $query->where('subject_type', $subjectType);
            }

            if ($actorId !== null) {
                $query->where('actor_id', $actorId);
            }

            $ids = $query->lockForUpdate()->pluck('id');

            if ($ids->isEmpty()) {
                return false;
            }

            foreach ($ids->chunk(500) as $idChunk) {
                LeaderboardPoint::whereIn('id', $idChunk->all())->delete();
            }

            $totalPoints = $ids->count() * $this->getPointsForReason($reason);

            if ($totalPoints !== 0) {
                LeaderboardUserTotal::where('user_id', $user->id)
                    ->decrement('points_total', $totalPoints);

                return true;
            }

            return false;
        });

        if ($changed) {
            $this->events?->dispatch(new PointsUpdated($user));
        }
    }

    public function revokeBulkBySubject(string $reason, int $subjectId, ?string $subjectType = null, ?int $actorId = null): void
    {
        $affected = $this->db->transaction(function () use ($reason, $subjectId, $subjectType, $actorId) {
            $query = LeaderboardPoint::where('reason', $reason)
                ->where('subject_id', $subjectId);

            if ($subjectType !== null) {
                $query->where('subject_type', $subjectType);
            }

            if ($actorId !== null) {
                $query->where('actor_id', $actorId);
            }

            $pointsPerAction = $this->getPointsForReason($reason);
            $affected = [];

            if ($pointsPerAction !== 0) {
                $countsByUser = (clone $query)->selectRaw('user_id, COUNT(*) as cnt')
                    ->groupBy('user_id')
                    ->pluck('cnt', 'user_id');

                $decrements = [];

                foreach ($countsByUser as $userId => $count) {
                    $pts = (int) $count * $pointsPerAction;

                    if ($pts !== 0) {
                        $decrements[(int) $userId] = $pts;
                    }
                }

                $this->decrementTotalsBulk($decrements);
                $affected = array_keys($decrements);
            }

            $query->delete();

            return $affected;
        });

        $this->dispatchPointsUpdatedForUserIds($affected);
    }

    /**
     * Dispatch PointsUpdated for each unique affected user ID after transactions commit.
     *
     * @param  array<int, int|string>  $userIds
     */
    public function dispatchPointsUpdatedForUserIds(array $userIds): void
    {
        if (! $this->events || empty($userIds)) {
            return;
        }

        $uniqueIds = array_values(array_unique(array_map('intval', $userIds)));

        foreach (array_chunk($uniqueIds, 500) as $chunk) {
            foreach (User::query()->whereIn('id', $chunk)->get() as $user) {
                $this->events->dispatch(new PointsUpdated($user));
            }
        }
    }

    /**
     * Decrement leaderboard_user_totals for multiple users in chunked CASE updates.
     *
     * @param  array<int|string, int>  $decrements  Map of user_id => points to deduct (negative values add points)
     */
    public function decrementTotalsBulk(array $decrements): void
    {
        $nonZero = [];

        foreach ($decrements as $userId => $points) {
            $pts = (int) $points;

            if ($pts !== 0) {
                $nonZero[(int) $userId] = $pts;
            }
        }

        if (empty($nonZero)) {
            return;
        }

        $table = $this->db->getTablePrefix().'leaderboard_user_totals';

        foreach (array_chunk($nonZero, 200, true) as $chunk) {
            $caseSql = 'CASE user_id';
            $bindings = [];
            $userIds = [];

            foreach ($chunk as $userId => $points) {
                $uid = (int) $userId;
                $pts = (int) $points;
                $caseSql .= ' WHEN ? THEN ?';
                $bindings[] = $uid;
                $bindings[] = $pts;
                $userIds[] = $uid;
            }

            $caseSql .= ' ELSE 0 END';
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));

            $this->db->update(
                "UPDATE {$table} SET points_total = points_total - ({$caseSql}) WHERE user_id IN ({$placeholders})",
                array_merge($bindings, $userIds)
            );
        }
    }

    public function ensureUserTotal(User $user): void
    {
        LeaderboardUserTotal::firstOrCreate(
            ['user_id' => $user->id],
            ['points_total' => 0]
        );
    }

    public function getPointsForReason(string $reason): int
    {
        $default = $this->defaults[$reason] ?? 0;

        return (int) $this->settings->get("huseyinfiliz-leaderboard.points_{$reason}", $default);
    }

    public function isExcludedByTags(Discussion $discussion): bool
    {
        if (! $this->extensions->isEnabled('flarum-tags')) {
            return false;
        }

        $excludedTagIds = $this->getExcludedTagIds();

        if (empty($excludedTagIds)) {
            return false;
        }

        return $this->db->table('discussion_tag')
            ->where('discussion_id', $discussion->id)
            ->whereIn('tag_id', $excludedTagIds)
            ->exists();
    }

    public function isExcludedByGroup(User $user): bool
    {
        $excludedGroupIds = $this->getExcludedGroupIds();

        if (empty($excludedGroupIds)) {
            return false;
        }

        return $user->groups()->whereIn('groups.id', $excludedGroupIds)->exists();
    }

    public function checkDailyLogin(User $user): void
    {
        $today = Carbon::today()->toDateString();
        $cacheKey = "leaderboard_daily_login:{$user->id}:{$today}";

        if (! $this->cache->add($cacheKey, true, 86400)) {
            return;
        }

        // DB fallback: if cache was cleared, check if already awarded today
        $alreadyAwarded = LeaderboardPoint::where('user_id', $user->id)
            ->where('reason', 'daily_login')
            ->whereDate('created_at', $today)
            ->exists();

        if ($alreadyAwarded) {
            return;
        }

        $points = $this->getPointsForReason('daily_login');

        if ($points !== 0) {
            $this->award($user, $points, 'daily_login');
        }
    }

    public function getExcludedTagIds(): array
    {
        $value = $this->settings->get('huseyinfiliz-leaderboard.excluded_tags', '');

        if (empty($value)) {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Build a CASE expression that maps each reason to its current point value.
     *
     * Returns ['sql' => 'CASE reason WHEN ? THEN ? ... END', 'bindings' => [...]]
     */
    public function buildPointsCaseSql(): array
    {
        $reasons = array_keys($this->defaults);

        $case = 'CASE reason';
        $bindings = [];

        foreach ($reasons as $reason) {
            $pts = $this->getPointsForReason($reason);
            $case .= ' WHEN ? THEN ?';
            $bindings[] = $reason;
            $bindings[] = $pts;
        }

        $case .= ' ELSE 0 END';

        return ['sql' => $case, 'bindings' => $bindings];
    }

    public function getExcludedGroupIds(): array
    {
        $value = $this->settings->get('huseyinfiliz-leaderboard.excluded_groups', '');

        if (empty($value)) {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
