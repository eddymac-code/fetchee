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
        if (config('profiles.source') === 'fansapi') {
            return $this->fansApi($username);
        }

        $baseUrl = rtrim((string) config('profiles.upstream_url'), '/');

        $response = Http::acceptJson()
            ->connectTimeout(config('profiles.connect_timeout'))
            ->timeout(config('profiles.http_timeout'))
            ->get($baseUrl.'/profiles/'.rawurlencode($username));

        return [$response, $response->json()];
    }

    /**
     * Third-party provider (not OnlyFans). It sends no revision, so the request
     * start time in ms stands in: it orders our observations, not upstream versions.
     */
    private function fansApi(string $username): array
    {
        $revision = (int) now()->getPreciseTimestamp(3);
        $response = Http::acceptJson()
            ->withToken((string) config('profiles.fansapi_key'))
            ->connectTimeout(config('profiles.connect_timeout'))
            ->timeout(config('profiles.http_timeout'))
            ->get(rtrim(config('profiles.fansapi_url'), '/').'/api/profiles/'.rawurlencode($username));

        $data = $response->json('data');
        if (! is_array($data) || strcasecmp((string) ($data['username'] ?? ''), $username) !== 0) {
            return [$response, null];
        }

        $body = ['revision' => $revision, 'revision_source' => 'observed_at', 'profile' => $data];
        unset($body['profile']['likes']);
        if (array_key_exists('favoritedCount', $data)) {
            $body['profile']['likes'] = $data['favoritedCount'];
        }

        return [$response, $body];
    }
}
