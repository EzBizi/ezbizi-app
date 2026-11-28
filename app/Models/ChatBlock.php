<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Privacy\RetentionPolicy;
use App\Support\Privacy\StatesRetention;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One person blocking a colleague in Chat: no messages, calls or pushes from them. */
class ChatBlock extends Model implements StatesRetention
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['organization_id', 'user_id', 'blocked_user_id'];

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::withParent(
            'Goes with either person (both foreign keys cascade), or when they unblock.');
    }

    /** @return string[] the people this person has blocked */
    public static function blockedBy(string $userId): array
    {
        return static::query()->where('user_id', $userId)->pluck('blocked_user_id')->all();
    }

    /** @return string[] the people who have blocked this person */
    public static function blockersOf(string $userId): array
    {
        return static::query()->where('blocked_user_id', $userId)->pluck('user_id')->all();
    }
}
