<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP boundary for the configured profile provider.
 *
 * The assessment's fake provider is deterministic. This class deliberately
 * does not reverse-engineer OnlyFans' private web endpoints or use Apify.
 */
class Upstream
{
    /** @return array{0: Response, 1: mixed} */
    public function fetch(string $username): array
    {
        $baseUrl = rtrim((string) config('profiles.upstream_url'), '/');

        $response = Http::acceptJson()
            ->connectTimeout(config('profiles.connect_timeout'))
            ->timeout(config('profiles.http_timeout'))
            ->get($baseUrl.'/profiles/'.rawurlencode($username));

        return [$response, $response->json()];
    }
}
