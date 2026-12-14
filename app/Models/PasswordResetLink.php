<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One-time email password-reset link. Only the SHA-256 hash of the token is stored. */
class PasswordResetLink extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'expires_at', 'used_at', 'requested_ip'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
