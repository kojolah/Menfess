<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramQuotaState extends Model
{
    protected $fillable = [
        'quota_usage',
        'quota_total',
        'quota_duration',
        'status',
        'last_error',
        'synced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quota_usage' => 'integer',
            'quota_total' => 'integer',
            'quota_duration' => 'integer',
            'synced_at' => 'datetime',
        ];
    }
}
