<?php

use Illuminate\Database\Schema\Builder;

/**
 * Repair status tags must not appear in sidebar/tag navigation for
 * anyone. Hidden child tags still render in the sidebar under their
 * parent, so status tags are parentless hidden secondary tags.
 * Visibility of repair discussions stays governed by the 管家处 tag
 * (is_restricted remains 0 on status tags).
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('tags')) {
            return;
        }
        $update = [];
        if ($schema->hasColumn('tags', 'parent_id')) {
            $update['parent_id'] = null;
        }
        if ($schema->hasColumn('tags', 'is_hidden')) {
            $update['is_hidden'] = 1;
        }
        if ($update) {
            $schema->getConnection()->table('tags')
                ->whereIn('slug', ['repair-pending', 'repair-processing', 'repair-done'])
                ->update($update);
        }
    },
    'down' => function (Builder $schema) {
        // Intentionally not restoring parent/hidden state.
    },
];
