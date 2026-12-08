<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Http;

use Koh\Poppy\Discovery\AuthorizationServerMetadata;
use Koh\Poppy\Discovery\ProtectedResourceMetadata;
use Koh\Poppy\Exception\PoppyError;
use Koh\Poppy\Feedback\FeedbackSink;
use Koh\Poppy\Server\BrowserCookie;
use Koh\Poppy\Server\BrowserSessions;
use Koh\Poppy\Typo3\Poppy\Company;
use Koh\Poppy\Typo3\Poppy\CompanyResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The documents and the machine-facing endpoints of Poppy 1.0:
 * `/.well-known/poppy.json`, the protected resource and issuer metadata, and
 * token, revocation, device authorization, tasks, feedback and browser join
 * under /poppy.
 *
 * Runs right after the site is known and before the frontend user is: none of
 * these keeps a TYPO3 session or sets a TYPO3 cookie, and a Personal Agent's
 * request should cost no session lookup.
 */
final readonly class EndpointsMiddleware implements MiddlewareInterface
{
    public const COOKIE = '__Host-koh_poppy_browser';

    private const DOCUMENT_MAX_AGE = 300;

    public function __construct(
        private CompanyResolver $companies,
        private FeedbackSink $feedback,
        private BrowserCookie $cookie,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path !== '/.well-known/poppy.json' && $path !== ProtectedResourceMetadata::WELL_KNOWN && !str_starts_with($path, '/.well-known/oauth-authorization-server/') && !str_starts_with($path, CompanyResolver::ISSUER_PATH . '/')) {
            return $handler->handle($request);
        }

        $site = $request->getAttribute('site');
        $company = $site instanceof Site ? $this->companies->resolve($site) : null;
        if ($company === null) {
            return $handler->handle($request);
        }

        if ($path === '/.well-known/poppy.json') {
            return $this->document($company->document->toArray());
        }

        $server = $company->server;
        if ($server === null) {
            return $handler->handle($request);
        }

        if ($path === ProtectedResourceMetadata::WELL_KNOWN) {
            return $this->document($server->protectedResourceMetadata($company->domain));
        }
        if ($path === AuthorizationServerMetadata::path($server->configuration->issuer)) {
            return $this->document($server->metadata());
        }

        return match ($request->getMethod() . ' ' . $path) {
            'POST /poppy/token' => $server->tokenEndpoint()->handle($request),
            'POST /poppy/revoke' => $server->revocationEndpoint()->handle($request),
            'POST /poppy/device_authorization' => $server->deviceAuthorizationEndpoint()->handle($request),
            'GET /poppy/tasks', 'HEAD /poppy/tasks' => $company->taskCoverage !== null
                ? $server->tasksEndpoint($company->taskCoverage)->handle($request)
                : $handler->handle($request),
            'POST /poppy/feedback' => $company->feedbackEndpoint !== null
                ? $server->feedbackEndpoint($company->feedbackEndpoint, $this->feedback)->handle($request)
                : $handler->handle($request),
            'GET /poppy/browser-session' => $company->browserSessionEndpoint !== null
                ? $server->browserSessions($company->browserSessionEndpoint)->page($request)
                : $handler->handle($request),
            'POST /poppy/browser-session' => $this->browserSession($request, $company),
            'POST /poppy/browser-session/authorize' => $company->browserSessionEndpoint !== null
                ? $server->browserSessions($company->browserSessionEndpoint)->authorize($request)
                : $handler->handle($request),
            default => $handler->handle($request),
        };
    }

    /**
     * `POST {web.browser_session_endpoint}` (section 6, step 3): the agent's
     * browser submits the code its agent authorized and gets the site's own
     * cookie for the join, then a 303 to the home page. After a signed-in
     * join the TYPO3 login cookie is cleared, so the browser is signed out —
     * not back in its earlier login — when the join's sign-in ends.
     */
    private function browserSession(ServerRequestInterface $request, Company $company): ResponseInterface
    {
        if ($company->server === null || $company->browserSessionEndpoint === null) {
            return new HtmlResponse('', 404);
        }

        try {
            $joined = $company->server->browserSessions($company->browserSessionEndpoint)->submit($request);
        } catch (PoppyError $error) {
            return new HtmlResponse('<!doctype html><title>Poppy</title><p>' . htmlspecialchars($error->getMessage()) . '</p>', 400, ['Cache-Control' => 'no-store']);
        }

        $cookie = sprintf(
            '%s=%s; Expires=%s; Path=/; Secure; HttpOnly; SameSite=Lax',
            self::COOKIE,
            rawurlencode($this->cookie->value($joined->joinId)),
            gmdate('D, d M Y H:i:s \G\M\T', $joined->expiresAt->getTimestamp()),
        );

        $response = (new RedirectResponse($company->url('/'), 303))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Set-Cookie', BrowserSessions::clearJoinCookie())
            ->withAddedHeader('Set-Cookie', $cookie);
        if ($joined->isSignedIn()) {
            $response = $response->withAddedHeader('Set-Cookie', self::loginCookieName() . '=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax');
        }

        return $response;
    }

    private static function loginCookieName(): string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $frontend = is_array($configuration) ? ($configuration['FE'] ?? null) : null;
        $name = is_array($frontend) ? ($frontend['cookieName'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : 'fe_typo_user';
    }

    /** @param array<string, mixed> $data */
    private function document(array $data): ResponseInterface
    {
        return new JsonResponse($data, 200, [
            'Cache-Control' => 'public, max-age=' . self::DOCUMENT_MAX_AGE,
            'Access-Control-Allow-Origin' => '*',
            'X-Content-Type-Options' => 'nosniff',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
