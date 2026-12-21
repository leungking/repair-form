<?php

use Illuminate\Database\Schema\Builder;

/**
 * Remove legacy repair status tags entirely so they cannot appear in
 * the tag list or sidebar for anyone (including admin). Status lives
 * in hooey_repairs.status; discussion_tag rows for these slugs are
 * removed first.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('tags')) {
            return;
        }
        $connection = $schema->getConnection();
        $ids = $connection->table('tags')
            ->whereIn('slug', ['repair-pending', 'repair-processing', 'repair-done'])
            ->pluck('id')->all();
        if ($ids) {
            if ($schema->hasTable('discussion_tag')) {
                $connection->table('discussion_tag')->whereIn('tag_id', $ids)->delete();
            }
            $connection->table('tags')->whereIn('id', $ids)->delete();
        }
    },
    'down' => function (Builder $schema) {
        // Intentionally not recreating status tags.
    },
];
