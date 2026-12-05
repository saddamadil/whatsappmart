<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin Graph API client. The version comes from configuration (WHATSAPP_GRAPH_VERSION) and is never
 * hard-coded. Tokens are sent only in the Authorization header and never logged.
 * In mock mode (WHATSAPP_HTTP_FAKE=true) every call is answered by MockGraph and nothing leaves the server.
 */
class GraphClient
{
    public function __construct(private readonly MockGraph $mock) {}

    public function version(): string
    {
        $v = (string) config('whatsapp.graph_version');
        if (! preg_match('/^v\d+\.\d+$/', $v)) {
            throw new RuntimeException('WHATSAPP_GRAPH_VERSION is not set (expected a value like v27.0). Set it to the current Graph API version.');
        }

        return $v;
    }

    public function isMock(): bool
    {
        return (bool) config('whatsapp.http_fake');
    }

    public function get(string $path, string $token, array $query = []): array
    {
        return $this->send('GET', $path, $token, $query);
    }

    public function post(string $path, string $token, array $body = []): array
    {
        return $this->send('POST', $path, $token, $body);
    }

    public function delete(string $path, string $token, array $query = []): array
    {
        return $this->send('DELETE', $path, $token, $query);
    }

    /** Follows paging.next links (cursor pagination) up to $maxPages. */
    public function getAll(string $path, string $token, array $query = [], int $maxPages = 50): array
    {
        $items = [];
        $after = null;
        for ($i = 0; $i < $maxPages; $i++) {
            $page = $this->get($path, $token, $query + ($after ? ['after' => $after] : []));
            array_push($items, ...($page['data'] ?? []));
            $after = $page['paging']['cursors']['after'] ?? null;
            if (empty($page['paging']['next']) || ! $after) {
                break;
            }
        }

        return $items;
    }

    private function send(string $method, string $path, string $token, array $data): array
    {
        $url = rtrim((string) config('whatsapp.graph_base_url'), '/').'/'.$this->version().'/'.ltrim($path, '/');

        try {
            $response = $this->request($token)->send($method, $url, $method === 'GET' || $method === 'DELETE' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $e) {
            throw new GraphException('Could not reach graph.facebook.com: '.$e->getMessage(), 503);
        }

        return $this->decode($response);
    }

    private function request(string $token): PendingRequest
    {
        $request = Http::withToken($token)->acceptJson()->timeout(20)->connectTimeout(5);
        if ($this->isMock()) {
            $request = $request->stub([fn ($r) => $this->mock->respond($r)]);
        }

        return $request;
    }

    private function decode(Response $response): array
    {
        $body = $response->json();
        if ($response->failed() || isset($body['error'])) {
            throw GraphException::fromResponse($response->status(), is_array($body) ? $body : null);
        }

        return is_array($body) ? $body : [];
    }
}
