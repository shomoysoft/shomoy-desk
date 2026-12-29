<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageRoles extends ManageRecords
{
    protected static string $resource = RoleResource::class;

    protected ?string $subheading = 'Admins always see everything. Employees see only what their role allows.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New role')->modalWidth(Width::ThreeExtraLarge)];
    }
}
