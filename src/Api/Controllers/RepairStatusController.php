<?php

namespace Hooey\RepairForm\Api\Controllers;

use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\RepairForm\Repair;
use Hooey\RepairForm\RepairConfig;
use Hooey\RepairForm\RepairService;
use Hooey\RepairForm\RepairStatus;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/hooey/repairs/{id}/status — handler/admin only.
 *
 * Accepts {status: 'processing'|'done'} (legacy {status_tag_id} still
 * mapped through the resolved config). Valid transitions only:
 * pending -> processing -> done, done -> processing (reopen). Updates
 * the structured record, syncs the status tag, writes an audit log row,
 * adds an in-thread reply post and notifies the author.
 */
class RepairStatusController implements RequestHandlerInterface
{
    public function __construct(
        protected RepairConfig $config,
        protected RepairService $service
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if (! $this->config->isHandler($actor)) {
            throw new PermissionDeniedException();
        }

        $id = (int) Arr::get($request->getAttribute('routeParameters'), 'id');
        $discussion = Discussion::query()->whereVisibleTo($actor)->find($id);
        if (! $discussion) {
            return new JsonResponse(['errors' => [['detail' => '维修帖不存在或不可见。']]], 404);
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $newStatus = isset($body['status']) ? (string) $body['status'] : null;
        if ($newStatus === null && isset($body['status_tag_id'])) {
            foreach ($this->config->statusTagIds() as $status => $tagId) {
                if ($tagId !== null && $tagId === (int) $body['status_tag_id']) {
                    $newStatus = $status;
                    break;
                }
            }
        }
        if (! RepairStatus::isStatus($newStatus)) {
            return new JsonResponse(['errors' => [['detail' => '状态无效。']]], 422);
        }

        $repair = Repair::tableExists()
            ? Repair::query()->where('discussion_id', $discussion->id)->first()
            : null;

        $parentTag = $this->config->parentTag();
        $tagIds = $discussion->tags->pluck('id')->map(fn ($v) => (int) $v)->all();
        $isRepair = $repair !== null || ($parentTag && in_array((int) $parentTag->id, $tagIds, true));
        if (! $isRepair) {
            return new JsonResponse(['errors' => [['detail' => '该帖不是维修帖。']]], 422);
        }

        $current = $repair ? $repair->status : $this->service->statusFromTags($discussion);

        // Same status: idempotent success, no post/notification.
        // The service re-checks under a row lock, so a concurrent
        // change between here and there is still handled safely.
        if ($current !== $newStatus && ! RepairStatus::canTransition($current, $newStatus)) {
            $fromLabel = $current ? RepairStatus::LABELS[$current] : '未知';
            return new JsonResponse(['errors' => [[
                'detail' => "不能从「{$fromLabel}」直接改为「".RepairStatus::LABELS[$newStatus].'」。',
            ]]], 422);
        }

        try {
            $result = $this->service->changeStatus($actor, $discussion, $repair, $newStatus);
            $record = $result['record'];
        } catch (\DomainException $e) {
            return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], 422);
        } catch (\OverflowException $e) {
            return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], 429);
        } catch (\Throwable $e) {
            error_log('[leungking-repair-form] status change failed: '.$e->getMessage());

            return new JsonResponse(['errors' => [['detail' => '改状态失败，请稍后重试。']]], 500);
        }

        return new JsonResponse(['data' => [
            'id' => (int) $discussion->id,
            'status' => $record->status,
            'status_label' => RepairStatus::LABELS[$record->status],
            'status_tag_id' => $this->config->statusTagIds()[$record->status] ?? null,
            'assignee_id' => $record->assignee_id ? (int) $record->assignee_id : null,
            'changed' => $result['changed'],
        ]]);
    }
}
