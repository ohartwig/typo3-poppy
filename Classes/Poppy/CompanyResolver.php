<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Poppy;

use Koh\Poppy\Client\ListClientPolicy;
use Koh\Poppy\Discovery\PoppyDocument;
use Koh\Poppy\Discovery\Scope;
use Koh\Poppy\Dpop\NonceSource;
use Koh\Poppy\Http\JsonFetcher;
use Koh\Poppy\Http\Url;
use Koh\Poppy\PoppyServer;
use Koh\Poppy\Replay\ReplayGuard;
use Koh\Poppy\Server\Endpoints;
use Koh\Poppy\Server\RateLimiter;
use Koh\Poppy\Server\Scopes;
use Koh\Poppy\Server\ServerConfiguration;
use Koh\Poppy\Server\Storage\PoppyStorage;
use Koh\Poppy\Tasks\Alternative;
use Koh\Poppy\Tasks\TaskCoverage;
use Koh\Poppy\Typo3\Configuration\SiteSettings;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The Company of a site. One issuer per site — https://{site host}/poppy —
 * because a TYPO3 installation often hosts sites of different owners, and an
 * issuer must never stand for more than one of them (Poppy 1.0, 3.2).
 *
 * The configuration follows from what is enabled: no server, no `auth`; no
 * login page, no sign-in (`auth.disabled`). A TYPO3 website cannot apply
 * OAuth scopes, so with browser join and sign-in the site offers
 * `poppy:browser-sign-in` as the website user's full access and sets
 * `web.unscoped` — or, with that setting off, applies one write scope to
 * everything but GET and HEAD and describes the scope as adding nothing. A site whose base is not an HTTPS URL on a host of
 * its own — a relative base, a development host on http — declares the
 * website alone, because an issuer must be an HTTPS URL.
 */
final class CompanyResolver
{
    public const ISSUER_PATH = '/poppy';

    /** @var array<string, PoppyServer> */
    private array $servers = [];

    public function __construct(
        private readonly PoppyStorage $storage,
        private readonly ReplayGuard $replayGuard,
        private readonly JsonFetcher $fetcher,
        private readonly ClockInterface $clock,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly RateLimiter $rateLimiter,
        private readonly NonceSource $nonces,
    ) {}

    public function resolve(Site $site): ?Company
    {
        $settings = SiteSettings::fromSite($site);
        if (!$settings->enabled) {
            return null;
        }

        $base = rtrim((string) $site->getBase(), '/');
        $domain = (string) Url::host($base);
        if ($domain === '') {
            return null;
        }

        $issuer = $base . self::ISSUER_PATH;
        $path = (string) parse_url($base, PHP_URL_PATH);
        if (!$settings->server || !Url::isHttps($issuer) || $path !== '' || parse_url($base, PHP_URL_PORT) !== null) {
            // A site below a path or on a port shares its host with others, and
            // the issuer would not be the site's alone.
            return new Company($site, $settings, $base, $domain, new PoppyDocument($settings->organizationName, $domain), null, null, null);
        }

        $scopes = [];
        foreach ($settings->scopes as $name => $description) {
            if ($name !== Scopes::BROWSER_SIGN_IN && Scopes::isValid($name)) {
                $scopes[] = new Scope($name, $description);
            }
        }
        $unscoped = $settings->webUnscoped || $settings->writeScope === '';
        if ($settings->browserSession && ($settings->directSignIn || $settings->deviceSignIn)) {
            $scopes[] = $unscoped
                ? new Scope(Scopes::BROWSER_SIGN_IN, 'Use this website signed in, and see and do anything your account can do there.', Scope::CHANGES_IRREVERSIBLE, true)
                : new Scope(Scopes::BROWSER_SIGN_IN, 'Use this website signed in, with the other access you approve. Adds nothing beyond it.');
        }
        $signIn = $scopes !== [];

        $configuration = new ServerConfiguration(
            $issuer,
            [$domain],
            Endpoints::below($issuer),
            $scopes,
            directSignIn: $signIn && $settings->directSignIn,
            deviceSignIn: $signIn && $settings->deviceSignIn,
            accessTokenTtl: $settings->accessTokenTtl,
            refreshTokenTtl: $settings->refreshTokenTtl > 0 ? $settings->refreshTokenTtl : null,
        );

        $key = $issuer . '|' . md5(serialize($settings));
        $server = $this->servers[$key] ??= new PoppyServer(
            $configuration,
            $this->storage,
            $this->replayGuard,
            new ListClientPolicy($settings->allowClients, $settings->blockClients),
            $this->fetcher,
            $this->clock,
            $this->responseFactory,
            $this->streamFactory,
            $this->rateLimiter,
            $settings->dpopNonces ? $this->nonces : null,
        );

        $browserSession = $settings->browserSession ? $issuer . '/browser-session' : null;
        $feedback = $settings->feedback ? $issuer . '/feedback' : null;
        $excluded = array_map(static fn(?string $instead): ?Alternative => $instead !== null ? new Alternative($instead) : null, $settings->excludedTasks);
        $coverage = $feedback !== null || $excluded !== [] ? new TaskCoverage($excluded, $feedback) : null;
        $tasks = $coverage !== null ? $issuer . '/tasks' : null;

        return new Company(
            $site,
            $settings,
            $base,
            $domain,
            new PoppyDocument(
                $settings->organizationName,
                $domain,
                $configuration,
                browserSessionEndpoint: $browserSession,
                tasksEndpoint: $tasks,
                webUnscoped: $browserSession !== null && $configuration->offersSignIn() && $unscoped,
            ),
            $server,
            $browserSession,
            $feedback,
            $tasks,
            $coverage,
        );
    }
}
