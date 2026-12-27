<?php

use Flarum\Extend;
use Hooey\RepairForm\Api\Controllers\AdminRepairSelfCheckController;
use Hooey\RepairForm\Api\Controllers\CreateRepairController;
use Hooey\RepairForm\Api\Controllers\RepairStatusController;
use Hooey\RepairForm\Api\Controllers\RepairsController;
use Hooey\RepairForm\Notification\RepairCreatedBlueprint;
use Hooey\RepairForm\Notification\RepairStatusChangedBlueprint;
use Hooey\RepairForm\RepairConfig;
use Hooey\RepairForm\RepairStatus;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->route('/repair', 'hooey.repair')
        ->route('/repairs', 'hooey.repairs'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    (new Extend\Routes('api'))
        ->get('/hooey/repairs', 'hooey.repairs', RepairsController::class)
        ->post('/hooey/repairs', 'hooey.repairs.store', CreateRepairController::class)
        ->post('/hooey/repairs/{id}/status', 'hooey.repairs.status', RepairStatusController::class)
        ->get('/hooey/admin/repairs/self-check', 'hooey.admin.repairs.self-check', AdminRepairSelfCheckController::class),

    // No numeric tag/group IDs anywhere: slugs + group name resolve at
    // runtime, defaults below, all overridable in extension settings.
    // require_verified defaults to 1: handover repairs come from
    // certified residents; relax it if uncertified tenants must report.
    (new Extend\Settings())
        ->default(RepairConfig::SETTING_PARENT_SLUG, RepairConfig::DEFAULT_PARENT_SLUG)
        ->default(RepairConfig::SETTING_STATUS_SLUGS[RepairStatus::PENDING], RepairStatus::DEFAULT_SLUGS[RepairStatus::PENDING])
        ->default(RepairConfig::SETTING_STATUS_SLUGS[RepairStatus::PROCESSING], RepairStatus::DEFAULT_SLUGS[RepairStatus::PROCESSING])
        ->default(RepairConfig::SETTING_STATUS_SLUGS[RepairStatus::DONE], RepairStatus::DEFAULT_SLUGS[RepairStatus::DONE])
        ->default(RepairConfig::SETTING_HANDLER_GROUP_NAME, RepairConfig::DEFAULT_HANDLER_GROUP_NAME)
        ->default(RepairConfig::SETTING_HANDLER_GROUP_ID, '')
        ->default(RepairConfig::SETTING_REQUIRE_VERIFIED, '1')
        ->default(RepairConfig::SETTING_PUBLIC_PROGRESS, '1')
        ->default(RepairConfig::SETTING_PUBLIC_GUEST, '0')
        // Resolved config for JS (IDs found by slug/name, cached per
        // request, guarded so forum payloads never fail on this).
        ->serializeToForum('hooeyRepairParentTagId', RepairConfig::SETTING_PARENT_SLUG, fn () => RepairConfig::forumValue('parent_tag_id'))
        ->serializeToForum('hooeyRepairParentTagSlug', RepairConfig::SETTING_PARENT_SLUG, fn () => RepairConfig::forumValue('parent_tag_slug'))
        ->serializeToForum('hooeyRepairStatusTagIds', RepairConfig::SETTING_STATUS_SLUGS[RepairStatus::PENDING], fn () => RepairConfig::forumValue('status_tag_ids'))
        ->serializeToForum('hooeyRepairStatusTagSlugs', RepairConfig::SETTING_STATUS_SLUGS[RepairStatus::PENDING], fn () => RepairConfig::forumValue('status_tag_slugs'))
        ->serializeToForum('hooeyRepairHandlerGroupId', RepairConfig::SETTING_HANDLER_GROUP_NAME, fn () => RepairConfig::forumValue('handler_group_id'))
        ->serializeToForum('hooeyRepairHandlerGroupName', RepairConfig::SETTING_HANDLER_GROUP_NAME, fn () => RepairConfig::forumValue('handler_group_name'))
        ->serializeToForum('hooeyRepairRequireVerified', RepairConfig::SETTING_REQUIRE_VERIFIED, fn () => RepairConfig::forumValue('require_verified'))
        ->serializeToForum('hooeyRepairPublicProgress', RepairConfig::SETTING_PUBLIC_PROGRESS, fn () => RepairConfig::forumValue('public_progress'))
        ->serializeToForum('hooeyRepairPublicGuest', RepairConfig::SETTING_PUBLIC_GUEST, fn () => RepairConfig::forumValue('public_guest')),

    (new Extend\Notification())
        ->type(RepairCreatedBlueprint::class, ['alert', 'email'])
        ->type(RepairStatusChangedBlueprint::class, ['alert', 'email']),

    (new Extend\View())
        ->namespace('leungking-repair-form', __DIR__.'/views'),

    (new Extend\Locales(__DIR__.'/locale')),

    // Migrations in migrations/ are picked up automatically by
    // Flarum 2.x; no extender exists for them.
];
