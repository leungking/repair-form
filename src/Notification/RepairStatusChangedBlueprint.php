<?php

namespace Hooey\RepairForm\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\User\User;
use Hooey\RepairForm\RepairStatus;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sent to the repair author when a handler changes the status.
 * A reply post is also added to the discussion (audit trail in-thread),
 * so subscribers get the standard reply notification as well; the
 * status change runs inside a NotificationScope so a user subscribed
 * to the thread still receives at most one alert/email per change.
 */
class RepairStatusChangedBlueprint implements BlueprintInterface, AlertableInterface, MailableInterface
{
    public function __construct(
        public Discussion $discussion,
        public User $fromUser,
        public string $status
    ) {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->discussion;
    }

    public function getFromUser(): ?User
    {
        return $this->fromUser;
    }

    public function getData(): mixed
    {
        return [
            'status' => $this->status,
            'statusLabel' => RepairStatus::LABELS[$this->status] ?? $this->status,
        ];
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'leungking-repair-form::emails.plain.repairStatusChanged',
            'html' => 'leungking-repair-form::emails.html.repairStatusChanged',
        ];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('leungking-repair-form.email.repair_status_changed.subject', [
            '{title}' => $this->discussion->title,
            '{status}' => RepairStatus::LABELS[$this->status] ?? $this->status,
        ]);
    }

    public static function getType(): string
    {
        return 'repairStatusChanged';
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }
}
