<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Batch extends Model
{
    protected $fillable = ['name', 'status', 'file_path'];

    const STATUSES = [
        'queued',
        'processing',
        'running',
        'paused',
        'completed',
        'failed'
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($batch) {
            if (!in_array($batch->status, self::STATUSES)) {
                throw new \InvalidArgumentException('Invalid batch status');
            }
        });
    }

    public function emails()
    {
        return $this->hasMany(Email::class);
    }
}
