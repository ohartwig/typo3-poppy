<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Http;

use Koh\Poppy\Server\BrowserCookie;
use Koh\Poppy\Typo3\Poppy\CompanyResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * The website's view of a Personal Agent's browser (Poppy 1.0, section 6).
 *
 * After a signed-in join, the site handles the browser as the website user
 * the join authorized, for this request only: no TYPO3 session is created, so
 * nothing outlives the Session, and a sign-out takes effect on the next
 * request. A signed-out join leaves the browser's own TYPO3 login alone; the
 * login cookie of a signed-in join was cleared when it joined.
 *
 * With `web.unscoped` off and a write scope configured, a browser signed in
 * without that scope may look but not change anything: requests other than
 * GET and HEAD are answered 403, naming the missing scope.
 */
final readonly class BrowserSessionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CompanyResolver $companies,
        private BrowserCookie $cookie,
        private Context $context,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $value = $request->getCookieParams()[EndpointsMiddleware::COOKIE] ?? null;
        $site = $request->getAttribute('site');
        $frontendUser = $request->getAttribute('frontend.user');
        if (!is_string($value) || !$site instanceof Site || !$frontendUser instanceof FrontendUserAuthentication) {
            return $handler->handle($request);
        }

        $company = $this->companies->resolve($site);
        $sessionId = $this->cookie->sessionId($value);
        if ($company?->server === null || $company->browserSessionEndpoint === null || $sessionId === null) {
            return $handler->handle($request);
        }

        $joined = $company->server->browserSessions($company->browserSessionEndpoint)->current($sessionId);
        $accountId = $joined?->accountId;
        $record = $accountId !== null && ctype_digit($accountId) ? $frontendUser->getRawUserByUid((int) $accountId) : null;
        if (!is_array($record)) {
            return $handler->handle($request);
        }

        $frontendUser->user = $record;
        $frontendUser->fetchGroupData($request);
        $this->context->setAspect('frontend.user', $frontendUser->createUserAspect());

        $settings = $company->settings;
        if (!$settings->webUnscoped && $settings->writeScope !== ''
            && !in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && !$joined->hasScope($settings->writeScope)) {
            return new HtmlResponse('This Personal Agent was not given this access. Missing scope: ' . htmlspecialchars($settings->writeScope), 403);
        }

        return $handler->handle($request);
    }
}
