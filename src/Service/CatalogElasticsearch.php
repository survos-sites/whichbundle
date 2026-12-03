<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Sends catalog requests with the credentials and trust settings from the search DSN. */
final readonly class CatalogElasticsearch
{
    public function __construct(
        private HttpClientInterface $http,
        #[\SensitiveParameter] #[Autowire(env: 'ELASTICSEARCH_DSN')] private string $dsn,
    ) {
    }

    /** @return array<string, mixed> */
    public function request(string $method, string $path, ?array $body = null, int $timeout = 10): array
    {
        $parts = parse_url($this->dsn);
        $scheme = match ($parts['scheme'] ?? null) {
            'elasticsearch+https', 'https' => 'https',
            'elasticsearch', 'elastic', 'http' => 'http',
            default => throw new \InvalidArgumentException('Unsupported Elasticsearch connection scheme.'),
        };
        if (empty($parts['host'])) {
            throw new \InvalidArgumentException('Missing Elasticsearch host.');
        }
        parse_str($parts['query'] ?? '', $query);
        $url = sprintf('%s://%s:%d%s/%s', $scheme, $parts['host'], $parts['port'] ?? 9200, rtrim($parts['path'] ?? '', '/'), ltrim($path, '/'));
        $options = ['timeout' => $timeout];
        if (!empty($query['api_key'])) {
            $options['headers']['Authorization'] = 'ApiKey '.$query['api_key'];
        } elseif (isset($parts['user'])) {
            $options['auth_basic'] = [rawurldecode($parts['user']), rawurldecode($parts['pass'] ?? '')];
        }
        if (!empty($query['ca'])) {
            $options['cafile'] = $query['ca'];
        }
        if (null !== $body) {
            $options['json'] = $body;
        }

        return $this->http->request($method, $url, $options)->toArray();
    }
}
