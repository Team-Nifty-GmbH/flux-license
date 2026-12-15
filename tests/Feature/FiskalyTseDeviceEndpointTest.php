<?php

use FluxErp\Facades\Action;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TeamNiftyGmbH\FluxLicense\Tests\Fixtures\CreatePosTseDevice;
use TeamNiftyGmbH\FluxLicense\Tests\Fixtures\PosTseDevice;

beforeEach(function (): void {
    Schema::create('pos_tse_devices', function (Blueprint $table): void {
        $table->id();
        $table->uuid()->nullable()->unique();
        $table->unsignedBigInteger('tenant_id');
        $table->string('name');
        $table->string('provider');
        $table->text('fiskaly_api_key')->nullable();
        $table->text('fiskaly_api_secret')->nullable();
        $table->string('environment')->nullable();
        $table->timestamps();
    });

    Schema::create('pos_registers', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tse_device_id')->nullable();
        $table->string('tse_client_id')->nullable();
        $table->string('tse_client_state')->nullable();
        $table->boolean('is_shadow')->default(false);
    });

    Action::register('pos_tse_device.create', CreatePosTseDevice::class);

    $this->country = Country::factory()->create([
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'iso_alpha2' => 'DE',
        'iso_alpha3' => 'DEU',
    ]);
    $this->tenant = Tenant::factory()->create([
        'name' => 'Hotel Wald & Wiesn GmbH & Co. KG',
        'street' => 'Lappachweg 4',
        'postcode' => '87538',
        'city' => 'Balderschwang',
        'country_id' => $this->country->getKey(),
        'vat_id' => 'DE283094077',
        'tax_id' => '123/150/58609',
        'is_active' => true,
    ]);

    $this->auth = ['Authorization' => 'Bearer test-license-key-12345'];
    $this->url = '/api/flux-license/fiskaly/tenants/' . $this->tenant->getKey();
});

describe('authorization', function (): void {
    it('rejects requests without the license key', function (string $method): void {
        $this->json($method, $this->url, ['api_key' => 'k', 'api_secret' => 's'], ['Authorization' => 'Bearer wrong'])
            ->assertUnauthorized();

        expect(PosTseDevice::query()->count())->toBe(0);
    })->with(['GET', 'POST']);
});

it('rejects every token while the instance has no license key', function (string $token): void {
    FluxErp\Settings\CoreSettings::fake(['license_key' => null]);

    $this->getJson($this->url, ['Authorization' => 'Bearer ' . $token])->assertUnauthorized();
})->with(['', 'null', 'test-license-key-12345']);

describe('GET tenant', function (): void {
    it('returns the master data a fiskaly unit needs', function (): void {
        $this->getJson($this->url, $this->auth)
            ->assertOk()
            ->assertExactJson([
                'id' => $this->tenant->getKey(),
                'name' => 'Hotel Wald & Wiesn GmbH & Co. KG',
                'street' => 'Lappachweg 4',
                'postcode' => '87538',
                'city' => 'Balderschwang',
                'country_code' => 'DEU',
                'vat_id' => 'DE283094077',
                'tax_number' => '123/150/58609',
                'has_fiskaly_device' => false,
                'fiskaly_live_clients' => 0,
            ]);
    });

    it('counts the registered LIVE fiskaly clients of the tenant only', function (): void {
        $live = PosTseDevice::query()->create([
            'tenant_id' => $this->tenant->getKey(), 'name' => 'a', 'provider' => 'fiskaly', 'environment' => 'live',
        ]);
        $test = PosTseDevice::query()->create([
            'tenant_id' => $this->tenant->getKey(), 'name' => 'b', 'provider' => 'fiskaly', 'environment' => 'test',
        ]);
        $other = PosTseDevice::query()->create([
            'tenant_id' => $this->tenant->getKey() + 1, 'name' => 'c', 'provider' => 'fiskaly', 'environment' => 'live',
        ]);

        DB::table('pos_registers')->insert([
            ['tse_device_id' => $live->getKey(), 'tse_client_id' => 'c1', 'tse_client_state' => 'registered', 'is_shadow' => false],
            ['tse_device_id' => $live->getKey(), 'tse_client_id' => 'c2', 'tse_client_state' => 'registered', 'is_shadow' => false],
            ['tse_device_id' => $live->getKey(), 'tse_client_id' => 'c3', 'tse_client_state' => 'deregistered', 'is_shadow' => false],
            ['tse_device_id' => $live->getKey(), 'tse_client_id' => null, 'tse_client_state' => null, 'is_shadow' => false],
            ['tse_device_id' => $live->getKey(), 'tse_client_id' => 'c4', 'tse_client_state' => 'registered', 'is_shadow' => true],
            ['tse_device_id' => $test->getKey(), 'tse_client_id' => 'c5', 'tse_client_state' => 'registered', 'is_shadow' => false],
            ['tse_device_id' => $other->getKey(), 'tse_client_id' => 'c6', 'tse_client_state' => 'registered', 'is_shadow' => false],
        ]);

        $this->getJson($this->url, $this->auth)
            ->assertOk()
            ->assertJsonPath('fiskaly_live_clients', 2);
    });

    it('reports an existing fiskaly device', function (): void {
        PosTseDevice::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'name' => 'fiskaly',
            'provider' => 'fiskaly',
            'fiskaly_api_key' => 'key',
            'fiskaly_api_secret' => 'secret',
        ]);

        $this->getJson($this->url, $this->auth)
            ->assertOk()
            ->assertJsonPath('has_fiskaly_device', true);
    });

    it('returns 404 for an inactive tenant', function (): void {
        $this->tenant->update(['is_active' => false]);

        $this->getJson($this->url, $this->auth)->assertNotFound();
    });

    it('returns 404 when nuxbe-pos is not installed', function (): void {
        app(FluxErp\Actions\ActionManager::class)->all()->forget('pos_tse_device.create');

        $this->getJson($this->url, $this->auth)->assertNotFound();
    });
});

