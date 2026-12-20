<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentSubmission extends Model
{
    protected $guarded = [];

    protected $hidden = ['proof_base64'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'amount' => 'integer'];
    }
}
