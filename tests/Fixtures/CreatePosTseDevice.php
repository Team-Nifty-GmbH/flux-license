<?php

namespace TeamNiftyGmbH\FluxLicense\Tests\Fixtures;

use FluxErp\Actions\FluxAction;

// Stands in for nuxbe-pos' action of the same name, which this package does not require.
class CreatePosTseDevice extends FluxAction
{
    protected array $rules = [
        'uuid' => 'nullable|uuid|unique:pos_tse_devices,uuid',
        'tenant_id' => 'required|integer|exists:tenants,id',
        'name' => 'required|string|max:255',
        'provider' => 'required|string',
        'fiskaly_api_key' => 'nullable|string|max:255',
        'fiskaly_api_secret' => 'nullable|string|max:255',
    ];

    public static function models(): array
    {
        return [PosTseDevice::class];
    }

    public function performAction(): PosTseDevice
    {
        return PosTseDevice::query()->create($this->data);
    }
}
