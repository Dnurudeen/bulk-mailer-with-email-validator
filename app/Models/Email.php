<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Email extends Model
{
    protected $fillable = [
        'email',
        'batch_id',
        'status',
        'reason',
        'is_disposable',
        'is_catch_all_tested',
        'validation_metadata'
    ];

    protected $casts = [
        'is_disposable' => 'boolean',
        'is_catch_all_tested' => 'boolean'
    ];

    public function batch()
    {
        return $this->belongsTo(Batch::class);
    }
}
