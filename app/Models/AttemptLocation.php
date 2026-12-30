<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttemptLocation extends Model
{
    public $timestamps = false;

    protected $fillable = ['attempt_id', 'status', 'latitude', 'longitude', 'accuracy_m', 'source', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'recorded_at' => 'datetime',
        ];
    }

    public function attempt()
    {
        return $this->belongsTo(Attempt::class);
    }
}
