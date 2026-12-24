<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime',
            'last_error_at' => 'datetime', 'next_refresh_at' => 'datetime', 'pending_until' => 'datetime'];
    }

    public function toSearchableArray(): array
    {
        return ['username' => $this->username];
    }
}
