<?php

use Illuminate\Database\Schema\Builder;

/**
 * Create the three repair status tags if missing.
 *
 * Flarum tags conventions: primary tags have a position, secondary
 * tags have position = null; a child tag has parent_id set (child tags
 * count as secondary). There is no is_primary column in current
 * flarum/tags, but every column write below is guarded with hasColumn
 * so older/newer schemas both work. Idempotent: existing slugs are
 * left untouched. Parent is the 管家处 tag (slug from the
 * hooey-repair-form.parent_tag_slug setting, default 'property') when
 * it exists; otherwise the status tags are plain secondary tags.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('tags')) {
            return;
        }

        $connection = $schema->getConnection();

        $parentSlug = 'property';
        if ($schema->hasTable('settings')) {
            $value = $connection->table('settings')
                ->where('key', 'hooey-repair-form.parent_tag_slug')
                ->value('value');
            if (is_string($value) && trim($value) !== '') {
                $parentSlug = trim($value);
            }
        }

        $parentId = $connection->table('tags')->where('slug', $parentSlug)->value('id');

        $statusTags = [
            ['name' => '待处理', 'slug' => 'repair-pending', 'color' => '#e65100'],
            ['name' => '处理中', 'slug' => 'repair-processing', 'color' => '#1565c0'],
            ['name' => '已完成', 'slug' => 'repair-done', 'color' => '#2e7d32'],
        ];

        foreach ($statusTags as $tag) {
            if ($connection->table('tags')->where('slug', $tag['slug'])->exists()) {
                continue;
            }

            $row = [
                'name' => $tag['name'],
                'slug' => $tag['slug'],
            ];
            if ($schema->hasColumn('tags', 'description')) {
                $row['description'] = '维修状态';
            }
            if ($schema->hasColumn('tags', 'color')) {
                $row['color'] = $tag['color'];
            }
            if ($schema->hasColumn('tags', 'position')) {
                $row['position'] = null; // secondary / child tag
            }
            if ($schema->hasColumn('tags', 'parent_id')) {
                $row['parent_id'] = null; // parentless: child tags appear in sidebar under parent even when hidden
            }
            if ($schema->hasColumn('tags', 'is_primary')) {
                $row['is_primary'] = 0;
            }
            if ($schema->hasColumn('tags', 'is_restricted')) {
                $row['is_restricted'] = 0;
            }
            if ($schema->hasColumn('tags', 'is_hidden')) {
                $row['is_hidden'] = 1; // hidden from public tag list; visibility governed by parent 管家处 tag
            }
            if ($schema->hasColumn('tags', 'discussion_count')) {
                $row['discussion_count'] = 0;
            }

            $connection->table('tags')->insert($row);
        }
    },

    'down' => function (Builder $schema) {
        if (! $schema->hasTable('tags')) {
            return;
        }

        $connection = $schema->getConnection();
        $slugs = ['repair-pending', 'repair-processing', 'repair-done'];

        // Only remove status tags that no discussion uses anymore, so a
        // rollback never strips status from live repair threads.
        $query = $connection->table('tags')->whereIn('slug', $slugs);
        if ($schema->hasTable('discussion_tag')) {
            $query->whereNotExists(function ($sub) {
                $sub->selectRaw('1')->from('discussion_tag')
                    ->whereColumn('discussion_tag.tag_id', 'tags.id');
            });
        }
        $query->delete();
    },
];
