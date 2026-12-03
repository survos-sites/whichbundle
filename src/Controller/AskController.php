<?php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\ToolCallLog;
use App\Entity\ChatTurn;
use App\EventListener\RateLimitListener;
use App\Service\PackageEmbeddingService;
use Doctrine\ORM\EntityManagerInterface;
use League\CommonMark\CommonMarkConverter;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * A chat over the catalog: the agent (config/packages/ai.yaml, packages_chat) searches and reads
 * packages with the same tools as the MCP server, and answers from what they return. The session
 * holds the conversation id; the turns are kept in the cache for a week.
 */
final class AskController extends AbstractController
{
    private const CONVERSATION = 'packages_chat_id';
    public const MAX_QUESTION = 1000;
    private const UNAVAILABLE = 'The assistant is temporarily unavailable. Please try again.';

    public function __construct(
        #[Autowire(service: 'ai.agent.packages_chat')] private readonly AgentInterface $agent,
        private readonly ToolCallLog $log,
        private readonly RateLimitListener $limits,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $em,
        #[\SensitiveParameter] #[Autowire(env: 'default::ANTHROPIC_API_KEY')] private readonly ?string $chatKey = null,
        #[Autowire(env: 'default::PACKAGES_CHAT_MODEL')] private readonly ?string $chatModel = null,
        #[\SensitiveParameter] #[Autowire(env: 'default::OPENAI_API_KEY')] private readonly ?string $embedKey = null,
        #[Autowire(env: 'default::PACKAGE_EMBED_MODEL')] private readonly ?string $embedModel = null,
    ) {
    }

    #[Route('/ask', name: 'ask', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $turns = $this->turns($this->conversation($request));
        $history = [];
        foreach ($turns as $turn) {
            $history[] = ['role' => 'user', 'text' => $turn['question']];
            $history[] = ['role' => 'ai', 'text' => ($turn['failed'] ?? false) ? self::UNAVAILABLE : $turn['answer']];
        }

