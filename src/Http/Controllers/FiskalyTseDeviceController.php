<?php

namespace TeamNiftyGmbH\FluxLicense\Http\Controllers;

use FluxErp\Facades\Action;
use FluxErp\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Lets the license server put a fiskaly unit key into this instance, so nobody has to copy it by hand.
 * The key only ever travels inbound: no response contains it.
 */
class FiskalyTseDeviceController
{
    public function show(int $tenant): JsonResponse
    {
        $tenant = $this->tenant($tenant);

        return response()->json([
            'id' => $tenant->getKey(),
            'name' => $tenant->name,
            'street' => $tenant->street,
            'postcode' => $tenant->postcode,
            'city' => $tenant->city,
            'country_code' => $tenant->country?->iso_alpha3,
            'vat_id' => $tenant->vat_id,
            'tax_number' => $tenant->tax_id,
            'has_fiskaly_device' => $this->fiskalyDevices($tenant)->exists(),
            'fiskaly_live_clients' => $this->liveClients($tenant),
        ]);
    }

    public function store(Request $request, int $tenant): JsonResponse
    {
        $tenant = $this->tenant($tenant);
        $validated = $request->validate([
            'api_key' => 'required|string|max:255',
            'api_secret' => 'required|string|max:255',
        ]);

        // A tenant has one fiskaly unit; a second call must never replace a key that already signs, nor add a
        // device next to one made by hand.
        if ($this->fiskalyDevices($tenant)->exists()) {
            return response()->json(['created' => false]);
        }

        try {
            $this->createAction()::make([
                // Fixed per tenant, so two racing calls end in a unique violation instead of two devices.
                'uuid' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'flux-license:fiskaly:tenant:' . $tenant->getKey())->toString(),
                'tenant_id' => $tenant->getKey(),
                'name' => 'fiskaly Cloud TSE',
                'provider' => 'fiskaly',
                'fiskaly_api_key' => $validated['api_key'],
                'fiskaly_api_secret' => $validated['api_secret'],
            ])
                ->validate()
                ->execute();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['created' => false]);
        } catch (ValidationException $e) {
            // The fixed uuid is taken: a parallel call stored its key a moment earlier.
            if (array_key_exists('uuid', $e->errors())) {
                return response()->json(['created' => false]);
            }

            throw $e;
        }

        return response()->json(['created' => true], 201);
    }

    protected function tenant(int $id): Tenant
    {
        // Without nuxbe-pos there is nothing to provision.
        abort_unless((bool) Action::get('pos_tse_device.create'), 404);

        return resolve_static(Tenant::class, 'query')
            ->whereKey($id)
            ->where('is_active', true)
            ->firstOrFail();
    }

    protected function createAction(): string
    {
        return Action::get('pos_tse_device.create')['class'];
    }

    /**
     * What fiskaly bills: every client registered on a LIVE TSS, active register or not. A shadow register
     * signs on a TEST TSS and costs nothing.
     */
    protected function liveClients(Tenant $tenant): int
    {
        return DB::table('pos_registers')
            ->join('pos_tse_devices', 'pos_tse_devices.id', '=', 'pos_registers.tse_device_id')
            ->where('pos_tse_devices.tenant_id', $tenant->getKey())
            ->where('pos_tse_devices.provider', 'fiskaly')
            ->where('pos_tse_devices.environment', 'live')
            ->whereNotNull('pos_registers.tse_client_id')
            ->where('pos_registers.tse_client_state', 'registered')
            ->where('pos_registers.is_shadow', false)
            ->count();
    }

    protected function fiskalyDevices(Tenant $tenant): Builder
    {
        return app($this->createAction()::models()[0])
            ->newQuery()
            ->where('tenant_id', $tenant->getKey())
            ->where('provider', 'fiskaly');
    }
}
