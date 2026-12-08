<?php

namespace PhpSpec\Symfony;

use PhpSpec\Browser\Browser;
use PhpSpec\Browser\Response;

/**
 * Puts the Symfony kernel behind phpspec's visit()/get()/post()/...: requests run in process, so services replaced in
 * the container answer them.
 *
 * Options, beside phpspec's json, body and headers: query (added to the URL's query string, whatever the method),
 * parameters (form fields, or query fields of a GET), files, and server (raw $_SERVER keys such as REMOTE_ADDR).
 */
final readonly class InProcessBrowser implements Browser
{
    public function __construct(private App $app) {}

    public function request(string $method, string $url, array $options = []): Response
    {
        $server = $options['server'] ?? [];
        foreach ($options['headers'] ?? [] as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
        }

        $content = $options['body'] ?? null;
        if (array_key_exists('json', $options)) {
            $content = json_encode($options['json'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $server['CONTENT_TYPE'] ??= 'application/json';
            $server['HTTP_ACCEPT'] ??= 'application/json';
        }

        if (isset($options['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['query']);
        }

        $client = $this->app->beforeRequest();
        $client->request($method, $url, $options['parameters'] ?? [], $options['files'] ?? [], $server, $content);
        $symfony = $client->getResponse();

        $headers = [];
        foreach ($symfony->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        $response = new Response($symfony->getStatusCode(), (string) $symfony->getContent(), $headers);
        if (isset($options['callback'])) {
            ($options['callback'])($method, $url, $response->status, $response->body, $headers);
        }

        return $response;
    }
}
