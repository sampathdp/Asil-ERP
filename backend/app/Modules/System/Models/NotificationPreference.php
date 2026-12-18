<?php

namespace App\Modules\System\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-user opt-in/out for a notification type on a channel (mail, database,
 * sms). Read by notification classes' via() once the Notifications module is
 * built; absence of a row means "use the notification's default".
 *
 * @property int $id
 * @property int $user_id
 * @property string $notification_type
 * @property string $channel
 * @property bool $is_enabled
 */
class NotificationPreference extends Model
{
    protected $fillable = ['user_id', 'notification_type', 'channel', 'is_enabled'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean'];
    }
}
