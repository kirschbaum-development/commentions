<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class UserWithUuid extends User
{
    use HasUuids;

    protected $table = 'uuid_users';
}
