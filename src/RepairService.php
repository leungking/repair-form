<?php

namespace Hooey\RepairForm;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\User\User;
use Hooey\RepairForm\Notification\RepairCreatedBlueprint;
use Hooey\RepairForm\Notification\RepairStatusChangedBlueprint;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Server-side repair creation and status changes.
 *
 * Discussions are built with core models (same approach as the election
 * plugin): title mutator sets the slug, CommentPost assigns its number,
 * tags are attached before Started is dispatched so tag metadata counts
 * the discussion. Known limitation, shared with election: this bypasses
 * the API resource layer, so approval-extension holds do not apply;
 * the verified-resident gate below is the creation control instead.
 */
class RepairService
{
    public function __construct(
        protected RepairConfig $config,
        protected Dispatcher $events,
        protected NotificationSyncer $notifications
    ) {
    }

    /**
     * Active residence membership for the actor, optionally for one
     * specific residence: status='active' and not past expires_at
     * (the residences model's active() scope), so revoked/expired
     * certifications confer nothing. Role is not filtered
     * (owner/family/tenant all count as certified for repairs).
     */
    public function activeMembership(User $actor, ?int $residenceId = null): ?ResidenceMembership
    {
        try {
            $query = ResidenceMembership::query()->active()
                ->where('user_id', $actor->id);
            if ($residenceId !== null) {
                $query->where('residence_id', $residenceId);
            }

            return $query->orderBy('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Repairs created by this user in the last hour (rate limit). */
    public function recentCreateCount(User $actor): int
    {
        try {
            if (! Repair::tableExists()) {
                return 0;
            }

            return Repair::query()
                ->where('user_id', $actor->id)
                ->where('created_at', '>', Carbon::now()->subHour())
                ->count();
        } catch (\Throwable $e) {
            return PHP_INT_MAX; // fail closed
        }
    }

    public function isVerifiedResident(User $actor): bool
    {
        return $this->activeMembership($actor) !== null;
    }

    /**
     * @param array{title:string, body:string, category:string, urgency:string,
     *              contact:?string, appointment_at:?string, residence_id:?int,
     *              include_house:bool} $data validated input
     * @return array{discussion: Discussion, repair: Repair}
     */
    public function create(User $actor, array $data, ?Residence $residence): array
    {
        $parentTag = $this->config->parentTag();
        if (! $parentTag) {
            throw new \RuntimeException('维修板块未配置，请管理员查看自检接口。');
        }

        $body = $this->buildBody($data, $residence);
        $now = Carbon::now();

        $result = (new Discussion())->getConnection()->transaction(function () use ($actor, $data, $residence, $parentTag, $body, $now) {
            $discussion = new Discussion();
            $discussion->title = $data['title'];
            $discussion->user_id = $actor->id;
            $discussion->created_at = $now;
            $discussion->comment_count = 0;
            $discussion->save();

            $post = new CommentPost();
            $post->discussion_id = $discussion->id;
            $post->user_id = $actor->id;
            $post->content = $body;
            $post->created_at = $now;
            $post->save();

            $discussion->setFirstPost($post);
            $discussion->setLastPost($post);
            $discussion->refreshCommentCount();
            $discussion->tags()->attach([(int) $parentTag->id]); // status lives in hooey_repairs, not tags
            $discussion->save();

            $repair = new Repair();
            $repair->discussion_id = $discussion->id;
            $repair->user_id = $actor->id;
            $repair->residence_id = $residence ? (int) $residence->id : null;
            $repair->category = $data['category'];
            $repair->urgency = $data['urgency'];
            $repair->contact = $data['contact'];
            $repair->appointment_at = $data['appointment_at'];
            $repair->status = RepairStatus::PENDING;
            $repair->save();

            return [$discussion, $repair];
        });

        [$discussion, $repair] = $result;

        $this->events->dispatch(new Started($discussion, $actor));

        // Notify handlers; a notification failure must not fail creation.
        try {
            $handlers = array_values(array_filter(
                $this->config->handlerUsers(),
                fn (User $u) => (int) $u->id !== (int) $actor->id
            ));
            if ($handlers) {
                $this->notifications->sync(new RepairCreatedBlueprint($discussion, $actor), $handlers);
            }
        } catch (\Throwable $e) {
            error_log('[leungking-repair-form] repairCreated notification failed: '.$e->getMessage());
        }

        return ['discussion' => $discussion->fresh(), 'repair' => $repair];
    }

    /**
     * Public body: category/urgency and (only when the author opted in)
     * community+building+unit. The exact room number, contact and
     * appointment never enter the body; they stay in hooey_repairs.
     */
    private function buildBody(array $data, ?Residence $residence): string
    {
        $lines = [];
        if ($residence && $data['include_house']) {
            $lines[] = '房屋：'.$residence->community.$residence->building.$residence->unit.'（房号已单独留给物业，不在帖内公开）';
        }
        $lines[] = '类别：'.(RepairStatus::CATEGORIES[$data['category']] ?? $data['category']);
        $lines[] = '紧急程度：'.(RepairStatus::URGENCIES[$data['urgency']] ?? $data['urgency']);

        return implode("\n", $lines)."\n\n".$data['body'];
    }

    /**
     * Change status: update structured record, audit log, reply
     * post in-thread, notify author.
     *
     * The repair/discussion rows are locked (SELECT ... FOR UPDATE)
     * and the current status and transition are re-checked inside
     * the transaction, so concurrent handlers cannot both apply a
     * transition or double-notify. Asking for the status the repair
     * already has is an idempotent no-op (changed=false, no post,
     * no notification, no audit row). Status flipping is capped at
     * 10 changes per repair per hour to stop notification spam.
     *
     * @return array{record: Repair, changed: bool}
     * @throws \DomainException invalid transition from current status
     * @throws \OverflowException too many status changes this hour
     */
    public function changeStatus(User $actor, Discussion $discussion, ?Repair $repair, string $newStatus): array
    {
        $statusTags = $this->config->statusTags(); // legacy only, for stripping old status tags
        $statusTagIds = array_values(array_filter(array_map(
            fn ($tag) => $tag ? (int) $tag->id : null,
            $statusTags
        )));
        $oldTags = $discussion->tags->all();

        $run = function () use ($actor, $discussion, $newStatus, $oldTags, $statusTagIds) {
            $result = (new Discussion())->getConnection()->transaction(
                function () use ($actor, $discussion, $newStatus, $statusTagIds) {
                    $lockedDiscussion = Discussion::query()
                        ->where('id', $discussion->id)
                        ->lockForUpdate()
                        ->first() ?? $discussion;
                    $lockedDiscussion->load('tags');

                    $record = Repair::tableExists()
                        ? Repair::query()
                            ->where('discussion_id', $lockedDiscussion->id)
                            ->lockForUpdate()
                            ->first()
                        : null;

                    $oldStatus = $record ? $record->status
                        : $this->statusFromTags($lockedDiscussion);

                    if ($oldStatus === $newStatus) {
                        if (! $record) {
                            // Legacy thread: backfill the record so
                            // the status is structured from now on,
                            // still without post/notification.
                            $record = new Repair();
                            $record->discussion_id = $lockedDiscussion->id;
                            $record->user_id = $lockedDiscussion->user_id;
                            $record->category = 'other';
                            $record->urgency = 'normal';
                            $record->status = $newStatus;
                            $record->save();
                        }

                        return ['record' => $record, 'changed' => false,
                            'discussion' => $lockedDiscussion];
                    }

                    if (! RepairStatus::canTransition($oldStatus, $newStatus)) {
                        $fromLabel = $oldStatus ? RepairStatus::LABELS[$oldStatus] : '未知';
                        throw new \DomainException(
                            "不能从「{$fromLabel}」直接改为「".RepairStatus::LABELS[$newStatus].'」。'
                        );
                    }

                    if ($this->recentStatusChangeCount((int) $lockedDiscussion->id) >= 10) {
                        throw new \OverflowException('该维修单状态变更太频繁，请稍后再试。');
                    }

                    if (! $record) {
                        // Backfill a structured record for legacy repair threads.
                        $record = new Repair();
                        $record->discussion_id = $lockedDiscussion->id;
                        $record->user_id = $lockedDiscussion->user_id;
                        $record->category = 'other';
                        $record->urgency = 'normal';
                    }
                    $record->status = $newStatus;
                    if ($newStatus === RepairStatus::PROCESSING) {
                        $record->assignee_id = $actor->id;
                    }
                    $record->save();

                    // Strip any legacy status tags; status is structured only.
                    $currentIds = $lockedDiscussion->tags->pluck('id')
                        ->map(fn ($id) => (int) $id)->all();
                    $newIds = array_values(array_diff($currentIds, $statusTagIds));
                    if ($newIds !== $currentIds) {
                        $lockedDiscussion->tags()->sync($newIds);
                    }

                    $this->writeAuditLog($record, $actor, $oldStatus, $newStatus);

                    // In-thread audit trail; also gives subscribers the
                    // standard reply notification.
                    $post = new CommentPost();
                    $post->discussion_id = $lockedDiscussion->id;
                    $post->user_id = $actor->id;
                    $post->content = '维修状态已更新为：'.RepairStatus::LABELS[$newStatus].'。';
                    $post->created_at = Carbon::now();
                    $post->save();

                    $lockedDiscussion->setLastPost($post);
                    $lockedDiscussion->refreshCommentCount();
                    $lockedDiscussion->save();

                    return ['record' => $record, 'changed' => true,
                        'tags_changed' => $newIds !== $currentIds,
                        'discussion' => $lockedDiscussion];
                }
            );

            if (! $result['changed']) {
                return $result;
            }

            $lockedDiscussion = $result['discussion'];
            // Only when legacy status tags were actually stripped.
            // Dispatching with unchanged tags makes flarum/tags try to
            // create a DiscussionTaggedPost for a no-op change, which
            // fails on the post_mentions_tag FK and 500s the request
            // even though the status change itself already committed.
            if (! empty($result['tags_changed'])) {
                $this->events->dispatch(new DiscussionWasTagged($lockedDiscussion, $actor, $oldTags));
            }

            try {
                $author = $lockedDiscussion->user;
                if ($author && (int) $author->id !== (int) $actor->id) {
                    $this->notifications->sync(
                        new RepairStatusChangedBlueprint($lockedDiscussion, $actor, $newStatus),
                        [$author]
                    );
                }
            } catch (\Throwable $e) {
                error_log('[leungking-repair-form] repairStatusChanged notification failed: '.$e->getMessage());
            }

            return $result;
        };

        // One alert/email per user for this action even if the author is
        // also subscribed to the thread (Flarum 2.1 NotificationScope).
        $scopeClass = 'Flarum\\Notification\\NotificationScope';
        $result = (class_exists($scopeClass) && method_exists($scopeClass, 'run'))
            ? $scopeClass::run($run)
            : $run();

        return ['record' => $result['record'], 'changed' => $result['changed']];
    }

    /** Status changes logged for this repair in the last hour. */
    private function recentStatusChangeCount(int $discussionId): int
    {
        try {
            $connection = (new Repair())->getConnection();
            if (! $connection->getSchemaBuilder()->hasTable('hooey_repair_status_logs')) {
                return 0;
            }

            return $connection->table('hooey_repair_status_logs')
                ->where('discussion_id', $discussionId)
                ->where('created_at', '>', Carbon::now()->subHour())
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function statusFromTags(Discussion $discussion): ?string
    {
        $ids = $this->config->statusTagIds();
        foreach ($discussion->tags as $tag) {
            foreach ($ids as $status => $id) {
                if ($id !== null && (int) $tag->id === $id) {
                    return $status;
                }
            }
        }

        return null;
    }

    private function writeAuditLog(Repair $repair, User $actor, ?string $from, string $to): void
    {
        try {
            $connection = $repair->getConnection();
            if (! $connection->getSchemaBuilder()->hasTable('hooey_repair_status_logs')) {
                return;
            }
            $now = Carbon::now();
            $connection->table('hooey_repair_status_logs')->insert([
                'repair_id' => $repair->id,
                'discussion_id' => $repair->discussion_id,
                'actor_id' => $actor->id,
                'from_status' => $from,
                'to_status' => $to,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            error_log('[leungking-repair-form] audit log failed: '.$e->getMessage());
        }
    }
}
