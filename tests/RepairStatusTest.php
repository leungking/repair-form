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

// Valid forward path + reopen.
$check(RepairStatus::canTransition('pending', 'processing'), 'pending -> processing');
$check(RepairStatus::canTransition('processing', 'done'), 'processing -> done');
$check(RepairStatus::canTransition('done', 'processing'), 'done -> processing (reopen)');

// Skipping, backwards, same-state and junk are rejected.
$check(! RepairStatus::canTransition('pending', 'done'), 'pending -/-> done (no skip)');
$check(! RepairStatus::canTransition('processing', 'pending'), 'processing -/-> pending');
$check(! RepairStatus::canTransition('done', 'pending'), 'done -/-> pending');
$check(! RepairStatus::canTransition('pending', 'pending'), 'pending -/-> pending (same)');
$check(! RepairStatus::canTransition('done', 'done'), 'done -/-> done (same)');
$check(! RepairStatus::canTransition('pending', 'bogus'), 'unknown target rejected');
$check(! RepairStatus::canTransition('pending', ''), 'empty target rejected');

// Legacy threads without a status may only enter processing.
$check(RepairStatus::canTransition(null, 'processing'), 'null -> processing (legacy)');
$check(! RepairStatus::canTransition(null, 'done'), 'null -/-> done (legacy)');
$check(! RepairStatus::canTransition(null, 'pending'), 'null -/-> pending (legacy)');

// nextStatuses mirrors the transition table.
$check(RepairStatus::nextStatuses('pending') === ['processing'], 'next(pending)');
$check(RepairStatus::nextStatuses('processing') === ['done'], 'next(processing)');
$check(RepairStatus::nextStatuses('done') === ['processing'], 'next(done)');
$check(RepairStatus::nextStatuses(null) === ['processing'], 'next(null)');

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
