<?php

use Illuminate\Database\Schema\Builder;

/**
 * Repair status is structured data (hooey_repairs.status), not tags:
 * status tags leaked into the public tag list and the sidebar.
 * This migration intentionally creates nothing; migration 000025
 * removes status tags created by earlier versions.
 */
return [
    'up' => function (Builder $schema) {
    },
    'down' => function (Builder $schema) {
    },
];
