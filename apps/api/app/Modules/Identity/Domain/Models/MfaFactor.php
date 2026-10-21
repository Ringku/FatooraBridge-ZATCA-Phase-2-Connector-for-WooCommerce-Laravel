<?php

namespace App\Modules\Identity\Domain\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MfaFactor extends Model
{
    use HasUuids;

    public const TYPE_TOTP = 'totp';

    protected $fillable = ['type', 'label', 'secret_encrypted', 'recovery_codes_encrypted', 'confirmed_at', 'last_used_at'];

    protected $hidden = ['secret_encrypted', 'recovery_codes_encrypted'];

    protected function casts(): array
    {
        return [
            // Encrypted with the application key; never returned by the API.
            'secret_encrypted' => 'encrypted',
            'recovery_codes_encrypted' => 'encrypted:array',
            'confirmed_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}
