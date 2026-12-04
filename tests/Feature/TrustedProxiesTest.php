<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    public function test_trusted_proxies_come_from_config_so_they_survive_config_caching(): void
    {
        // As after `config:cache`: the value lives in config and the environment is empty.
        putenv('TRUSTED_PROXIES');
        config(['security.trusted_proxies' => ['10.0.0.1']]);
        (new AppServiceProvider($this->app))->boot();
        Route::get('/_trusted-proxy-probe', fn (Request $request) => $request->ip());

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->get('/_trusted-proxy-probe', ['X-Forwarded-For' => '203.0.113.5'])
            ->assertOk()
            ->assertSee('203.0.113.5');

        // An untrusted sender cannot spoof its address.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->get('/_trusted-proxy-probe', ['X-Forwarded-For' => '203.0.113.5'])
            ->assertOk()
            ->assertSee('198.51.100.9');
    }
}
