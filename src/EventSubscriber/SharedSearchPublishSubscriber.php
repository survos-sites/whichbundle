<?php

declare(strict_types=1);
namespace App\EventSubscriber;
use App\Service\SharedSearchPublisher;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/** Publish after committed app work, without keeping an app-specific ES consumer alive. */
final readonly class SharedSearchPublishSubscriber implements EventSubscriberInterface
{
    public function __construct(private SharedSearchPublisher $publisher, private LoggerInterface $logger) {}
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'publish', ConsoleEvents::TERMINATE => 'publish', WorkerMessageHandledEvent::class => 'publish'];
    }
    public function publish(): void
    {
        if (!$this->publisher->enabled()) { return; }
        try { $this->publisher->publish(); }
        catch (\Throwable $e) { $this->logger->warning('Shared ES publication pending; retained in database.', ['error_type' => $e::class]); }
    }
}
