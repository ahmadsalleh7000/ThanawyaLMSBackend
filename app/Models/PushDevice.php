<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'personal_access_token_id', 'token', 'platform', 'locale'])]
class PushDevice extends Model
{
    protected $hidden = ['token'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
