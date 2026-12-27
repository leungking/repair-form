<?php

namespace Hooey\RepairForm;

/**
 * Pure repair-domain constants and status transitions.
 *
 * No Flarum dependencies on purpose: tests/RepairStatusTest.php can run
 * with plain `php` without a forum install.
 */
final class RepairStatus
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const DONE = 'done';

    /** @var array<string, string> status => default tag slug */
    public const DEFAULT_SLUGS = [
        self::PENDING => 'repair-pending',
        self::PROCESSING => 'repair-processing',
        self::DONE => 'repair-done',
    ];

    /** @var array<string, string> status => display label */
    public const LABELS = [
        self::PENDING => '已受理',
        self::PROCESSING => '处理中',
        self::DONE => '已完成',
    ];

    /**
     * Allowed transitions: a handler may move a repair to any other
     * status (已受理 / 处理中 / 已完成) — e.g. a small job can go
     * straight to done, and a finished job can be reopened to either
     * earlier state. Every change is audit-logged and posted in the
     * thread, so flexibility does not lose the trail. Same-state is
     * an idempotent no-op handled by the caller, not a transition.
     *
     * @var array<string, string[]>
     */
    public const TRANSITIONS = [
        self::PENDING => [self::PROCESSING, self::DONE],
        self::PROCESSING => [self::PENDING, self::DONE],
        self::DONE => [self::PENDING, self::PROCESSING],
    ];

    /** @var array<string, string> category key => label */
    public const CATEGORIES = [
        'plumbing_electric' => '水电',
        'door_window_lock' => '门窗锁具',
        'elevator' => '电梯',
        'public_facility' => '公共设施',
        'wall_floor' => '墙面地面',
        'other' => '其他',
    ];

    /** @var array<string, string> urgency key => label */
    public const URGENCIES = [
        'low' => '不紧急',
        'normal' => '一般',
        'high' => '紧急',
        'urgent' => '非常紧急',
    ];

    public static function isStatus(?string $status): bool
    {
        return $status !== null && isset(self::LABELS[$status]);
    }

    public static function canTransition(?string $from, string $to): bool
    {
        if (! self::isStatus($to)) {
            return false;
        }

        // Legacy discussions may have no status record yet; the first
        // handler action may set any status (backfills the record).
        if ($from === null || ! self::isStatus($from)) {
            return true;
        }

        return in_array($to, self::TRANSITIONS[$from], true);
    }

    /** @return string[] */
    public static function nextStatuses(?string $from): array
    {
        if ($from === null || ! self::isStatus($from)) {
            return array_keys(self::LABELS);
        }

        return self::TRANSITIONS[$from];
    }
}
