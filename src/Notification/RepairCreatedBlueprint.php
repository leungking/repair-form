<?php

namespace Hooey\RepairForm\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\User\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sent to every 物业服务 handler-group member when a repair is created.
 * Alert + email, both enabled by default; users can mute either in
 * their notification settings.
 */
class RepairCreatedBlueprint implements BlueprintInterface, AlertableInterface, MailableInterface
{
    public function __construct(
        public Discussion $discussion,
        public User $fromUser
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
        return ['status' => 'pending'];
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'leungking-repair-form::emails.plain.repairCreated',
            'html' => 'leungking-repair-form::emails.html.repairCreated',
        ];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('leungking-repair-form.email.repair_created.subject', [
            '{title}' => $this->discussion->title,
        ]);
    }

    public static function getType(): string
    {
        return 'repairCreated';
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }
}
