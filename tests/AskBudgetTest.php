<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AskBudgetTest extends WebTestCase
{
    public function testRejectedQuestionDoesNotSpendTheSharedModelBudget(): void
    {
        $client = self::createClient();
        $site = self::getContainer()->get('limiter.ask_site')->create('site');
        $remaining = $site->consume(0)->getRemainingTokens();

        $client->jsonRequest('POST', '/ask', ['messages' => [['role' => 'user', 'text' => 'Which bundle?']]]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($remaining, $site->consume(0)->getRemainingTokens());
    }
}
