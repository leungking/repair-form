<?php

namespace Hooey\RepairForm;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;

/**
 * Resolves every site-specific ID from settings / stable identifiers.
 *
 * Nothing here hardcodes a numeric tag or group ID: the parent tag and
 * the three status tags resolve by slug, the handler group by name
 * (物业服务) unless an explicit group ID setting overrides it. This is
 * the fix for the old-site ID drift (parent 6 = 茶话轩, status 10-12 and
 * handler group 11 nonexistent on the current forum).
 */
class RepairConfig
{
    public const SETTING_PARENT_SLUG = 'hooey-repair-form.parent_tag_slug';
    public const SETTING_HANDLER_GROUP_NAME = 'hooey-repair-form.handler_group_name';
    public const SETTING_HANDLER_GROUP_ID = 'hooey-repair-form.handler_group_id';
    public const SETTING_REQUIRE_VERIFIED = 'hooey-repair-form.require_verified';

    /** @var array<string, string> status => setting key for its tag slug */
    public const SETTING_STATUS_SLUGS = [
        RepairStatus::PENDING => 'hooey-repair-form.status_pending_slug',
        RepairStatus::PROCESSING => 'hooey-repair-form.status_processing_slug',
        RepairStatus::DONE => 'hooey-repair-form.status_done_slug',
    ];

    public const DEFAULT_PARENT_SLUG = 'property';
    public const DEFAULT_HANDLER_GROUP_NAME = '物业服务';

    /** @var array<string, mixed>|null per-request cache for forum serialization */
    private static ?array $forumCache = null;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function parentSlug(): string
    {
        $slug = trim((string) $this->settings->get(self::SETTING_PARENT_SLUG, self::DEFAULT_PARENT_SLUG));

        return $slug !== '' ? $slug : self::DEFAULT_PARENT_SLUG;
    }

    public function statusSlug(string $status): string
    {
        $key = self::SETTING_STATUS_SLUGS[$status] ?? null;
        $default = RepairStatus::DEFAULT_SLUGS[$status] ?? '';
        $slug = $key ? trim((string) $this->settings->get($key, $default)) : '';

        return $slug !== '' ? $slug : $default;
    }

    public function handlerGroupName(): string
    {
        $name = trim((string) $this->settings->get(self::SETTING_HANDLER_GROUP_NAME, self::DEFAULT_HANDLER_GROUP_NAME));

        return $name !== '' ? $name : self::DEFAULT_HANDLER_GROUP_NAME;
    }

    /**
     * Default 1 (require a verified residence): handover repairs should
     * come from owners / certified residents. Admins can relax it in the
     * extension settings if tenants without certification must report.
     */
    public function requireVerified(): bool
    {
        $value = $this->settings->get(self::SETTING_REQUIRE_VERIFIED, '1');

        return ! in_array($value, ['0', 0, false, 'false', ''], true);
    }

    public function parentTag(): ?Tag
    {
        return $this->tagBySlug($this->parentSlug());
    }

    /** @return array<string, Tag|null> status => tag */
    public function statusTags(): array
    {
        $tags = [];
        foreach (array_keys(RepairStatus::LABELS) as $status) {
            $tags[$status] = $this->tagBySlug($this->statusSlug($status));
        }

        return $tags;
    }

    /** @return array<string, int|null> status => tag id */
    public function statusTagIds(): array
    {
        $ids = [];
        foreach ($this->statusTags() as $status => $tag) {
            $ids[$status] = $tag ? (int) $tag->id : null;
        }

        return $ids;
    }

    public function handlerGroup(): ?Group
    {
        try {
            $id = (int) $this->settings->get(self::SETTING_HANDLER_GROUP_ID, 0);
            if ($id > 0) {
                $group = Group::query()->find($id);
                if ($group) {
                    return $group;
                }
            }

            $name = $this->handlerGroupName();

            return Group::query()
                ->where('name_singular', $name)
                ->orWhere('name_plural', $name)
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function isHandler(User $actor): bool
    {
        if ($actor->isGuest()) {
            return false;
        }
        if ($actor->isAdmin()) {
            return true;
        }

        $group = $this->handlerGroup();
        if (! $group) {
            return false;
        }

        $groupIds = $actor->groups ? $actor->groups->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

        return in_array((int) $group->id, $groupIds, true);
    }

    /** @return User[] handler-group members (admins are not auto-included) */
    public function handlerUsers(): array
    {
        $group = $this->handlerGroup();
        if (! $group) {
            return [];
        }

        try {
            return User::query()
                ->whereHas('groups', function ($q) use ($group) {
                    $q->where('groups.id', $group->id);
                })
                ->get()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function tagBySlug(string $slug): ?Tag
    {
        try {
            return Tag::query()->where('slug', $slug)->first();
        } catch (\Throwable $e) {
            // Tags extension disabled / table missing: callers treat a
            // null tag as a configuration error, never a fatal.
            return null;
        }
    }

    /**
     * Resolved config serialized to the forum frontend so JS never
     * hardcodes IDs either. Cached per request; every lookup is guarded
     * so forum payloads cannot fail because of this extension.
     *
     * @return array<string, mixed>
     */
    public static function forumConfig(): array
    {
        if (self::$forumCache !== null) {
            return self::$forumCache;
        }

        $fallback = [
            'parent_tag_id' => null,
            'parent_tag_slug' => self::DEFAULT_PARENT_SLUG,
            'status_tag_ids' => [RepairStatus::PENDING => null, RepairStatus::PROCESSING => null, RepairStatus::DONE => null],
            'status_tag_slugs' => RepairStatus::DEFAULT_SLUGS,
            'handler_group_id' => null,
            'handler_group_name' => self::DEFAULT_HANDLER_GROUP_NAME,
            'require_verified' => true,
        ];

        try {
            $config = new static(resolve(SettingsRepositoryInterface::class));
            $parent = $config->parentTag();
            $group = $config->handlerGroup();

            $slugs = [];
            foreach (array_keys(RepairStatus::LABELS) as $status) {
                $slugs[$status] = $config->statusSlug($status);
            }

            self::$forumCache = [
                'parent_tag_id' => $parent ? (int) $parent->id : null,
                'parent_tag_slug' => $config->parentSlug(),
                'status_tag_ids' => $config->statusTagIds(),
                'status_tag_slugs' => $slugs,
                'handler_group_id' => $group ? (int) $group->id : null,
                'handler_group_name' => $config->handlerGroupName(),
                'require_verified' => $config->requireVerified(),
            ];
        } catch (\Throwable $e) {
            self::$forumCache = $fallback;
        }

        return self::$forumCache;
    }

    public static function forumValue(string $key): mixed
    {
        return self::forumConfig()[$key] ?? null;
    }
}
