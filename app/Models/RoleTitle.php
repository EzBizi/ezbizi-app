<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A title under one role (Jose 2026-12-04: "Sub Roles"). A name for people
 * and the Hierarchy chart; no permission ever reads it.
 */
class RoleTitle extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['organization_id', 'role_id', 'name'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
