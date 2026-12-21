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
     * specific residence. Defensive about the residences plugin adding
     * status/role columns: when a status column exists only 'active'
     * counts; role is not filtered (owner/resident/tenant all count as
     * certified for repair purposes).
     */
    public function activeMembership(User $actor, ?int $residenceId = null): ?ResidenceMembership
    {
        try {
            $query = ResidenceMembership::query()->where('user_id', $actor->id);
            if ($residenceId !== null) {
                $query->where('residence_id', $residenceId);
            }

            $schema = (new ResidenceMembership())->getConnection()->getSchemaBuilder();
            if ($schema->hasColumn('hooey_residence_memberships', 'status')) {
                $query->where('status', 'active');
            }

            return $query->orderBy('id')->first();
        } catch (\Throwable $e) {
            return null;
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
        $pendingTag = $this->config->statusTags()[RepairStatus::PENDING] ?? null;
        if (! $parentTag || ! $pendingTag) {
            throw new \RuntimeException('维修板块或待处理状态标签未配置，请管理员查看自检接口。');
        }

        $body = $this->buildBody($data, $residence);
        $now = Carbon::now();

        $result = (new Discussion())->getConnection()->transaction(function () use ($actor, $data, $residence, $parentTag, $pendingTag, $body, $now) {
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
            $discussion->tags()->attach([(int) $parentTag->id, (int) $pendingTag->id]);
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
     * Change status: update record, sync status tag, audit log, reply
     * post in-thread, notify author. Caller validated the transition.
     */
    public function changeStatus(User $actor, Discussion $discussion, ?Repair $repair, string $newStatus): Repair
    {
        $statusTags = $this->config->statusTags();
        $newTag = $statusTags[$newStatus] ?? null;
        if (! $newTag) {
            throw new \RuntimeException('状态标签未配置，请管理员查看自检接口。');
        }

        $oldStatus = $repair ? $repair->status : $this->statusFromTags($discussion);
        $oldTags = $discussion->tags->all();
        $statusTagIds = array_values(array_filter(array_map(
            fn ($tag) => $tag ? (int) $tag->id : null,
            $statusTags
        )));

        $run = function () use ($actor, $discussion, $repair, $newStatus, $newTag, $oldStatus, $oldTags, $statusTagIds) {
            $record = (new Discussion())->getConnection()->transaction(function () use ($actor, $discussion, $repair, $newStatus, $newTag, $oldStatus, $statusTagIds) {
                $record = $repair ?: new Repair();
                if (! $record->exists) {
                    // Backfill a structured record for legacy repair threads.
                    $record->discussion_id = $discussion->id;
                    $record->user_id = $discussion->user_id;
                    $record->category = 'other';
                    $record->urgency = 'normal';
                }
                $record->status = $newStatus;
                if ($newStatus === RepairStatus::PROCESSING) {
                    $record->assignee_id = $actor->id;
                }
                $record->save();

                $currentIds = $discussion->tags->pluck('id')->map(fn ($id) => (int) $id)->all();
                $newIds = array_values(array_unique(array_merge(
                    array_diff($currentIds, $statusTagIds),
                    [(int) $newTag->id]
                )));
                $discussion->tags()->sync($newIds);

                $this->writeAuditLog($record, $actor, $oldStatus, $newStatus);

                // In-thread audit trail; also gives subscribers the
                // standard reply notification.
                $post = new CommentPost();
                $post->discussion_id = $discussion->id;
                $post->user_id = $actor->id;
                $post->content = '维修状态已更新为：'.RepairStatus::LABELS[$newStatus].'。';
                $post->created_at = Carbon::now();
                $post->save();

                $discussion->setLastPost($post);
                $discussion->refreshCommentCount();
                $discussion->save();

                return $record;
            });

            $this->events->dispatch(new DiscussionWasTagged($discussion, $actor, $oldTags));

            try {
                $author = $discussion->user;
                if ($author && (int) $author->id !== (int) $actor->id) {
                    $this->notifications->sync(
                        new RepairStatusChangedBlueprint($discussion, $actor, $newStatus),
                        [$author]
                    );
                }
            } catch (\Throwable $e) {
                error_log('[leungking-repair-form] repairStatusChanged notification failed: '.$e->getMessage());
            }

            return $record;
        };

        // One alert/email per user for this action even if the author is
        // also subscribed to the thread (Flarum 2.1 NotificationScope).
        $scopeClass = 'Flarum\\Notification\\NotificationScope';
        if (class_exists($scopeClass) && method_exists($scopeClass, 'run')) {
            return $scopeClass::run($run);
        }

        return $run();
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
