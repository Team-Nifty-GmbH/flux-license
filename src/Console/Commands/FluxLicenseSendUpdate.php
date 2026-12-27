<?php

namespace TeamNiftyGmbH\FluxLicense\Console\Commands;

use FluxErp\Models\User;
use FluxErp\Settings\CoreSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class FluxLicenseSendUpdate extends Command
{
    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send currently active users to flux.team-nifty.com';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'flux-license:send-update';

    public function handle(): void
    {
        // read the pivot directly: the tenant model is scoped to the tenants of a logged in user,
        // and this command also runs inside the request that saved a user
        $tenants = DB::table('tenant_user')
            ->join('tenants', 'tenants.id', '=', 'tenant_user.tenant_id')
            ->whereNull('tenants.deleted_at')
            ->get(['tenant_user.user_id', 'tenants.id', 'tenants.name'])
            ->groupBy('user_id');

        // Saving a user waits for this
        $response = Http::connectTimeout(3)->timeout(10)->post(
            'https://flux.team-nifty.com/api/flux-licenses/' . app(CoreSettings::class)->license_key,
            [
                'active_users' => User::query()->where('is_active', true)->count(),
                // tenants let the license server split the bill per tenant, older servers ignore the key
                'users' => User::query()
                    ->where('is_active', true)
                    ->get(['id', 'email'])
                    ->map(fn (User $user): array => [
                        'email' => $user->email,
                        'tenants' => $tenants->get($user->getKey(), collect())
                            ->map(fn (object $tenant): array => ['id' => $tenant->id, 'name' => $tenant->name])
                            ->values()
                            ->all(),
                    ])
                    ->all(),
                'domain' => strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                // FinAPI is billed per user who links accounts, older servers ignore the key
                ...$this->finapiUsers(),
                // the release newsletter goes to these, older servers ignore the key
                'super_admins' => $this->superAdmins(),
            ]
        );

        if ($response->failed()) {
            $this->error('Failed to send update to flux.team-nifty.com: ' . $response->getStatusCode());

            return;
        }

        $this->info('Successfully sent update to flux.team-nifty.com');
    }

    /**
     * Match the role by name in the query: User::role() throws when the role does not exist.
     */
    protected function superAdmins(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Super Admin')->where('guard_name', 'web'))
            ->orderBy('id')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => ['name' => $user->name, 'email' => $user->email])
            ->all();
    }

    /**
     * Read from the table, not the model: flux-finapi is optional, and older versions have no is_active yet.
     */
    protected function finapiUsers(): array
    {
        if (! Schema::hasTable('finapi_users') || ! Schema::hasColumn('finapi_users', 'is_active')) {
            return [];
        }

        return [
            'finapi_users' => DB::table('finapi_users')
                ->join('users', 'users.id', '=', 'finapi_users.user_id')
                ->where('finapi_users.is_active', true)
                ->where('users.is_active', true)
                ->whereNull('users.deleted_at')
                ->distinct()
                ->count('finapi_users.user_id'),
        ];
    }
}
