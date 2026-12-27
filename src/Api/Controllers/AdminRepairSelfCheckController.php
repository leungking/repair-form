<?php

namespace Hooey\RepairForm\Api\Controllers;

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
 * GET /api/hooey/admin/repairs/self-check — admin only.
 *
 * Shows how configuration resolved on this forum (tag/group IDs found
 * by slug/name), what is missing, and repair counts by status, so ID
 * drift is visible instead of silently breaking repairs.
 */
class AdminRepairSelfCheckController implements RequestHandlerInterface
{
    public function __construct(protected RepairConfig $config)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if (! RepairConfig::isActiveUser($actor) || ! $actor->isAdmin()) {
            throw new PermissionDeniedException();
        }

        $missing = [];

        $parentTag = $this->config->parentTag();
        if (! $parentTag) {
            $missing[] = 'parent_tag:'.$this->config->parentSlug();
        }

        $statusTags = [];
        foreach ($this->config->statusTags() as $status => $tag) {
            $statusTags[$status] = [
                'slug' => $this->config->statusSlug($status),
                'id' => $tag ? (int) $tag->id : null,
                'name' => $tag ? $tag->name : null,
                'parent_id' => $tag && isset($tag->parent_id) ? ($tag->parent_id ? (int) $tag->parent_id : null) : null,
            ];
            if (! $tag) {
                // status tags are legacy/optional; structured status is source of truth
            }
        }

        $group = $this->config->handlerGroup();
        $handlerIssue = $this->config->handlerGroupIssue();
        if ($handlerIssue !== null) {
            $missing[] = $handlerIssue;
        }
        $residentGroup = $this->config->residentGroup();

        $hasRepairTable = Repair::tableExists();
        if (! $hasRepairTable) {
            $missing[] = 'table:hooey_repairs (run migrations)';
        }

        $counts = [RepairStatus::PENDING => 0, RepairStatus::PROCESSING => 0, RepairStatus::DONE => 0];
        $total = 0;
        if ($hasRepairTable) {
            try {
                $rows = Repair::query()
                    ->selectRaw('status, COUNT(*) as c')
                    ->groupBy('status')
                    ->pluck('c', 'status');
                foreach ($rows as $status => $c) {
                    if (isset($counts[$status])) {
                        $counts[$status] = (int) $c;
                    }
                    $total += (int) $c;
                }
            } catch (\Throwable $e) {
                $missing[] = 'counts_unavailable:'.$e->getMessage();
            }
        }

        $membershipStatusColumn = null;
        try {
            $schema = (new Repair())->getConnection()->getSchemaBuilder();
            $membershipStatusColumn = $schema->hasTable('hooey_residence_memberships')
                ? $schema->hasColumn('hooey_residence_memberships', 'status')
                : null;
        } catch (\Throwable $e) {
            $membershipStatusColumn = null;
        }

        return new JsonResponse(['data' => [
            'ok' => $missing === [],
            'missing' => $missing,
            'parent_tag' => [
                'slug' => $this->config->parentSlug(),
                'id' => $parentTag ? (int) $parentTag->id : null,
                'name' => $parentTag ? $parentTag->name : null,
            ],
            'status_tags' => $statusTags,
            'handler_group' => [
                'name' => $this->config->handlerGroupName(),
                'id' => $group ? (int) $group->id : null,
                'members' => $group ? count($this->config->handlerUsers()) : 0,
                'issue' => $handlerIssue,
            ],
            'resident_group' => [
                'id' => $residentGroup ? (int) $residentGroup->id : null,
                'name' => $residentGroup ? $residentGroup->name_singular : null,
            ],
            'warnings' => $handlerIssue !== null ? [$handlerIssue] : [],
            'require_verified' => $this->config->requireVerified(),
            'public_progress' => $this->config->publicProgress(),
            'public_guest' => $this->config->publicGuest(),
            'tables' => [
                'hooey_repairs' => $hasRepairTable,
                'membership_status_column' => $membershipStatusColumn,
            ],
            'counts_by_status' => $counts,
            'total_repairs' => $total,
        ]]);
    }
}
