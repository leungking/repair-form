<?php

/**
 * Plain-PHP logic test (no Flarum install needed):
 *   php tests/RepairStatusTest.php
 * Exits non-zero on the first failed assertion.
 */

require __DIR__.'/../src/RepairStatus.php';

use Hooey\RepairForm\RepairStatus;

$failures = 0;
$check = function (bool $cond, string $label) use (&$failures) {
    if (! $cond) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

// Any switch between 已受理/处理中/已完成 is allowed for handlers.
$check(RepairStatus::canTransition('pending', 'processing'), 'pending -> processing');
$check(RepairStatus::canTransition('processing', 'done'), 'processing -> done');
$check(RepairStatus::canTransition('done', 'processing'), 'done -> processing (reopen)');
$check(RepairStatus::canTransition('pending', 'done'), 'pending -> done (small job)');
$check(RepairStatus::canTransition('processing', 'pending'), 'processing -> pending (back to accepted)');
$check(RepairStatus::canTransition('done', 'pending'), 'done -> pending (reopen)');

// Same-state and junk are rejected.
$check(RepairStatus::LABELS['pending'] === '已受理', 'pending label is 已受理');
$check(! RepairStatus::canTransition('pending', 'pending'), 'pending -/-> pending (same)');
$check(! RepairStatus::canTransition('done', 'done'), 'done -/-> done (same)');
$check(! RepairStatus::canTransition('pending', 'bogus'), 'unknown target rejected');
$check(! RepairStatus::canTransition('pending', ''), 'empty target rejected');

// Legacy threads without a status may be set to any status.
$check(RepairStatus::canTransition(null, 'processing'), 'null -> processing (legacy)');
$check(RepairStatus::canTransition(null, 'done'), 'null -> done (legacy)');
$check(RepairStatus::canTransition(null, 'pending'), 'null -> pending (legacy)');

// nextStatuses mirrors the transition table.
$check(RepairStatus::nextStatuses('pending') === ['processing', 'done'], 'next(pending)');
$check(RepairStatus::nextStatuses('processing') === ['pending', 'done'], 'next(processing)');
$check(RepairStatus::nextStatuses('done') === ['pending', 'processing'], 'next(done)');
$check(RepairStatus::nextStatuses(null) === ['pending', 'processing', 'done'], 'next(null)');

// Defaults stay in sync: every status has a slug and a label.
foreach (array_keys(RepairStatus::LABELS) as $status) {
    $check(isset(RepairStatus::DEFAULT_SLUGS[$status]), "slug for {$status}");
    $check(RepairStatus::isStatus($status), "isStatus {$status}");
}
$check(! RepairStatus::isStatus(null), 'isStatus null');
$check(! RepairStatus::isStatus('repair-pending'), 'slug is not a status key');

if ($failures > 0) {
    fwrite(STDERR, "{$failures} assertion(s) failed.\n");
    exit(1);
}

echo "RepairStatusTest: all assertions passed.\n";
