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
    public const SETTING_PUBLIC_PROGRESS = 'hooey-repair-form.public_progress';
    public const SETTING_PUBLIC_GUEST = 'hooey-repair-form.public_guest';

    /** @var array<string, string> status => setting key for its tag slug */
    public const SETTING_STATUS_SLUGS = [
        RepairStatus::PENDING => 'hooey-repair-form.status_pending_slug',
        RepairStatus::PROCESSING => 'hooey-repair-form.status_processing_slug',
        RepairStatus::DONE => 'hooey-repair-form.status_done_slug',
    ];

    public const DEFAULT_PARENT_SLUG = 'property';
    public const DEFAULT_HANDLER_GROUP_NAME = '物业服务';

    /** Admin / Guest / Member: never a handler group. */
    public const UNSAFE_HANDLER_GROUP_IDS = [1, 2, 3];

    /**
     * Active account: logged in, email confirmed, not suspended
     * (suspended_until only exists with flarum/suspend installed).
     */
    public static function isActiveUser(User $actor): bool
    {
        if ($actor->isGuest() || ! (bool) $actor->getAttribute('is_email_confirmed')) {
            return false;
        }

        $suspendedUntil = $actor->getAttribute('suspended_until');

        if ($suspendedUntil !== null && $suspendedUntil !== '') {
            $until = $suspendedUntil instanceof \DateTimeInterface
                ? $suspendedUntil->getTimestamp()
                : strtotime((string) $suspendedUntil);

            if ($until !== false && $until > time()) {
                return false;
            }
        }

        return true;
    }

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

    /**
     * Public progress (default on): logged-in neighbours can see every
     * repair's title/category/status/timeline on /repairs and in the
     * thread sidebar. Room number, contact and appointment stay
     * author + handler only regardless. Off = old behaviour (own
     * repairs only for non-handlers).
     */
    public function publicProgress(): bool
    {
        $value = $this->settings->get(self::SETTING_PUBLIC_PROGRESS, '1');

        return ! in_array($value, ['0', 0, false, 'false', ''], true);
    }

    /**
     * Guests may open the public progress list (default off). Even
     * when off, a guest who can view a repair thread still sees its
     * status in that thread when public progress is on — the status
     * is already in the thread's own reply posts.
     */
    public function publicGuest(): bool
    {
        if (! $this->publicProgress()) {
            return false;
        }
        $value = $this->settings->get(self::SETTING_PUBLIC_GUEST, '0');

        return in_array($value, ['1', 1, true, 'true'], true);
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

    /**
     * The certified-resident group, resolved the same way the
     * residences extension resolves it (its setting, then the
     * 认证住户 name), so the handler group can be kept distinct
     * from it. Admin/Guest are never accepted here either.
     */
    public function residentGroup(): ?Group
    {
        try {
            $id = (int) $this->settings->get('hooey-residences.group_resident', 0);
            if ($id > 0 && ! in_array($id, [1, 2], true)) {
                $group = Group::query()->find($id);
                if ($group) {
                    return $group;
                }
            }

            $group = Group::query()
                ->where('name_singular', '认证住户')
                ->orWhere('name_plural', '认证住户')
                ->first();

            return $group && ! in_array((int) $group->id, [1, 2], true) ? $group : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function rawHandlerGroup(): ?Group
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

    /**
     * Why the configured handler group is unusable, or null when it
     * is fine. A handler group that is Admin/Guest/Member, or the
     * certified-resident group itself, would make (nearly) every
     * resident a repair handler able to change statuses and read
     * contact details, so it is rejected and reported instead.
     */
    public function handlerGroupIssue(): ?string
    {
        $group = $this->rawHandlerGroup();

        if (! $group) {
            return 'handler_group_not_found:'.$this->handlerGroupName();
        }

        if (in_array((int) $group->id, self::UNSAFE_HANDLER_GROUP_IDS, true)) {
            return 'handler_group_unsafe:'.$group->id
                .'（Admin/Guest/Member 不能作为维修处理组）';
        }

        $resident = $this->residentGroup();
        if ($resident && (int) $resident->id === (int) $group->id) {
            return 'handler_group_is_resident_group:'.$group->id
                .'（维修处理组不能是认证住户组，否则全体认证住户都能改维修状态）';
        }

        return null;
    }

    public function handlerGroup(): ?Group
    {
        return $this->handlerGroupIssue() === null ? $this->rawHandlerGroup() : null;
    }

    public function isHandler(User $actor): bool
    {
        if (! self::isActiveUser($actor)) {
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
            return array_values(array_filter(
                User::query()
                    ->whereHas('groups', function ($q) use ($group) {
                        $q->where('groups.id', $group->id);
                    })
                    ->get()
                    ->all(),
                fn (User $u) => self::isActiveUser($u)
            ));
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
            'public_progress' => true,
            'public_guest' => false,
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
                'public_progress' => $config->publicProgress(),
                'public_guest' => $config->publicGuest(),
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
