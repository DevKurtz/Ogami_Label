<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelDesign extends Model
{
    protected $fillable = ['user_id', 'name', 'header_signature', 'headers', 'code_types', 'template'];

    protected function casts(): array
    {
        return ['headers' => 'array', 'code_types' => 'array', 'template' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
