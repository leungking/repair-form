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
 * GET /api/hooey/repairs — repair list with permission scoping:
 * handler group （物业服务） and admins see ALL repair threads; any other
 * logged-in user sees only their OWN; guests are rejected.
 *
 * The query always goes through Discussion::whereVisibleTo($actor)
 * (Flarum's model-visibility scope, incl. tag restrictions) and is
 * intersected with repair discussions: those with a hooey_repairs
 * record, or legacy threads carrying the parent tag. Contact /
 * appointment / exact room number are included only because every row
 * returned is either the actor's own or the actor is a handler.
 */
class RepairsController implements RequestHandlerInterface
{
    public function __construct(protected RepairConfig $config)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if ($actor->isGuest()) {
            throw new PermissionDeniedException();
        }

        $query = $request->getQueryParams();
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

        $privileged = $this->config->isHandler($actor);
        $parentTag = $this->config->parentTag();
        $statusTagIds = $this->config->statusTagIds();
        $hasRepairTable = Repair::tableExists();

        $builder = Discussion::query()->whereVisibleTo($actor);
        $builder->where(function ($w) use ($parentTag, $hasRepairTable) {
            $matched = false;
            if ($hasRepairTable) {
                $w->whereExists(function ($sub) {
                    $sub->selectRaw('1')->from('hooey_repairs')
                        ->whereColumn('hooey_repairs.discussion_id', 'discussions.id');
                });
                $matched = true;
            }
            if ($parentTag) {
                $method = $matched ? 'orWhereHas' : 'whereHas';
                $w->{$method}('tags', function ($t) use ($parentTag) {
                    $t->where('tags.id', $parentTag->id);
                });
            }
            if (! $matched && ! $parentTag) {
                $w->whereRaw('1 = 0');
            }
        });

        if (! $privileged) {
            $builder->where('discussions.user_id', $actor->id);
        }

        if (isset($query['discussion_id']) && is_numeric($query['discussion_id'])) {
            $builder->where('discussions.id', (int) $query['discussion_id']);
        }

        if ($statusFilter !== null) {
            $tagId = $statusTagIds[$statusFilter] ?? null;
            $builder->where(function ($w) use ($statusFilter, $tagId, $hasRepairTable) {
                $matched = false;
                if ($hasRepairTable) {
                    $w->whereExists(function ($sub) use ($statusFilter) {
                        $sub->selectRaw('1')->from('hooey_repairs')
                            ->whereColumn('hooey_repairs.discussion_id', 'discussions.id')
                            ->where('hooey_repairs.status', $statusFilter);
                    });
                    $matched = true;
                }
                if ($tagId !== null) {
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

            $data[] = [
                'id' => (int) $d->id,
                'title' => $d->title,
                'user_id' => (int) $d->user_id,
                'username' => $d->user ? $d->user->username : null,
                'status' => $status,
                'status_label' => $status ? RepairStatus::LABELS[$status] : null,
                'status_tag_id' => $status ? ($statusTagIds[$status] ?? null) : null,
                'category' => $d->repair_category ?? null,
                'category_label' => isset($d->repair_category) ? (RepairStatus::CATEGORIES[$d->repair_category] ?? $d->repair_category) : null,
                'urgency' => $d->repair_urgency ?? null,
                'urgency_label' => isset($d->repair_urgency) ? (RepairStatus::URGENCIES[$d->repair_urgency] ?? $d->repair_urgency) : null,
                'contact' => $d->repair_contact ?? null,
                'appointment_at' => $d->repair_appointment_at ?? null,
                'assignee_id' => isset($d->repair_assignee_id) ? (int) $d->repair_assignee_id : null,
                'residence' => isset($d->repair_residence_id) && $d->repair_residence_id ? [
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
                'scope' => $privileged ? 'all' : 'own',
                'status_options' => $statusOptions,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
            ],
        ]);
    }
}
