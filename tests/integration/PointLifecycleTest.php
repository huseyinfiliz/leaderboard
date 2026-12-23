<?php

/*
 * This file is part of huseyinfiliz/leaderboard.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Leaderboard\Tests\Integration;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use HuseyinFiliz\Leaderboard\Event\PointsUpdated;
use HuseyinFiliz\Leaderboard\Model\LeaderboardPoint;
use HuseyinFiliz\Leaderboard\Model\LeaderboardUserTotal;
use HuseyinFiliz\Leaderboard\Service\PointService;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

class PointLifecycleTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('huseyinfiliz-leaderboard');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'user3', 'email' => 'user3@example.com', 'is_email_confirmed' => true],
            ],
            Discussion::class => [
                ['id' => 10, 'title' => 'Test Discussion', 'user_id' => 2, 'created_at' => '2026-03-01 10:00:00', 'comment_count' => 2, 'participant_count' => 2],
            ],
            Post::class => [
                ['id' => 100, 'discussion_id' => 10, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>First</p></t>', 'created_at' => '2026-03-01 10:00:00'],
                ['id' => 101, 'discussion_id' => 10, 'number' => 2, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'created_at' => '2026-03-01 10:05:00'],
            ],
        ]);
    }

    #[Test]
    public function award_and_revoke_update_totals_and_dispatch_events(): void
    {
        $this->setting('huseyinfiliz-leaderboard.points_daily_login', 5);

        $container = $this->app()->getContainer();
        $service = $container->make(PointService::class);
        $events = $container->make(Dispatcher::class);

        $updatedUserIds = [];
        $events->listen(PointsUpdated::class, function (PointsUpdated $event) use (&$updatedUserIds) {
            $updatedUserIds[] = $event->user->id;
        });

        $user = User::findOrFail(2);
        $service->award($user, 5, 'daily_login');

        $this->assertSame(5, (int) LeaderboardUserTotal::findOrFail(2)->points_total);
        $this->assertSame([2], $updatedUserIds);

        // Revoking a non-existent record should not dispatch PointsUpdated.
        $service->revoke($user, 'best_answer', 999, 'discussion');
        $this->assertSame([2], $updatedUserIds);

        $service->revoke($user, 'daily_login');
        $this->assertSame(0, (int) LeaderboardUserTotal::findOrFail(2)->points_total);
        $this->assertSame(0, LeaderboardPoint::where('user_id', 2)->where('reason', 'daily_login')->count());
        $this->assertSame([2, 2], $updatedUserIds);
    }

    #[Test]
    public function revoke_bulk_by_subject_updates_multiple_users_and_dispatches_events(): void
    {
        $this->setting('huseyinfiliz-leaderboard.points_like_given', 2);

        $this->prepareDatabase([
            'leaderboard_user_totals' => [
                ['user_id' => 2, 'points_total' => 10],
                ['user_id' => 3, 'points_total' => 8],
            ],
            'leaderboard_points' => [
                ['id' => 1, 'user_id' => 2, 'reason' => 'like_given', 'subject_id' => 101, 'subject_type' => 'post', 'actor_id' => 2, 'created_at' => '2026-03-01 10:10:00'],
                ['id' => 2, 'user_id' => 3, 'reason' => 'like_given', 'subject_id' => 101, 'subject_type' => 'post', 'actor_id' => 3, 'created_at' => '2026-03-01 10:11:00'],
            ],
        ]);

        $container = $this->app()->getContainer();
        $service = $container->make(PointService::class);
        $events = $container->make(Dispatcher::class);

        $updatedUserIds = [];
        $events->listen(PointsUpdated::class, function (PointsUpdated $event) use (&$updatedUserIds) {
            $updatedUserIds[] = $event->user->id;
        });

        $service->revokeBulkBySubject('like_given', 101, 'post');

        sort($updatedUserIds);
        $this->assertSame(8, (int) LeaderboardUserTotal::findOrFail(2)->points_total);
        $this->assertSame(6, (int) LeaderboardUserTotal::findOrFail(3)->points_total);
        $this->assertSame(0, LeaderboardPoint::where('subject_id', 101)->count());
        $this->assertSame([2, 3], $updatedUserIds);
    }

    #[Test]
    public function deleting_discussion_revokes_all_post_level_points_and_dispatches_events(): void
    {
        $this->setting('huseyinfiliz-leaderboard.points_like_given', 1);

        $this->prepareDatabase([
            'leaderboard_user_totals' => [
                ['user_id' => 2, 'points_total' => 10],
                ['user_id' => 3, 'points_total' => 10],
            ],
            'leaderboard_points' => [
                ['id' => 1, 'user_id' => 2, 'reason' => 'discussion_started', 'subject_id' => 10, 'subject_type' => 'discussion', 'actor_id' => null, 'created_at' => '2026-03-01 10:00:00'],
                ['id' => 2, 'user_id' => 3, 'reason' => 'post_created', 'subject_id' => 101, 'subject_type' => 'post', 'actor_id' => null, 'created_at' => '2026-03-01 10:05:00'],
                ['id' => 3, 'user_id' => 3, 'reason' => 'like_received', 'subject_id' => 101, 'subject_type' => 'post', 'actor_id' => 2, 'created_at' => '2026-03-01 10:06:00'],
                ['id' => 4, 'user_id' => 2, 'reason' => 'like_given', 'subject_id' => 101, 'subject_type' => 'post', 'actor_id' => 2, 'created_at' => '2026-03-01 10:06:00'],
            ],
        ]);

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $updatedUserIds = [];
        $events->listen(PointsUpdated::class, function (PointsUpdated $event) use (&$updatedUserIds) {
            $updatedUserIds[] = $event->user->id;
        });

        $response = $this->send(
            $this->request('DELETE', '/api/discussions/10', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertSame(0, LeaderboardPoint::count());
        // User 2 lost discussion_started (1) + like_given (1) = 2.
        $this->assertSame(8, (int) LeaderboardUserTotal::findOrFail(2)->points_total);
        // User 3 lost post_created (1) + like_received (1) = 2.
        $this->assertSame(8, (int) LeaderboardUserTotal::findOrFail(3)->points_total);
        $this->assertContains(2, $updatedUserIds);
        $this->assertContains(3, $updatedUserIds);
    }
}
