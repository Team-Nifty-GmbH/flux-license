<?php

use FluxErp\Models\Role;
use FluxErp\Models\User;
use FluxErp\Settings\CoreSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $settings = app(CoreSettings::class);
    $settings->license_key = 'test-license-key-12345';
    $settings->save();

    Http::fake(['flux.team-nifty.com/*' => Http::response(['ok' => true])]);
});

function sentSuperAdmins(): array|string
{
    $payload = [];
    Http::assertSent(function (Request $request) use (&$payload): bool {
        $payload = $request->data();

        return str_contains($request->url(), '/api/flux-licenses/test-license-key-12345');
    });

    return $payload['super_admins'] ?? 'missing';
}

it('reports the active super admins with name and mail', function (): void {
    $role = Role::findOrCreate('Super Admin', 'web');

    $admin = User::factory()->create([
        'firstname' => 'Erika',
        'lastname' => 'Muster',
        'email' => 'erika@example.com',
        'is_active' => true,
    ]);
    $admin->assignRole($role);

    $inactiveAdmin = User::factory()->create(['email' => 'gone@example.com', 'is_active' => false]);
    $inactiveAdmin->assignRole($role);

    User::factory()->create(['email' => 'plain@example.com', 'is_active' => true]);

    $this->artisan('flux-license:send-update')->assertSuccessful();

    expect(sentSuperAdmins())->toBe([
        ['name' => 'Erika Muster', 'email' => 'erika@example.com'],
    ]);
});

it('reports an empty list when the instance has no super admin role', function (): void {
    User::factory()->create(['is_active' => true]);

    $this->artisan('flux-license:send-update')->assertSuccessful();

    expect(sentSuperAdmins())->toBe([]);
});
