<?php

namespace App\Modules\Notifications\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

final class ListNotificationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the list is always the signed-in user's own
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // A made-up cursor would otherwise reach the database and fail there.
        $readable = function (string $attribute, mixed $value, Closure $fail): void {
            $parts = is_string($value) ? Cursor::fromEncoded($value)?->toArray() : null;
            $at = $parts['created_at'] ?? null;
            if (! Str::isUuid($parts['id'] ?? null) || ! is_string($at) || preg_match('/^(\d{4})-(\d\d)-(\d\d) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d([+-](0\d|1[0-4])(:?[0-5]\d)?)?$/', $at, $m) !== 1
                // The digits alone would let 2026-99-99 reach PostgreSQL, which answers with a 500.
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $fail('The cursor is not valid.');
            }
        };

        return [
            'filter' => ['sometimes', 'array:unread'],
            'filter.unread' => ['sometimes', 'boolean'],
            /** Opaque, from `meta.next_cursor`. */
            'cursor' => ['sometimes', 'string', 'max:500', $readable],
        ];
    }

    protected function prepareForValidation(): void
    {
        $unread = $this->input('filter.unread');
        if (in_array($unread, ['true', '1', 'false', '0'], true)) {
            $this->merge(['filter' => ['unread' => $unread === 'true' || $unread === '1']]);
        }
    }

    public function unreadOnly(): bool
    {
        return $this->boolean('filter.unread');
    }
}
