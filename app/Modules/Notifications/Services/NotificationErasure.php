<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Contracts\ErasesNotifications;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

final class NotificationErasure implements ErasesNotifications
{
    public function eraseFor(string $userId): void
    {
        // Delivery rows go with their notification (cascade).
        DB::table('notifications')->where('notifiable_type', (new User)->getMorphClass())->where('notifiable_id', $userId)->delete();
        DB::table('notification_preferences')->where('user_id', $userId)->delete();
    }
}