        return $this->render('ask/index.html.twig', [
            'turns' => $turns,
            'history' => $history,
            'transcript' => 'transcript' === $request->query->get('view'),
            'max_question' => self::MAX_QUESTION,
            'chatReady' => $this->chatReady(),
            'retention_days' => ChatTurn::RETENTION_DAYS,
            // Shown only in dev or to ROLE_ADMIN (see the template); never the keys themselves.
            'setup' => [
                'chat' => ['platform' => 'Anthropic', 'model' => $this->chatModel ?: '(PACKAGES_CHAT_MODEL not set)', 'env' => 'ANTHROPIC_API_KEY', 'keySet' => $this->chatReady()],
                'embedder' => ['platform' => 'OpenAI', 'model' => $this->embedModel ?: '(PACKAGE_EMBED_MODEL not set)', 'dimensions' => PackageEmbeddingService::DIMENSIONS, 'env' => 'OPENAI_API_KEY', 'keySet' => '' !== trim((string) $this->embedKey)],
            ],
        ]);
    }

    private function chatReady(): bool
    {
        return '' !== trim((string) $this->chatKey);
    }

    #[Route('/ask', name: 'ask_post', methods: ['POST'])]
    public function ask(Request $request): Response
    {
        if ('json' === $request->getContentTypeFormat()) {
            return $this->message($request);
        }
        if (!$this->isCsrfTokenValid('packages_ask', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Reload the page and try again.');
        }
        $question = trim(mb_substr((string) $request->request->get('question', ''), 0, self::MAX_QUESTION));
        if ('' !== $question && $this->chatReady()) {
            if ($limited = $this->limits->reserveQuestion($request)) {
                return $limited;
            }
            $newConversation = $request->request->getBoolean('new');
            if ($newConversation) {
                $request->getSession()->remove(self::CONVERSATION);
            }
            $this->answer($this->conversation($request), $question);
            if ($newConversation && 'transcript' !== $request->request->get('view')) {
                return $this->redirectToRoute('ask', status: Response::HTTP_SEE_OTHER);
            }
        }

        return $this->redirectToRoute('ask', ['view' => 'transcript', '_fragment' => 'latest']);
    }

    private function message(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('packages_ask', $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->json(['error' => 'Reload the page and try again.'], Response::HTTP_FORBIDDEN);
        }
        try {
            $messages = $request->toArray()['messages'] ?? null;
        } catch (JsonException) {
            return $this->json(['error' => 'Expected a JSON message.'], Response::HTTP_BAD_REQUEST);
        }
        $message = $messages[0] ?? null;
        $question = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        if (!is_array($messages) || count($messages) !== 1 || ($message['role'] ?? null) !== 'user'
            || '' === $question || mb_strlen($question) > self::MAX_QUESTION) {
            return $this->json(['error' => sprintf('Enter a question of 1–%d characters.', self::MAX_QUESTION)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->chatReady()) {
            return $this->json(['error' => self::UNAVAILABLE], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if ($limited = $this->limits->reserveQuestion($request)) {
            return $limited;
        }
        $turn = $this->answer($this->conversation($request), $question);
        return ($turn['failed'] ?? false)
            ? $this->json(['error' => self::UNAVAILABLE], Response::HTTP_SERVICE_UNAVAILABLE)
            : $this->json(['text' => $turn['answer']]);
    }

    #[Route('/ask/reset', name: 'ask_reset', methods: ['POST'])]
    public function reset(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('packages_reset', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Reload the page and try again.');
        }
        $request->getSession()->remove(self::CONVERSATION);

        return $this->redirectToRoute('ask');
    }

    /** @return array<string, mixed> the new turn */
    private function answer(Uuid $id, string $question): array
    {
        $turns = $this->turns($id);
        $messages = [];
        foreach (array_slice($turns, -6) as $turn) {
            $messages[] = Message::ofUser($turn['question']);
            $messages[] = Message::ofAssistant($turn['answer']);
        }
        $messages[] = Message::ofUser($question);

        $this->log->reset();
        $started = hrtime(true);
        try {
            $result = $this->agent->call(new MessageBag(...$messages))->getResult();
            // With thinking on, Anthropic answers in parts (thinking, then text); keep only the text.
            $answer = trim($result instanceof MultiPartResult ? $result->asText() : (string) $result->getContent());
            $turn = ['question' => $question, 'answer' => $answer, 'tools' => $this->log->calls()];
        } catch (\Throwable $e) {
            $this->logger->error('Catalog chat failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $turn = ['question' => $question, 'answer' => self::UNAVAILABLE, 'tools' => $this->log->calls(), 'failed' => true];
        }
        $this->save($id, $turn, (int) ((hrtime(true) - $started) / 1_000_000));
        $turn['html'] = (string) (new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]))->convert($turn['answer']);

        $turns[] = $turn;
        $this->cache->delete('packages_chat_turns_'.$id);
        $this->cache->get('packages_chat_turns_'.$id, static function (ItemInterface $item) use ($turns): array {
            $item->expiresAfter(7 * 86400);

            return $turns;
        });

        return $turn;
    }

    /**
     * Keep the turn (the page says so; app:chat:purge removes old ones). Saving must never cost
     * the visitor the answer, so a database failure is only logged.
     *
     * @param array<string, mixed> $turn
     */
    private function save(Uuid $conversation, array $turn, int $durationMs): void
    {
        try {
            $this->em->persist(new ChatTurn($conversation, $turn['question'], $turn['answer'], $turn['tools'],
                $turn['failed'] ?? false, $this->chatModel ?: null, $durationMs));
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->error('Could not save the chat turn: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    private function conversation(Request $request): Uuid
    {
        $session = $request->getSession();
        if (!$session->has(self::CONVERSATION)) {
            $session->set(self::CONVERSATION, Uuid::v7()->toRfc4122());
        }

        return Uuid::fromString($session->get(self::CONVERSATION));
    }

    /** @return list<array<string, mixed>> */
    private function turns(Uuid $id): array
    {
        return $this->cache->get('packages_chat_turns_'.$id, static fn (): array => []);
    }
}
