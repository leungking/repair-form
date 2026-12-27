<?php

namespace Hooey\RepairForm\Api\Controllers;

use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\RepairForm\Repair;
use Hooey\RepairForm\RepairConfig;
use Hooey\RepairForm\RepairStatus;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /api/hooey/repairs — repair list / public progress.
 *
 * Scopes:
 *  - handler group / admins ("all"): every repair incl. legacy
 *    parent-tag threads, with contact / appointment / exact room.
 *  - public progress on ("public", default): any signed-in neighbour
 *    sees every structured repair's title, category, urgency, status
 *    （已受理/处理中/已完成） and status timeline. Guests too when the
 *    public_guest setting is on; a guest who can view one repair
 *    thread may always fetch that single thread's status (it is
 *    already in the thread's reply posts) via ?discussion_id=.
 *  - public progress off ("own"): non-handlers see only their own.
 *
 * Privacy: contact, appointment, residence (incl. room number),
 * author id/name and assignee are included ONLY on rows the actor
 * authored or when the actor is a handler; other rows carry those
 * keys as null. The query always goes through
 * Discussion::whereVisibleTo($actor), so tag restrictions still
 * govern which threads exist for the actor at all. Public scope
 * requires a hooey_repairs record, so ordinary posts in the
 * property board never appear as repair tickets.
 */
class RepairsController implements RequestHandlerInterface
{
    public function __construct(protected RepairConfig $config)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $query = $request->getQueryParams();

        $privileged = $this->config->isHandler($actor);
        $publicProgress = $this->config->publicProgress();
        $singleId = isset($query['discussion_id']) && is_numeric($query['discussion_id'])
            ? (int) $query['discussion_id'] : null;
        $canPublicList = $publicProgress
            && (RepairConfig::isActiveUser($actor) || $this->config->publicGuest());
        $canPublicSingle = $publicProgress && $singleId !== null;

        if ($actor->isGuest() && ! $canPublicList && ! $canPublicSingle) {
            throw new PermissionDeniedException();
        }

