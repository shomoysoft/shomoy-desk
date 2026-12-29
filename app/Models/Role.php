<?php

namespace App\Models;

use App\Enums\PermissionSection;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a group of employees can see and do. Admins do not need a role.
 *
 * @property array<string, array<int, string>> $permissions Section => allowed actions
 */
#[Fillable(['name', 'permissions'])]
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    protected $attributes = [
        'permissions' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function allows(PermissionSection $section, string $action): bool
    {
        return in_array($action, $this->permissions[$section->value] ?? [], true);
    }

    /** Sections this role can open, for the roles list. @return array<int, string> */
    public function visibleSections(): array
    {
        return collect(PermissionSection::cases())
            ->filter(fn (PermissionSection $section) => $this->allows($section, 'view'))
            ->map(fn (PermissionSection $section) => $section->getLabel())
            ->values()
            ->all();
    }

    protected static function booted(): void
    {
        // Keep only known permissions. Creating, editing or deleting is impossible without viewing.
        static::saving(function (Role $role) {
            $role->permissions = collect(PermissionSection::cases())
                ->mapWithKeys(function (PermissionSection $section) use ($role) {
                    $chosen = array_intersect(array_keys($section->actions()), $role->permissions[$section->value] ?? []);

                    return [$section->value => $chosen ? array_values(array_unique(['view', ...$chosen])) : []];
                })
                ->filter()
                ->all();
        });
    }
}
