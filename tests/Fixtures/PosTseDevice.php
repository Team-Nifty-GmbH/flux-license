<?php

namespace TeamNiftyGmbH\FluxLicense\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class PosTseDevice extends Model
{
    protected $guarded = [];

    protected $table = 'pos_tse_devices';

    protected function casts(): array
    {
        return [
            'fiskaly_api_key' => 'encrypted',
            'fiskaly_api_secret' => 'encrypted',
        ];
    }
}
