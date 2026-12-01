<?php

declare(strict_types=1);
namespace App\Command;
use App\Service\SharedSearchPublisher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:search:publish', 'Prepare committed changes and publish to the shared indexing service')]
final readonly class SharedSearchCommand
{
    public function __construct(private SharedSearchPublisher $publisher) {}
    public function __invoke(SymfonyStyle $io, #[Option] bool $setup = false, #[Option] bool $seed = false,
        #[Option] bool $all = false, #[Option] int $limit = 25): int
    {
        if (!$this->publisher->enabled()) { $io->error('SHARED_ES_ENABLED is off.'); return 1; }
        if ($setup) { $this->publisher->setup(); }
        if ($seed) { $io->text('Queued '.$this->publisher->seed($all ? 0 : $limit).' source rows.'); }
        $sent = 0;
        do { $count = $this->publisher->publish($limit); $sent += $count; } while ($all && $count > 0);
        $io->success('Published '.$sent.' prepared batches.');
        $io->text(json_encode($this->publisher->pending()));
        return 0;
    }
}