describe('POST tse device', function (): void {
    it('creates one fiskaly device with the unit key', function (): void {
        $this->postJson($this->url, ['api_key' => 'unit-key', 'api_secret' => 'unit-secret'], $this->auth)
            ->assertCreated()
            ->assertExactJson(['created' => true]);

        $device = PosTseDevice::query()->sole();

        expect($device->tenant_id)->toBe($this->tenant->getKey())
            ->and($device->provider)->toBe('fiskaly')
            ->and($device->name)->toBe('fiskaly Cloud TSE')
            ->and($device->fiskaly_api_key)->toBe('unit-key')
            ->and($device->fiskaly_api_secret)->toBe('unit-secret')
            ->and($device->uuid)->not->toBeNull();
    });

    it('never echoes the key back', function (): void {
        $response = $this->postJson($this->url, ['api_key' => 'unit-key', 'api_secret' => 'unit-secret'], $this->auth);

        expect($response->getContent())->not->toContain('unit-key')->not->toContain('unit-secret');
    });

    it('leaves an existing fiskaly device untouched', function (): void {
        $this->postJson($this->url, ['api_key' => 'first', 'api_secret' => 'first-secret'], $this->auth)
            ->assertCreated();

        $this->postJson($this->url, ['api_key' => 'second', 'api_secret' => 'second-secret'], $this->auth)
            ->assertOk()
            ->assertExactJson(['created' => false]);

        expect(PosTseDevice::query()->sole()->fiskaly_api_key)->toBe('first');
    });

    it('adds no device next to a fiskaly device made by hand without a key', function (): void {
        PosTseDevice::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'name' => 'by hand',
            'provider' => 'fiskaly',
        ]);

        $this->postJson($this->url, ['api_key' => 'k', 'api_secret' => 's'], $this->auth)
            ->assertOk()
            ->assertExactJson(['created' => false]);

        expect(PosTseDevice::query()->count())->toBe(1);
    });

    it('answers created false when a parallel call took the fixed uuid', function (): void {
        // The other call's device exists but is not visible as fiskaly yet, as between check and insert.
        PosTseDevice::query()->create([
            'uuid' => Ramsey\Uuid\Uuid::uuid5(
                Ramsey\Uuid\Uuid::NAMESPACE_URL,
                'flux-license:fiskaly:tenant:' . $this->tenant->getKey()
            )->toString(),
            'tenant_id' => $this->tenant->getKey(),
            'name' => 'parallel',
            'provider' => 'pending',
        ]);

        $this->postJson($this->url, ['api_key' => 'k', 'api_secret' => 's'], $this->auth)
            ->assertOk()
            ->assertExactJson(['created' => false]);
    });

    it('requires key and secret', function (): void {
        $this->postJson($this->url, [], $this->auth)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['api_key', 'api_secret']);
    });

    it('returns 404 for an unknown tenant', function (): void {
        $this->postJson('/api/flux-license/fiskaly/tenants/999999', ['api_key' => 'k', 'api_secret' => 's'], $this->auth)
            ->assertNotFound();
    });
});

it('keeps the unit key out of flare reports', function (): void {
    expect(app(Spatie\FlareClient\Support\Redactor::class)->censorBody([
        'api_key' => 'unit-key',
        'api_secret' => 'unit-secret',
    ]))->not->toContain('unit-key')->not->toContain('unit-secret');
});
