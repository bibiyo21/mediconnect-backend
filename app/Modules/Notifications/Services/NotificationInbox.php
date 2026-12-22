<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One user's own in-app notifications. Every query starts from owned(), so no other user's row is reachable. */
final class NotificationInbox
{
    private const PAGE = 20;

    /** @return CursorPaginator<int, \stdClass> newest first */
    public function page(string $userId, bool $unreadOnly): CursorPaginator
    {
        return $this->owned($userId)->when($unreadOnly, fn (Builder $q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(self::PAGE);
    }

    public function unreadCount(string $userId): int
    {
        return $this->owned($userId)->whereNull('read_at')->count();
    }

    /** Marks one read; a second call keeps the first read time. Null when it is not this user's. */
    public function markRead(string $userId, string $id): ?object
    {
        $this->owned($userId)->where('id', $id)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return $this->owned($userId)->where('id', $id)->first();
    }

    /**
     * Marks that notice and everything after it in list order, so one that arrived since the list was read stays unread.
     *
     * @return bool false when the id is not this user's notification (nothing is marked)
     */
    public function markReadUpTo(string $userId, string $id): bool
    {
        $seen = $this->owned($userId)->where('id', $id)->first(['id', 'created_at']);
        if ($seen === null) {
            return false;
        }
        $this->owned($userId)->whereNull('read_at')->whereRaw('(created_at, id) <= (?, ?)', [$seen->created_at, $seen->id])
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return true;
    }

    private function owned(string $userId): Builder
    {
        return DB::table('notifications')->where('notifiable_id', $userId)->where('notifiable_type', (new User)->getMorphClass());
    }
}
