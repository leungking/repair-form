<?php

namespace Hooey\RepairForm\Api\Controllers;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\RepairForm\RepairConfig;
use Hooey\RepairForm\RepairService;
use Hooey\RepairForm\RepairStatus;
use Hooey\Residences\Residence;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/hooey/repairs — server-side repair creation.
 *
 * Replaces the old frontend flow that posted straight to
 * /api/discussions with hardcoded tag IDs and the exact room number in
 * the body. All fields are validated here; residence ownership and the
 * verified-resident requirement are enforced here, not in JS.
 */
class CreateRepairController implements RequestHandlerInterface
{
    public function __construct(
        protected RepairConfig $config,
        protected RepairService $service
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if (! RepairConfig::isActiveUser($actor)) {
            throw new PermissionDeniedException();
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $title = trim((string) ($body['title'] ?? ''));
        $content = trim((string) ($body['body'] ?? $body['content'] ?? ''));
        $category = (string) ($body['category'] ?? 'other');
        $urgency = (string) ($body['urgency'] ?? 'normal');
        $contact = trim((string) ($body['contact'] ?? ''));
        $appointmentRaw = trim((string) ($body['appointment_at'] ?? ''));
        $residenceId = isset($body['residence_id']) && $body['residence_id'] !== '' && $body['residence_id'] !== null
            ? (int) $body['residence_id'] : null;
        $includeHouse = ! isset($body['include_house']) || filter_var($body['include_house'], FILTER_VALIDATE_BOOLEAN);

        $errors = [];
        if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
            $errors[] = '标题需为 2–120 个字符。';
        }
        if (mb_strlen($content) < 2 || mb_strlen($content) > 5000) {
            $errors[] = '维修内容需为 2–5000 个字符。';
        }
        if (! isset(RepairStatus::CATEGORIES[$category])) {
            $errors[] = '维修类别无效。';
        }
        if (! isset(RepairStatus::URGENCIES[$urgency])) {
            $errors[] = '紧急程度无效。';
        }
        if (mb_strlen($contact) > 100) {
            $errors[] = '联系方式过长（最多 100 个字符）。';
        }

        $appointmentAt = null;
        if ($appointmentRaw !== '') {
            try {
                $appointmentAt = Carbon::parse($appointmentRaw);
                if ($appointmentAt->lt(Carbon::now()->subDay()) || $appointmentAt->gt(Carbon::now()->addYear())) {
                    $errors[] = '预约时间需在未来一年内。';
                    $appointmentAt = null;
                }
            } catch (\Throwable $e) {
                $errors[] = '预约时间格式无效。';
            }
        }

        if ($errors) {
            return new JsonResponse(['errors' => array_map(fn ($d) => ['detail' => $d], $errors)], 422);
        }

        // Residence ownership: a chosen house must be one of the actor's
        // active memberships, regardless of the verified setting.
        $residence = null;
        if ($residenceId !== null) {
            if (! $this->service->activeMembership($actor, $residenceId)) {
                return new JsonResponse(['errors' => [['detail' => '所选房屋不在你的认证房屋内。']]], 422);
            }
            $residence = Residence::query()->find($residenceId);
            if (! $residence) {
                return new JsonResponse(['errors' => [['detail' => '所选房屋不存在。']]], 422);
            }
        }

        if ($this->config->requireVerified() && ! $actor->isAdmin() && ! $this->service->isVerifiedResident($actor)) {
            return new JsonResponse(['errors' => [[
                'detail' => '维修申报需先完成房屋认证。如为租户或代报，请联系物业或业委会。',
            ]]], 403);
        }

        // Rate limit: 5 repairs/hour per resident (30 for admins
        // reporting on others' behalf), counted from the structured
        // table. A per-user named lock held for the rest of the
        // request serializes concurrent submissions so the count
        // cannot be raced past the limit.
        $limit = $actor->isAdmin() ? 30 : 5;
        if (! $this->acquireCreateLock((int) $actor->id)
            || $this->service->recentCreateCount($actor) >= $limit) {
            return new JsonResponse(['errors' => [[
                'detail' => '提交太频繁，请稍后再试（每小时最多 '.$limit.' 单）。',
            ]]], 429);
        }

        if (! $this->config->parentTag()) {
            return new JsonResponse(['errors' => [[
                'detail' => '维修板块尚未配置完成，请联系管理员（自检：/api/hooey/admin/repairs/self-check）。',
            ]]], 503);
        }

        try {
            $result = $this->service->create($actor, [
                'title' => $title,
                'body' => $content,
                'category' => $category,
                'urgency' => $urgency,
                'contact' => $contact !== '' ? $contact : null,
                'appointment_at' => $appointmentAt ? $appointmentAt->toDateTimeString() : null,
                'residence_id' => $residenceId,
                'include_house' => $includeHouse,
            ], $residence);
        } catch (\Throwable $e) {
            error_log('[leungking-repair-form] create failed: '.$e->getMessage());

            return new JsonResponse(['errors' => [['detail' => '提交失败，请稍后重试。']]], 500);
        }

        $discussion = $result['discussion'];
        $repair = $result['repair'];

        return new JsonResponse(['data' => [
            'id' => (int) $discussion->id,
            'discussion_id' => (int) $discussion->id,
            'repair_id' => (int) $repair->id,
            'title' => $discussion->title,
            'status' => $repair->status,
            'status_label' => RepairStatus::LABELS[$repair->status],
        ]], 201);
    }

    /**
     * MySQL/MariaDB named lock per user, held until the request's
     * DB connection closes (same pattern as the election household
     * lock). Non-MySQL drivers rely on the count check alone.
     */
    private function acquireCreateLock(int $userId): bool
    {
        try {
            $connection = (new \Hooey\RepairForm\Repair())->getConnection();

            if ($connection->getDriverName() !== 'mysql') {
                return true;
            }

            $row = $connection->selectOne(
                'SELECT GET_LOCK(?, 2) AS locked',
                ['hooey-repair-create-'.$userId]
            );

            return $row && (int) $row->locked === 1;
        } catch (\Throwable $e) {
            return false; // fail closed
        }
    }
}
