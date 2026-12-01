<?php

declare(strict_types=1);
namespace App\Service;

use App\Entity\Package;
use App\Message\PreparedSearchDocuments;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Survos\ElasticBundle\Outbox\ElasticOutbox;
use Survos\ElasticBundle\Service\AnalysisBuilder;
use Survos\SearchBundle\Adapter\AdapterProvider;
use Survos\SearchBundle\Registry\UxSearchRegistry;
use Survos\SearchBundle\Search\SearchProvider;
use Survos\SearchBundle\Service\ElasticIndexNameResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Local opt-in producer. Durable prepared messages live in WB until broker confirmation. */
final class SharedSearchPublisher
{
    public function __construct(private Connection $connection, private EntityManagerInterface $em,
        private ElasticOutbox $outbox, private UxSearchRegistry $registry, private SearchProvider $searches,
        private AdapterProvider $adapters, private ElasticIndexNameResolver $names, private AnalysisBuilder $analysis,
        private PropertyAccessorInterface $accessor, private MessageBusInterface $bus, private HttpClientInterface $http,
        #[Autowire('%env(bool:SHARED_ES_ENABLED)%')] private bool $enabled,
        #[Autowire('%env(ELASTICSEARCH_DSN)%')] private string $dsn) {}

    public function enabled(): bool { return $this->enabled; }

    private function definitions(): iterable
    {
        foreach ($this->registry->all() as $descriptor) {
            if ($descriptor->class !== Package::class) { continue; }
            $search = $this->searches->getSearch($descriptor->name)->create(['hitTemplate' => $descriptor->hitTemplate]);
            $adapter = $this->adapters->getAdapter($search->getAdapterName());
            $resolver = new OptionsResolver(); $adapter->configureParameters($resolver);
            $parameters = $resolver->resolve($search->getAdapterParameters());
            if ($parameters['sharedIndex'] ?? false) { continue; }
            $search->setResolvedAdapterParameters($parameters);
            $index = $this->names->uid($search);
            if (!str_starts_with($index, 'dev_tac_wb_')) { throw new \LogicException('Local shared indexing requires dev_tac_wb_* indexes.'); }
            yield [$index, $parameters];
        }
    }

    public function setup(): void
    {
        if (!$this->enabled) { throw new \LogicException('Enable SHARED_ES_ENABLED locally first.'); }
        $this->connection->executeStatement('CREATE SEQUENCE IF NOT EXISTS shared_es_revision');
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS shared_es_pending (revision bigint PRIMARY KEY, payload jsonb NOT NULL, created_at timestamptz NOT NULL DEFAULT now())');
        $this->outbox->install($this->connection, Package::class, 'package', 'id');
        foreach ($this->definitions() as [$index, $parameters]) {
            $properties = $this->analysis->applyTo($parameters['mappings'] ?? []);
            $properties['_survos_deleted'] = ['type' => 'boolean'];
            $filter = ['bool' => ['must_not' => [['term' => ['_survos_deleted' => true]]]]];
            // Separate generation from all production indexes. Existing definitions are never replaced.
            try { $this->es('GET', '_alias/'.$index); }
            catch (\Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface $e) {
                if ($e->getResponse()->getStatusCode() !== 404) { throw $e; }
                $this->es('PUT', $index.'_v1', ['mappings' => ['dynamic' => 'strict', 'properties' => $properties],
                    'settings' => $this->analysis->settings() + ['number_of_shards' => 1, 'number_of_replicas' => 0],
                    'aliases' => [$index => ['filter' => $filter, 'is_write_index' => true]]]);
            }
        }
    }

    public function seed(int $limit = 0): int
    {
        return $this->connection->executeStatement('INSERT INTO elastic_outbox (entity_class, entity_id) SELECT ?, id FROM package ORDER BY id'.($limit > 0 ? ' LIMIT '.(int) $limit : '').' ON CONFLICT DO NOTHING', [Package::class]);
    }

    public function pending(): array
    {
        return ['changes' => (int) $this->connection->fetchOne('SELECT count(*) FROM elastic_outbox'),
            'prepared' => (int) $this->connection->fetchOne('SELECT count(*) FROM shared_es_pending')];
    }

    public function publish(int $limit = 25): int
    {
        if (!$this->enabled || $this->connection->isTransactionActive()) { return 0; }
        if (!$this->connection->fetchOne('SELECT pg_try_advisory_lock(72681342)')) { return 0; }
        try {
            // First retry already-prepared batches unchanged; immutable revisions survive failures.
            $sent = $this->sendPending();
            $this->connection->transactional(function () use ($limit): void {
                $this->outbox->drain($this->connection, min(100, max(1, $limit)), function (string $class, array $ids): void {
                    if ($class !== Package::class) { throw new \LogicException('Unsupported outbox entity '.$class); }
                    $entities = $this->em->createQuery('SELECT p FROM App\\Entity\\Package p WHERE p.id IN (:ids)')
                        ->setParameter('ids', $ids)->setHint(Query::HINT_REFRESH, true)->getResult();
                    $byId = []; foreach ($entities as $entity) { $byId[(string) $entity->id] = $entity; }
                    foreach ($this->definitions() as [$index, $parameters]) {
                        $operations = []; $bytes = 0;
                        foreach ($ids as $id) {
                            $entity = $byId[$id] ?? null;
                            $op = ['id' => (string) $id, 'operation' => $entity === null ? 'delete' : 'index'];
                            if ($entity !== null) {
                                $mapper = $parameters['documentMapper'] ?? null;
                                if (is_callable($mapper)) { $doc = $mapper($entity); }
                                else {
                                    $doc = [];
                                    foreach ($parameters['sourceFields'] ?: $parameters['searchFields'] as $field) {
                                        $doc[$field] = $this->accessor->getValue($entity, $field);
                                    }
                                }
                                $op['document'] = array_map($this->normalize(...), $doc) + array_fill_keys(array_keys($parameters['mappings'] ?? []), null);
                            }
                            $size = strlen(json_encode($op, JSON_THROW_ON_ERROR));
                            if ($size > 4_500_000) { throw new \LengthException('Prepared document exceeds 4.5 MB: '.$id); }
                            if ($operations !== [] && $bytes + $size > 4_500_000) { $this->stage($index, $operations); $operations = []; $bytes = 0; }
                            $operations[] = $op; $bytes += $size;
                        }
                        if ($operations !== []) { $this->stage($index, $operations); }
                    }
                });
            });
            return $sent + $this->sendPending();
        } finally { $this->connection->executeStatement('SELECT pg_advisory_unlock(72681342)'); }
    }

    private function stage(string $index, array $operations): void
    {
        $revision = (int) $this->connection->fetchOne("SELECT nextval('shared_es_revision')");
        foreach ($operations as &$op) { $op['revision'] = $revision; } unset($op);
        $message = new PreparedSearchDocuments('wb', $index, $operations, bin2hex(random_bytes(16)));
        $this->connection->insert('shared_es_pending', ['revision' => $revision, 'payload' => json_encode($message, JSON_THROW_ON_ERROR)]);
    }

    private function sendPending(): int
    {
        $count = 0;
        foreach ($this->connection->fetchAllAssociative('SELECT revision, payload FROM shared_es_pending ORDER BY revision LIMIT 100') as $row) {
            $data = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
            $this->bus->dispatch(new PreparedSearchDocuments(...$data)); // transport waits for publisher confirm
            $this->connection->delete('shared_es_pending', ['revision' => $row['revision']]); ++$count;
        }
        return $count;
    }

    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
            is_array($value) => array_map($this->normalize(...), $value),
            default => $value,
        };
    }

    private function es(string $method, string $path, ?array $body = null): array
    {
        $parts = parse_url(str_replace(['elasticsearch+https://', 'elasticsearch://'], ['https://', 'http://'], $this->dsn));
        parse_str($parts['query'] ?? '', $query);
        $url = $parts['scheme'].'://'.$parts['host'].':'.($parts['port'] ?? 9200).'/'.$path;
        $options = ['timeout' => 20];
        if (!empty($query['api_key'])) { $options['headers']['Authorization'] = 'ApiKey '.$query['api_key']; }
        if (!empty($query['ca'])) { $options['cafile'] = $query['ca']; }
        if ($body !== null) { $options['json'] = $body; }
        return $this->http->request($method, $url, $options)->toArray();
    }
}
