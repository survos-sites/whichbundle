<?php

declare(strict_types=1);
namespace App\Message;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(transport: 'shared_elastic', serializedTypeName: 'survos.elastic.bulk.v1')]
final readonly class PreparedSearchDocuments
{
    public function __construct(public string $producer, public string $index, public array $operations, public string $messageId) {}
}
