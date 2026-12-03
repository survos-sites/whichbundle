<?php

declare(strict_types=1);

namespace App\Tests;

use App\Catalog\PackageFinder;
use App\Mcp\PackageTools;
use App\Service\CatalogElasticsearch;
use App\Service\PackageEmbeddingService;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CatalogElasticsearchTest extends KernelTestCase
{
    public function testSearchUsesTlsAndKeepsCredentialsOutOfTheUrl(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://node:9200/packages_package/_search', $url);
            self::assertContains('Authorization: ApiKey mock+/=', $options['headers']);
            self::assertSame('/test/ca.crt', $options['cafile']);
            self::assertSame('{"size":3}', $options['body']);

            return new MockResponse('{"hits":{"hits":[]}}');
        });
        $client = new CatalogElasticsearch($http, 'elasticsearch+https://node:9200?api_key=mock%2B%2F%3D&ca=/test/ca.crt');
        self::assertSame(['hits' => ['hits' => []]], $client->request('POST', 'packages_package/_search', ['size' => 3]));
    }

    public function testSearchFailuresDoNotReturnConnectionDetailsToMcpClients(): void
    {
        self::bootKernel();
        $http = new MockHttpClient(static fn () => throw new \RuntimeException('Private connection details'));
        $finder = new PackageFinder($http, self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(PackageEmbeddingService::class), self::getContainer()->get(UrlGeneratorInterface::class),
            new NullLogger(), new CatalogElasticsearch($http, 'elasticsearch://localhost'), 'packages_');

        try {
            (new PackageTools($finder))->find('Doctrine category tree');
            self::fail('Expected a tool error');
        } catch (ToolCallException $e) {
            self::assertSame('The catalog search (Elasticsearch) is unavailable right now. Try search_packagist.', $e->getMessage());
        }
    }
}
