<?php

declare(strict_types=1);

namespace App\Controller;

use Survos\DocBundle\Attribute\Screenshot;
use Survos\SearchBundle\Search\SearchProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Browser search over the Elasticsearch package index, via search-bundle's /instant-search. */
final class SearchController extends AbstractController
{
    private const string SEARCH = 'app_package';

    private const array FACETS = [
        'symfonyVersions' => 'Symfony',
        'phpVersions' => 'PHP',
        'places' => 'Status',
        'vendor' => 'Vendor',
        'sourceType' => 'Source',
    ];

    /** Facets with more values than one list shows: their search box asks the server. */
    private const array SEARCHABLE_FACETS = ['vendor'];

    #[Screenshot('search', caption: 'Faceted search', wait: '.ais-Hits, .hits, [data-controller]')]
    #[Route('/search', name: 'app_search', methods: ['GET'])]
    public function index(
        SearchProvider $provider,
        HttpClientInterface $http,
        #[Autowire(env: 'ELASTICSEARCH_DSN')] string $dsn,
        #[Autowire(env: 'SEARCH_INDEX_PREFIX')] string $prefix,
    ): Response {
        $search = $provider->getSearch(self::SEARCH)->create();
        $available = array_map(static fn ($facet) => $facet->getProperty(), $search->getFacets());
        $sorts = array_map(static fn ($sort) => ['value' => self::SEARCH.'::'.$sort->getKey(), 'label' => $sort->getLabel()], $search->getAvailableSorts());

        return $this->render('search/index.html.twig', [
            'name' => self::SEARCH,
            'templateVersion' => substr(hash_file('sha256', $this->getParameter('kernel.project_dir').'/templates/search/package.browser.twig'), 0, 12),
            'facets' => array_intersect_key(self::FACETS, array_flip($available)),
            'sorts' => $sorts,
            'searchableFacets' => self::SEARCHABLE_FACETS,
            'indexProblem' => $this->indexProblem($http, $dsn, $prefix.'package'),
        ]);
    }

    #[Screenshot('semantic-search', caption: 'Search by meaning')]
    #[Route('/semantic-search', name: 'app_semantic_search', methods: ['GET'])]
    public function semantic(): Response
    {
        return $this->render('search/semantic.html.twig');
    }

    #[Route('/search-template/package', name: 'app_search_template', methods: ['GET'])]
    public function template(): Response
    {
        // Twig source, rendered per hit in the browser by twig-browser.
        return new Response(
            file_get_contents($this->getParameter('kernel.project_dir').'/templates/search/package.browser.twig'),
            200,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=300'],
        );
    }

    /** Why search cannot work (null when the index is there), so the page can say what to run. */
    private function indexProblem(HttpClientInterface $http, string $dsn, string $alias): ?string
    {
        $parts = parse_url($dsn);
        if (!is_array($parts) || !isset($parts['host'])) {
            return 'unreachable';
        }
        $scheme = ($parts['scheme'] ?? '') === 'elasticsearch+https' ? 'https' : 'http';
        $base = sprintf('%s://%s:%d', $scheme, $parts['host'], $parts['port'] ?? 9200);
        parse_str($parts['query'] ?? '', $query);
        $options = ['timeout' => 2];
        if (!empty($query['ca'])) {
            $options['cafile'] = $query['ca'];
        }
        if (!empty($query['api_key'])) {
            $options['headers']['Authorization'] = 'ApiKey '.$query['api_key'];
        } elseif (isset($parts['user'])) {
            $options['auth_basic'] = [rawurldecode($parts['user']), rawurldecode($parts['pass'] ?? '')];
        }
        try {
            $status = $http->request('HEAD', $base.'/'.$alias, $options)->getStatusCode();
        } catch (\Throwable) {
            return 'unreachable';
        }

        return match ($status) {
            200 => null,
            404 => 'missing',
            default => 'unreachable',
        };
    }
}
