<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Rate limits for the public endpoints (config/packages/rate_limiter.yaml): asking a question
 * (POST /ask) and the MCP server (/mcp). Runs after routing, so it keys on route names.
 */
final readonly class RateLimitListener
{
    public function __construct(
        #[Autowire(service: 'limiter.ask_visitor')] private RateLimiterFactoryInterface $askVisitor,
        #[Autowire(service: 'limiter.ask_site')] private RateLimiterFactoryInterface $askSite,
        #[Autowire(service: 'limiter.mcp_visitor')] private RateLimiterFactoryInterface $mcpVisitor,
        private UrlGeneratorInterface $urls,
    ) {
    }

    #[AsEventListener(priority: 16)]
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $limit = match ($request->attributes->get('_route')) {
            'ask_post' => $this->askVisitor->create(self::visitor($request))->consume(),
            '_mcp_endpoint_packages' => 'OPTIONS' === $request->getMethod() ? null
                : $this->mcpVisitor->create(self::visitor($request))->consume(),
            default => null,
        };
        if (null !== $limit && !$limit->isAccepted()) {
            $event->setResponse($this->rejectedResponse($request, $limit));
        }
    }

    /** Charge the shared budget only when the controller is ready to call the agent. */
    public function reserveQuestion(Request $request): ?Response
    {
        $limit = $this->askSite->create('site')->consume();

        return $limit->isAccepted() ? null : $this->rejectedResponse($request, $limit);
    }

    private function rejectedResponse(Request $request, RateLimit $limit): Response
    {
        $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());
        $message = sprintf('Too many questions right now. Please try again in %s.', $retry < 120 ? $retry.' seconds' : (int) ceil($retry / 60).' minutes');
        if ('ask_post' === $request->attributes->get('_route') && 'json' === $request->getContentTypeFormat()) {
            return new JsonResponse(['error' => $message], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) $retry]);
        }
        if ('ask_post' === $request->attributes->get('_route') && $request->hasSession() && ($session = $request->getSession()) instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $message);
            return new RedirectResponse($this->urls->generate('ask', ['view' => 'transcript']));
        }
        return new Response(
            str_replace('questions', 'requests', $message),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retry, 'Content-Type' => 'text/plain; charset=utf-8'],
        );
    }

    /**
     * Behind Cloudflare and Dokku's nginx, getClientIp() is a Cloudflare edge address, so prefer
     * the visitor address Cloudflare sends. A client reaching the origin directly can set that
     * header to pick its bucket; the site-wide /ask cap still holds.
     */
    private static function visitor(Request $request): string
    {
        return $request->headers->get('CF-Connecting-IP') ?: ($request->getClientIp() ?? 'unknown');
    }
}
