<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Wm\WmPackage\Policies\PermissionPolicy;
use Wm\WmPackage\Policies\RolePolicy;
use Wm\WmPackage\Services\RolesAndPermissionsService;

// Le due policy le registrano gli shard (es. forestas, AppServiceProvider): qui si registrano a mano.
beforeEach(function () {
    RolesAndPermissionsService::seedDatabase();
    Gate::policy(Role::class, RolePolicy::class);
    Gate::policy(Permission::class, PermissionPolicy::class);
});

dataset('policy models', [
    'Role' => [Role::class],
    'Permission' => [Permission::class],
]);

it('denies a non-Administrator without throwing when the permission does not exist', function (string $modelClass) {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    // Shard senza import GeoHub: seedDatabase() non è mai partito e il permesso non esiste.
    // Senza svuotare la cache di Spatie il permesso resterebbe nella collezione in memoria.
    Permission::where('name', 'manage roles and permissions')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(Gate::forUser($editor->fresh())->allows('viewAny', $modelClass))->toBeFalse();
})->with('policy models');

it('allows an Administrator', function (string $modelClass) {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    expect(Gate::forUser($admin)->allows('viewAny', $modelClass))->toBeTrue();
})->with('policy models');

it('allows a user with the manage roles and permissions permission', function (string $modelClass) {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');
    $editor->givePermissionTo('manage roles and permissions');

    expect(Gate::forUser($editor)->allows('viewAny', $modelClass))->toBeTrue();
})->with('policy models');

it('denies a user without the permission when the permission exists', function (string $modelClass) {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    expect(Gate::forUser($editor)->allows('viewAny', $modelClass))->toBeFalse();
})->with('policy models');
