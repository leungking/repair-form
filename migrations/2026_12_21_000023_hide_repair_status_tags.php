<?php

use Illuminate\Database\Schema\Builder;

/**
 * Repair status tags must not appear in the public tag list.
 * Fresh installs get is_hidden=1 from the create migration; this
 * fixes installs that ran the earlier version. is_restricted stays 0
 * so repair discussion visibility is governed by the parent 管家处
 * tag alone.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('tags') || ! $schema->hasColumn('tags', 'is_hidden')) {
            return;
        }
        $schema->getConnection()->table('tags')
            ->whereIn('slug', ['repair-pending', 'repair-processing', 'repair-done'])
            ->update(['is_hidden' => 1]);
    },
    'down' => function (Builder $schema) {
        // Intentionally not un-hiding: status tags should stay hidden.
    },
];