        foreach (['page', 'per_page'] as $param) {
            if (isset($query[$param]) && ! is_numeric($query[$param])) {
                return new JsonResponse(['errors' => [['detail' => '分页参数无效。']]], 422);
            }
        }
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 50)));
        $q = trim((string) ($query['q'] ?? ''));

        $statusFilter = null;
        $rawStatus = $query['status'] ?? null;
        if ($rawStatus !== null && $rawStatus !== '' && $rawStatus !== '0') {
            if (RepairStatus::isStatus((string) $rawStatus)) {
                $statusFilter = (string) $rawStatus;
            } elseif (is_numeric($rawStatus)) {
                foreach ($this->config->statusTagIds() as $status => $id) {
                    if ($id !== null && $id === (int) $rawStatus) {
                        $statusFilter = $status;
                        break;
                    }
                }
                if ($statusFilter === null) {
                    return new JsonResponse(['errors' => [['detail' => '状态筛选无效。']]], 422);
                }
            } else {
                return new JsonResponse(['errors' => [['detail' => '状态筛选无效。']]], 422);
            }
        }

        $scope = $privileged ? 'all' : (($canPublicList || $canPublicSingle) ? 'public' : 'own');
        $parentTag = $this->config->parentTag();
        $statusTagIds = $this->config->statusTagIds();
        $hasRepairTable = Repair::tableExists();

        $builder = Discussion::query()->whereVisibleTo($actor);
        $builder->where(function ($w) use ($parentTag, $hasRepairTable, $scope) {
            $matched = false;
            if ($hasRepairTable) {
                $w->whereExists(function ($sub) {
                    $sub->selectRaw('1')->from('hooey_repairs')
                        ->whereColumn('hooey_repairs.discussion_id', 'discussions.id');
                });
                $matched = true;
            }
            // Legacy parent-tag threads only for handler/own triage;
            // the public progress list is structured repairs only.
            if ($parentTag && $scope !== 'public') {
                $method = $matched ? 'orWhereHas' : 'whereHas';
                $w->{$method}('tags', function ($t) use ($parentTag) {
                    $t->where('tags.id', $parentTag->id);
                });
                $matched = true;
            }
            if (! $matched) {
                $w->whereRaw('1 = 0');
            }
        });

        if ($scope === 'own') {
            $builder->where('discussions.user_id', $actor->id);
        }

        // Status counts for the progress header, before filters.
        $counts = [RepairStatus::PENDING => 0, RepairStatus::PROCESSING => 0, RepairStatus::DONE => 0];
        if ($hasRepairTable) {
            try {
                $countRows = (clone $builder)
                    ->join('hooey_repairs', 'hooey_repairs.discussion_id', '=', 'discussions.id')
                    ->selectRaw('hooey_repairs.status as s, COUNT(*) as c')
                    ->groupBy('hooey_repairs.status')
                    ->get();
                foreach ($countRows as $row) {
                    if (isset($counts[$row->s])) {
                        $counts[$row->s] = (int) $row->c;
                    }
                }
            } catch (\Throwable $e) {
                // Counts are decorative; the list itself must not fail.
            }
        }

        if ($singleId !== null) {
            $builder->where('discussions.id', $singleId);
        }

        if ($statusFilter !== null) {
            $tagId = $statusTagIds[$statusFilter] ?? null;
            $builder->where(function ($w) use ($statusFilter, $tagId, $hasRepairTable, $scope) {
                $matched = false;
                if ($hasRepairTable) {
                    $w->whereExists(function ($sub) use ($statusFilter) {
                        $sub->selectRaw('1')->from('hooey_repairs')
                            ->whereColumn('hooey_repairs.discussion_id', 'discussions.id')
                            ->where('hooey_repairs.status', $statusFilter);
                    });
                    $matched = true;
                }
                if ($tagId !== null && $scope !== 'public') {
                    $method = $matched ? 'orWhereHas' : 'whereHas';
                    $w->{$method}('tags', function ($t) use ($tagId) {
                        $t->where('tags.id', $tagId);
                    });
                }
            });
        }

        if ($q !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $builder->where('discussions.title', 'like', $like);
        }

        $total = (clone $builder)->count();

        if ($hasRepairTable) {
            $builder->leftJoin('hooey_repairs', 'hooey_repairs.discussion_id', '=', 'discussions.id')
                ->leftJoin('hooey_residences', 'hooey_residences.id', '=', 'hooey_repairs.residence_id')
                ->select([
                    'discussions.*',
                    'hooey_repairs.id as repair_id',
                    'hooey_repairs.category as repair_category',
                    'hooey_repairs.urgency as repair_urgency',
                    'hooey_repairs.contact as repair_contact',
                    'hooey_repairs.appointment_at as repair_appointment_at',
                    'hooey_repairs.status as repair_status',
                    'hooey_repairs.assignee_id as repair_assignee_id',
                    'hooey_repairs.residence_id as repair_residence_id',
                    'hooey_repairs.created_at as repair_created_at',
                    'hooey_repairs.updated_at as repair_updated_at',
                    'hooey_residences.community as residence_community',
                    'hooey_residences.building as residence_building',
                    'hooey_residences.unit as residence_unit',
                    'hooey_residences.room_no as residence_room_no',
                ]);
        }

        $rows = $builder->with(['user', 'tags'])
            ->orderBy('discussions.last_posted_at', 'desc')
            ->orderBy('discussions.created_at', 'desc')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        // Public status timeline from the audit log (times + status
        // only, never who changed it).
        $historyByDiscussion = [];
        if ($hasRepairTable && $rows->isNotEmpty()) {
            try {
                $connection = (new Repair())->getConnection();
                if ($connection->getSchemaBuilder()->hasTable('hooey_repair_status_logs')) {
                    $logs = $connection->table('hooey_repair_status_logs')
                        ->whereIn('discussion_id', $rows->pluck('id')->all())
                        ->orderBy('created_at')->orderBy('id')
                        ->get(['discussion_id', 'to_status', 'created_at']);
                    foreach ($logs as $log) {
                        if (RepairStatus::isStatus($log->to_status)) {
                            $historyByDiscussion[(int) $log->discussion_id][] = [
                                'status' => $log->to_status,
                                'status_label' => RepairStatus::LABELS[$log->to_status],
                                'at' => (string) $log->created_at,
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                $historyByDiscussion = [];
            }
        }

        $data = [];
        foreach ($rows as $d) {
            $status = $d->repair_status ?? null;
            if (! RepairStatus::isStatus($status)) {
                $status = null;
                foreach ($d->tags as $tag) {
                    foreach ($statusTagIds as $key => $id) {
                        if ($id !== null && (int) $tag->id === $id) {
                            $status = $key;
                            break 2;
                        }
                    }
                }
            }

            $isMine = ! $actor->isGuest() && (int) $d->user_id === (int) $actor->id;
            $private = $privileged || $isMine;

            $history = [];
            if (! empty($d->repair_id) && ! empty($d->repair_created_at)) {
                $history[] = [
                    'status' => RepairStatus::PENDING,
                    'status_label' => RepairStatus::LABELS[RepairStatus::PENDING],
                    'at' => (string) $d->repair_created_at,
                ];
            }
            foreach ($historyByDiscussion[(int) $d->id] ?? [] as $entry) {
                $history[] = $entry;
            }
            $statusSince = $history ? $history[count($history) - 1]['at']
                : ($d->repair_updated_at ?? null);

            $data[] = [
                'id' => (int) $d->id,
                'title' => $d->title,
                'user_id' => $private ? (int) $d->user_id : null,
                'username' => $private && $d->user ? $d->user->username : null,
                'is_mine' => $isMine,
                'can_manage' => $privileged,
                'status' => $status,
                'status_label' => $status ? RepairStatus::LABELS[$status] : null,
                'status_tag_id' => $status ? ($statusTagIds[$status] ?? null) : null,
                'status_since' => $statusSince ? (string) $statusSince : null,
                'history' => $history,
                'category' => $d->repair_category ?? null,
                'category_label' => isset($d->repair_category) ? (RepairStatus::CATEGORIES[$d->repair_category] ?? $d->repair_category) : null,
                'urgency' => $d->repair_urgency ?? null,
                'urgency_label' => isset($d->repair_urgency) ? (RepairStatus::URGENCIES[$d->repair_urgency] ?? $d->repair_urgency) : null,
                'contact' => $private ? ($d->repair_contact ?? null) : null,
                'appointment_at' => $private ? ($d->repair_appointment_at ?? null) : null,
                'assignee_id' => $private && isset($d->repair_assignee_id) ? (int) $d->repair_assignee_id : null,
                'residence' => $private && isset($d->repair_residence_id) && $d->repair_residence_id ? [
                    'id' => (int) $d->repair_residence_id,
                    'community' => $d->residence_community,
                    'building' => $d->residence_building,
                    'unit' => $d->residence_unit,
                    'room_no' => $d->residence_room_no,
                ] : null,
                'comment_count' => (int) $d->comment_count,
                'created_at' => $d->created_at ? $d->created_at->toDateTimeString() : null,
                'last_posted_at' => $d->last_posted_at ? $d->last_posted_at->toDateTimeString() : null,
            ];
        }

        $statusOptions = [];
        foreach (RepairStatus::LABELS as $status => $label) {
            $statusOptions[] = ['status' => $status, 'id' => $statusTagIds[$status] ?? null, 'name' => $label];
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'scope' => $scope,
                'public_progress' => $publicProgress,
                'public_guest' => $this->config->publicGuest(),
                'can_manage' => $privileged,
                'status_options' => $statusOptions,
                'counts_by_status' => $counts,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
            ],
        ]);
    }
}
