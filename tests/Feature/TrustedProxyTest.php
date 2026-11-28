<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    public function test_configured_proxy_headers_determine_the_public_url(): void
    {
        Route::get('/test/trusted-proxy', fn (Request $request): array => [
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
        ]);

        $response = $this
            ->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'koppen.example',
            ])
            ->get('/test/trusted-proxy');

        $response
            ->assertOk()
            ->assertExactJson([
                'secure' => true,
                'host' => 'koppen.example',
            ]);
    }
}
