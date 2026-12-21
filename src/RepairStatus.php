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
        self::PENDING => '待处理',
        self::PROCESSING => '处理中',
        self::DONE => '已完成',
    ];

    /**
     * Allowed transitions: pending -> processing -> done, plus reopen
     * done -> processing. Skipping (pending -> done) and going backwards
     * to pending are rejected so the audit trail stays meaningful.
     *
     * @var array<string, string[]>
     */
    public const TRANSITIONS = [
        self::PENDING => [self::PROCESSING],
        self::PROCESSING => [self::DONE],
        self::DONE => [self::PROCESSING],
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

        // Legacy discussions may have no status tag/record yet; the first
        // handler action may only move them into processing.
        if ($from === null || ! self::isStatus($from)) {
            return $to === self::PROCESSING;
        }

        return in_array($to, self::TRANSITIONS[$from], true);
    }

    /** @return string[] */
    public static function nextStatuses(?string $from): array
    {
        if ($from === null || ! self::isStatus($from)) {
            return [self::PROCESSING];
        }

        return self::TRANSITIONS[$from];
    }
}
