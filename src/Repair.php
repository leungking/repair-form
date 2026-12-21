<?php

namespace Hooey\RepairForm;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\User\User;

/**
 * Structured repair record, one per repair discussion.
 *
 * Contact details, the exact residence (including room number) and the
 * appointment live here only — never in the public discussion body.
 * They are exposed through the list API solely to the author and to
 * handler-group members / admins.
 */
class Repair extends AbstractModel
{
    protected $table = 'hooey_repairs';

    public $timestamps = true;

    protected $casts = [
        'discussion_id' => 'integer',
        'user_id' => 'integer',
        'residence_id' => 'integer',
        'assignee_id' => 'integer',
        'appointment_at' => 'datetime',
    ];

    protected $fillable = [
        'discussion_id', 'user_id', 'residence_id', 'category', 'urgency',
        'contact', 'appointment_at', 'status', 'assignee_id',
    ];

    public function discussion()
    {
        return $this->belongsTo(Discussion::class, 'discussion_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public static function tableExists(): bool
    {
        try {
            return (new static())->getConnection()->getSchemaBuilder()->hasTable('hooey_repairs');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
