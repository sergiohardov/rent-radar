<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A person who uses the bot. Telegram tells us who they are, so there is no password.
 */
#[Fillable(['telegram_id', 'name', 'username'])]
class User extends Model
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;
}
