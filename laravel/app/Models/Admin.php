<?php

namespace App\Models;

use Database\Factories\AdminFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A person who signs in to the admin panel. There is no password: a one-time code comes by email.
 */
#[Fillable(['name', 'email'])]
#[Hidden(['remember_token'])]
class Admin extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<AdminFactory> */
    use HasFactory;

    // Outside of local development Filament lets nobody in without this method
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    // There is no password, but Laravel ignores the "remember me" cookie if this is not a string
    public function getAuthPassword(): string
    {
        return '';
    }
}
