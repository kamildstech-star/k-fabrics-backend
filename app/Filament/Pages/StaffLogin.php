<?php

namespace App\Filament\Pages;

use Filament\Forms\Components\Component;
use Filament\Pages\Auth\Login;

final class StaffLogin extends Login
{
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden()->dehydrated(false);
    }
}
