<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketplaceMessage extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['photo_path', 'request_hash'];

    protected function casts(): array
    {
        return ['listing_snapshot' => 'array', 'photo_bytes' => 'integer'];
    }
}
