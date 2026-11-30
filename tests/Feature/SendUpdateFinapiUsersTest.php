<?php

use FluxErp\Models\User;
use FluxErp\Settings\CoreSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $settings = app(CoreSettings::class);
    $settings->license_key = 'test-license-key-12345';
    $settings->save();

    Http::fake(['flux.team-nifty.com/*' => Http::response(['ok' => true])]);
});

function sentPayload(): array
{
    $payload = [];
    Http::assertSent(function (Request $request) use (&$payload): bool {
        $payload = $request->data();

        return str_contains($request->url(), '/api/flux-licenses/test-license-key-12345');
    });

    return $payload;
}

it('leaves out the finapi users without flux-finapi', function (): void {
    $this->artisan('flux-license:send-update')->assertSuccessful();

    expect(sentPayload())->not->toHaveKey('finapi_users');
});

it('counts the active users with an active finapi user', function (): void {
    Schema::create('finapi_users', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->boolean('is_active')->default(true);
    });

    $linked = User::factory()->count(2)->create(['is_active' => true]);
    $paused = User::factory()->create(['is_active' => true]);
    $inactive = User::factory()->create(['is_active' => false]);

    DB::table('finapi_users')->insert([
        ['user_id' => $linked[0]->getKey(), 'is_active' => true],
        ['user_id' => $linked[1]->getKey(), 'is_active' => true],
        ['user_id' => $paused->getKey(), 'is_active' => false],
        ['user_id' => $inactive->getKey(), 'is_active' => true],
    ]);

    $this->artisan('flux-license:send-update')->assertSuccessful();

    expect(sentPayload()['finapi_users'])->toBe(2);
});
