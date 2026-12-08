<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Tests\Functional;

use Koh\Poppy\Jose\Base64Url;
use Koh\Poppy\Server\Model\AccessToken;
use Koh\Poppy\Server\Model\RefreshToken;
use Koh\Poppy\Server\Model\TokenType;
use Koh\Poppy\Server\Model\Session;
use Koh\Poppy\Server\Storage\PoppyStorage;
use Koh\Poppy\Typo3\Http\EndpointsMiddleware;
use Koh\Poppy\Typo3\Http\PageView;
use Koh\Poppy\Typo3\Http\PagesMiddleware;
use Koh\Poppy\Typo3\Tests\Functional\Support\PersonalAgent;
use Koh\Poppy\Typo3\Tests\Functional\Support\TestDoubles;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The extension inside a real TYPO3: site sets, the middleware stack, the
 * database. Personal Agents' documents come from TestDoubles; nothing else is
 * replaced.
 */
final class PoppyTest extends FunctionalTestCase
{
    private const BASE = 'https://acme.example';

    private const ISSUER = 'https://acme.example/poppy';

    protected array $testExtensionsToLoad = [
        'koh/typo3-poppy',
        __DIR__ . '/Fixtures/Extensions/poppy_test',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => 'f00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeed'],
    ];

    private PersonalAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/fe_users.csv');
        TestDoubles::reset();
        $this->agent = new PersonalAgent();
        \assert(TestDoubles::$http !== null);
        $this->agent->publish(TestDoubles::$http);
    }

    #[Test]
    public function aSiteWithTheSetPublishesItsDocumentAndIssuerMetadata(): void
    {
        $this->writeSite(['poppy.organizationName' => 'ACME']);

        $document = $this->json($this->fetch('/.well-known/poppy.json'));
        self::assertSame('1.0', $document['protocol_version']);
        self::assertSame(['name' => 'ACME', 'domain' => 'acme.example'], $document['organization']);
        self::assertSame(['issuer' => self::ISSUER, 'disabled' => true], $document['auth'], 'no login page, no sign-in');
        self::assertSame(['browser_session_endpoint' => self::ISSUER . '/browser-session'], $document['web']);
        self::assertSame(['endpoint' => self::ISSUER . '/tasks'], $document['tasks']);
        self::assertArrayNotHasKey('feedback', $document);

        self::assertSame(['resource' => self::BASE, 'authorization_servers' => [self::ISSUER]], $this->json($this->fetch('/.well-known/oauth-protected-resource')));

        $metadata = $this->json($this->fetch('/.well-known/oauth-authorization-server/poppy'));
        self::assertSame(self::ISSUER, $metadata['issuer']);
        self::assertSame([self::BASE], $metadata['protected_resources']);
        self::assertArrayNotHasKey('poppy_domains', $metadata);
        self::assertArrayNotHasKey('authorization_endpoint', $metadata);

        $tasks = $this->json($this->fetch('/poppy/tasks'));
        self::assertSame(['feedback' => ['endpoint' => self::ISSUER . '/feedback']], $tasks);
    }

    #[Test]
    public function signInIsOfferedOnlyWithALoginPage(): void
    {
        $this->writeSite(['poppy.loginPage' => 2, 'poppy.signIn.device' => true, 'poppy.scopes' => ['bookings: See and change your bookings'], 'poppy.excludedTasks' => ['Cancel a contract: By letter only']]);

        $document = $this->json($this->fetch('/.well-known/poppy.json'));
        $auth = $document['auth'];
        self::assertIsArray($auth);
        self::assertSame(self::ISSUER, $auth['issuer']);
        self::assertArrayNotHasKey('disabled', $auth);
        self::assertSame(['bookings', 'poppy:browser-sign-in'], array_keys((array) $auth['scopes']));
        self::assertSame(['changes' => 'irreversible', 'personal_data' => true], ((array) $auth['scope_hints'])['poppy:browser-sign-in'] ?? null);
        self::assertSame(['browser_session_endpoint' => self::ISSUER . '/browser-session', 'unscoped' => true], $document['web'], 'a TYPO3 website cannot apply scopes');

        $metadata = $this->json($this->fetch('/.well-known/oauth-authorization-server/poppy'));
        self::assertSame(['refresh_token', 'authorization_code', 'urn:ietf:params:oauth:grant-type:device_code'], $metadata['grant_types_supported']);

        self::assertSame([['task' => 'Cancel a contract', 'alternative' => ['instructions' => 'By letter only']]], $this->json($this->fetch('/poppy/tasks'))['excluded_tasks']);
    }

    #[Test]
    public function withoutTheServerTheWebsiteAloneIsDeclared(): void
    {
        $this->writeSite(['poppy.server' => false]);

        $document = $this->json($this->fetch('/.well-known/poppy.json'));
        self::assertArrayNotHasKey('auth', $document);
        self::assertSame([], $document['web']);
    }

    #[Test]
    public function aSessionStartsWithTheFirstVerifiedRequest(): void
    {
        $this->writeSite();

        $response = $this->sessionPost('/poppy/feedback', '{"task":"Book a meeting room","description":"No booking form."}');

        self::assertSame(202, $response->getStatusCode(), (string) $response->getBody());
        self::assertNotNull($this->service(PoppyStorage::class)->findSession(Session::keyFor($this->agent->clientId, PersonalAgent::SID, PersonalAgent::USER)));
    }

    #[Test]
    public function aReplayedSessionJwtIsRefusedThroughTheDatabase(): void
    {
        $this->writeSite();
        $jwt = $this->agent->sessionJwt('POST', self::ISSUER . '/feedback', self::ISSUER, $this->now());

        self::assertSame(202, $this->sessionPost('/poppy/feedback', '{"task":"t","description":"d"}', $jwt)->getStatusCode());
        $replay = $this->sessionPost('/poppy/feedback', '{"task":"t","description":"d"}', $jwt);
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_session', $this->json($replay)['error']);

        $old = $this->sessionPost('/poppy/feedback', '{"task":"t","description":"d"}', version: '0.2');
        self::assertSame('version_unsupported', $this->json($old)['error']);
    }

    #[Test]
    public function feedbackIsStoredWithTheSessionHeader(): void
    {
        $this->writeSite();

        self::assertSame(202, $this->sessionPost('/poppy/feedback', '{"task":"Book a meeting room","description":"No booking form."}')->getStatusCode());
        self::assertSame('Book a meeting room', $this->getConnectionPool()->getConnectionForTable('tx_kohpoppy_feedback')->fetchOne('SELECT task FROM tx_kohpoppy_feedback'));
    }

    #[Test]
    public function aBrowserJoinsItsSessionWithAOneTimeCode(): void
    {
        $this->writeSite();

        [$code, $binding] = $this->loadJoinPage();
        self::assertSame(204, $this->sessionPost('/poppy/browser-session/authorize', json_encode(['code' => $code], JSON_THROW_ON_ERROR))->getStatusCode());
        $response = $this->submitJoin($code, $binding);

        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(self::BASE . '/', $response->getHeaderLine('Location'));
        $cookies = $response->getHeader('Set-Cookie');
        self::assertContains('__Host-poppy_join=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Strict', $cookies);
        self::assertCount(1, array_filter($cookies, static fn(string $cookie): bool => str_starts_with($cookie, EndpointsMiddleware::COOKIE . '=') && str_contains($cookie, 'Secure; HttpOnly; SameSite=Lax')));
        self::assertCount(0, array_filter($cookies, static fn(string $cookie): bool => str_starts_with($cookie, 'fe_typo_user=')), 'a signed-out join leaves the browser\'s login alone');

        $again = $this->submitJoin($code, $binding);
        self::assertSame(400, $again->getStatusCode(), 'a code is used once');
        self::assertSame([], $again->getHeader('Set-Cookie'));

        [$other, $otherBinding] = $this->loadJoinPage();
        $this->sessionPost('/poppy/browser-session/authorize', json_encode(['code' => $other], JSON_THROW_ON_ERROR));
        self::assertSame(400, $this->submitJoin($other, $binding)->getStatusCode(), 'a code loaded in another browser');
        self::assertNotSame('', $otherBinding);
    }

    #[Test]
    public function theAgentsBrowserIsTheJoinsWebsiteUserAndNothingMore(): void
    {
        $this->writeSite(['poppy.loginPage' => 2]);
        $storage = $this->service(PoppyStorage::class);

        // A signed-out join: a visitor.
        $cookie = $this->join(null);
        self::assertSame(['loggedIn' => false, 'id' => 0], $this->whoAmI($cookie));

        // A signed-in join with poppy:browser-sign-in: the website user.
        $storage->saveRefreshToken(new RefreshToken('rt_1', hash('sha256', 'prt_x'), $this->agent->clientId, '7', ['poppy:browser-sign-in'], $this->now()));
        $storage->saveAccessToken(new AccessToken(hash('sha256', 'pat_browser'), $this->agent->clientId, '7', 'rt_1', TokenType::DPoP, $this->agent->dpopKey->thumbprint(), null, ['poppy:browser-sign-in'], $this->now(), $this->now()->modify('+1 hour')));
        $setCookies = [];
        $signedIn = $this->join('pat_browser', $setCookies);
        self::assertSame(['loggedIn' => true, 'id' => 7], $this->whoAmI($signedIn));
        self::assertSame(200, $this->whoAmIResponse($signedIn, 'POST')->getStatusCode(), 'web.unscoped: the website user\'s full access');
        self::assertCount(1, array_filter($setCookies, static fn(string $c): bool => str_starts_with($c, 'fe_typo_user=;')), 'the login cookie is cleared, so no earlier login comes back');

        // A token without poppy:browser-sign-in cannot sign the browser in.
        $storage->saveAccessToken(new AccessToken(hash('sha256', 'pat_narrow'), $this->agent->clientId, '7', 'rt_1', TokenType::DPoP, $this->agent->dpopKey->thumbprint(), null, [], $this->now(), $this->now()->modify('+1 hour')));
        [$code] = $this->loadJoinPage();
        $refused = $this->sessionPost('/poppy/browser-session/authorize', json_encode(['code' => $code], JSON_THROW_ON_ERROR), accessToken: 'pat_narrow');
        self::assertSame(403, $refused->getStatusCode());
        self::assertStringContainsString('scope="poppy:browser-sign-in"', $refused->getHeaderLine('WWW-Authenticate'));

        // A forged cookie is nobody.
        self::assertSame(['loggedIn' => false, 'id' => 0], $this->whoAmI('bj_x.forged'));

        // Signed out: the next request is a visitor's.
        $this->service(PoppyStorage::class)->saveRefreshToken((new RefreshToken('rt_1', hash('sha256', 'prt_x'), $this->agent->clientId, '7', ['poppy:browser-sign-in'], $this->now()))->revoke($this->now()));
        self::assertSame(['loggedIn' => false, 'id' => 0], $this->whoAmI($signedIn));
    }

    #[Test]
    public function withWebUnscopedOffTheWriteScopeIsApplied(): void
    {
        $this->writeSite(['poppy.loginPage' => 2, 'poppy.web.unscoped' => false, 'poppy.web.writeScope' => 'account:write', 'poppy.scopes' => ['account:write: Change your account']]);
        self::assertArrayNotHasKey('unscoped', (array) $this->json($this->fetch('/.well-known/poppy.json'))['web']);

        $storage = $this->service(PoppyStorage::class);
        $storage->saveRefreshToken(new RefreshToken('rt_1', hash('sha256', 'prt_x'), $this->agent->clientId, '7', ['poppy:browser-sign-in'], $this->now()));
        $storage->saveAccessToken(new AccessToken(hash('sha256', 'pat_browser'), $this->agent->clientId, '7', 'rt_1', TokenType::DPoP, $this->agent->dpopKey->thumbprint(), null, ['poppy:browser-sign-in'], $this->now(), $this->now()->modify('+1 hour')));
        $cookie = $this->join('pat_browser');

        self::assertSame(['loggedIn' => true, 'id' => 7], $this->whoAmI($cookie));
        $post = $this->whoAmIResponse($cookie, 'POST');
        self::assertSame(403, $post->getStatusCode());
        self::assertStringContainsString('account:write', (string) $post->getBody());
    }

    #[Test]
    public function theAccountPageListsAndDisconnectsAgents(): void
    {
        $this->writeSite(['poppy.loginPage' => 2]);
        $storage = $this->service(PoppyStorage::class);
        $now = $this->now();
        $storage->saveRefreshToken(new RefreshToken('rt_1', hash('sha256', 'prt_x'), $this->agent->clientId, '7', ['poppy:browser-sign-in'], $now));

        // Without a signed-in website user: to the login page, and back afterwards.
        $login = $this->fetch('/poppy/account/agents');
        self::assertSame(303, $login->getStatusCode());
        self::assertStringStartsWith(self::BASE . '/login?redirect_url=', $login->getHeaderLine('Location'));
    }

    #[Test]
    public function directSignInStartsWithAValidatedRequestAndNeverRedirectsToAnUnknownUri(): void
    {
        $this->writeSite(['poppy.loginPage' => 2]);
        $verifier = Base64Url::encode(random_bytes(32));
        $query = [
            'response_type' => 'code',
            'client_id' => $this->agent->clientId,
            'redirect_uri' => $this->agent->redirectUri,
            'scope' => 'poppy:browser-sign-in',
            'code_challenge' => Base64Url::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];

        $start = $this->fetch('/poppy/authorize?' . http_build_query($query));
        self::assertSame(303, $start->getStatusCode());
        self::assertStringStartsWith(self::ISSUER . '/authorize/consent?request=', $start->getHeaderLine('Location'));

        $unknown = $this->fetch('/poppy/authorize?' . http_build_query(['redirect_uri' => 'https://evil.example/cb'] + $query));
        self::assertSame(400, $unknown->getStatusCode());
        self::assertSame('', $unknown->getHeaderLine('Location'));
        self::assertSame('DENY', $unknown->getHeaderLine('X-Frame-Options'));
    }

    #[Test]
    public function directSignInFromConsentToSignedInSession(): void
    {
        $this->writeSite(['poppy.loginPage' => 2, 'poppy.scopes' => ['bookings: See and change your bookings']]);
        $login = $this->loginCookie(7);
        $verifier = Base64Url::encode(random_bytes(32));

        $start = $this->fetchAs($login, '/poppy/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->agent->clientId,
            'redirect_uri' => $this->agent->redirectUri,
            'scope' => 'bookings poppy:browser-sign-in',
            'prompt' => 'consent',
            'state' => 'st',
            'code_challenge' => Base64Url::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]));
        self::assertSame(303, $start->getStatusCode());
        $consentPath = substr($start->getHeaderLine('Location'), strlen(self::BASE));

        $page = $this->fetchAs($login, $consentPath);
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $html = (string) $page->getBody();
        self::assertStringContainsString('Example Agent', $html);
        self::assertStringContainsString('agent.example', $html);
        self::assertStringContainsString('See and change your bookings', $html, 'the site\'s own scope description');
        self::assertStringContainsString('Only continue if you just asked', $html);
        self::assertSame('DENY', $page->getHeaderLine('X-Frame-Options'));

        $forged = $this->postAs($login, $consentPath, ['_token' => 'wrong', 'approve' => '1', 'scopes' => ['poppy:browser-sign-in']]);
        self::assertSame(400, $forged->getStatusCode());

        $approved = $this->postAs($login, $consentPath, ['_token' => $this->formToken($html), 'approve' => '1', 'scopes' => ['poppy:browser-sign-in']]);
        self::assertSame(303, $approved->getStatusCode(), (string) $approved->getBody());
        $redirect = $approved->getHeaderLine('Location');
        self::assertStringStartsWith($this->agent->redirectUri . '?code=', $redirect);
        self::assertStringContainsString('iss=' . rawurlencode(self::ISSUER), $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);

        $now = $this->now();
        $tokens = $this->json($this->post('/poppy/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => $this->agent->redirectUri,
            'code_verifier' => $verifier,
        ] + $this->agent->clientAuthentication(self::ISSUER, $now), $this->agent->dpopProof('POST', self::ISSUER . '/token', $now)));
        self::assertSame('poppy:browser-sign-in', $tokens['scope']);
        self::assertIsString($tokens['refresh_token']);
        self::assertIsString($tokens['access_token']);

        // Sign-out through the revocation endpoint.
        $revoked = $this->post('/poppy/revoke', ['token' => $tokens['refresh_token']] + $this->agent->clientAuthentication(self::ISSUER, $this->now()));
        self::assertSame(200, $revoked->getStatusCode());
        self::assertNotNull($this->service(PoppyStorage::class)->findRefreshTokenByHash(hash('sha256', $tokens['refresh_token']))?->revokedAt);
    }

    #[Test]
    public function declinedConsentGoesBackWithAccessDenied(): void
    {
        $this->writeSite(['poppy.loginPage' => 2]);
        $login = $this->loginCookie(7);
        $start = $this->fetchAs($login, '/poppy/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->agent->clientId,
            'redirect_uri' => $this->agent->redirectUri,
            'scope' => 'poppy:browser-sign-in',
            'code_challenge' => Base64Url::encode(hash('sha256', str_repeat('v', 43), true)),
            'code_challenge_method' => 'S256',
        ]));
        $consentPath = substr($start->getHeaderLine('Location'), strlen(self::BASE));
        $html = (string) $this->fetchAs($login, $consentPath)->getBody();

        $declined = $this->postAs($login, $consentPath, ['_token' => $this->formToken($html), 'approve' => '0']);
        self::assertStringStartsWith($this->agent->redirectUri . '?error=access_denied', $declined->getHeaderLine('Location'));

        $expired = $this->fetchAs($login, '/poppy/authorize/consent?request=unknown');
        self::assertSame(400, $expired->getStatusCode());
    }

    #[Test]
    public function deviceSignInFromCodeToSignedInSession(): void
    {
        $this->writeSite(['poppy.loginPage' => 2, 'poppy.signIn.device' => true]);
        $device = $this->json($this->post('/poppy/device_authorization', ['scope' => 'poppy:browser-sign-in'] + $this->agent->clientAuthentication(self::ISSUER, $this->now())));
        self::assertIsString($device['user_code']);
        self::assertIsString($device['device_code']);
        $login = $this->loginCookie(7);

        self::assertSame(303, $this->fetch('/poppy/device?user_code=' . $device['user_code'])->getStatusCode(), 'signed out: to the login page');
        self::assertSame(200, $this->fetchAs($login, '/poppy/device')->getStatusCode());
        self::assertSame(404, $this->fetchAs($login, '/poppy/device?user_code=BCDF-GHJK')->getStatusCode());

        $consent = $this->fetchAs($login, '/poppy/device?user_code=' . strtolower($device['user_code']));
        self::assertSame(200, $consent->getStatusCode());
        $html = (string) $consent->getBody();
        self::assertStringContainsString('Example Agent', $html);

        self::assertSame(400, $this->postAs($login, '/poppy/device', ['user_code' => $device['user_code'], 'decision' => 'approve', '_token' => 'wrong'])->getStatusCode());
        $done = $this->postAs($login, '/poppy/device', ['user_code' => $device['user_code'], 'decision' => 'approve', 'scopes' => ['poppy:browser-sign-in'], '_token' => $this->formToken($html)]);
        self::assertSame(200, $done->getStatusCode());

        $this->clock()->advance(6);
        $now = $this->now();
        $tokens = $this->json($this->post('/poppy/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $device['device_code'],
        ] + $this->agent->clientAuthentication(self::ISSUER, $now), $this->agent->dpopProof('POST', self::ISSUER . '/token', $now)));
        self::assertSame('poppy:browser-sign-in', $tokens['scope']);
    }

    #[Test]
    public function aSignedInUserSeesAndDisconnectsAgents(): void
    {
        $this->writeSite(['poppy.loginPage' => 2]);
        $storage = $this->service(PoppyStorage::class);
        $now = $this->now();
        $storage->saveRefreshToken(new RefreshToken('rt_1', hash('sha256', 'prt_x'), $this->agent->clientId, '7', ['poppy:browser-sign-in'], $now));
        $login = $this->loginCookie(7);

        $page = $this->fetchAs($login, '/poppy/account/agents');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString($this->agent->clientId, $html);

        self::assertSame(400, $this->postAs($login, '/poppy/account/agents', ['client_id' => $this->agent->clientId, '_token' => 'wrong'])->getStatusCode());
        $done = $this->postAs($login, '/poppy/account/agents', ['client_id' => $this->agent->clientId, '_token' => $this->formToken($html)]);
        self::assertSame(303, $done->getStatusCode());
        self::assertNotNull($storage->findRefreshToken('rt_1')?->revokedAt);
    }

    #[Test]
    public function thePageViewIsBuiltOnlyWhenAPageRenders(): void
    {
        $this->writeSite();
        $reflection = new \ReflectionClass(PageView::class);
        $view = (new \ReflectionProperty(PagesMiddleware::class, 'view'))->getValue($this->service(PagesMiddleware::class));
        self::assertInstanceOf(PageView::class, $view);
        // PagesMiddleware sits in every frontend request; only the four Poppy
        // pages use the view, so it is not built with the middleware.
        self::assertTrue($reflection->isUninitializedLazyObject($view));

        // Used, it renders as before.
        $site = $this->service(SiteFinder::class)->getSiteByIdentifier('acme');
        $request = (new ServerRequest(self::BASE . '/poppy/device'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE);
        $response = $view->render($request, 'Error', ['message' => 'Rendered lazily.'], 404);
        self::assertFalse($reflection->isUninitializedLazyObject($view));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('<p>Rendered lazily.</p>', (string) $response->getBody());
    }

    #[Test]
    public function thePurgeCommandRemovesExpiredRecords(): void
    {
        $storage = $this->service(PoppyStorage::class);
        $now = $this->now();
        $storage->startSession(new Session('old', 'c', 'sid', 'u', null, $now->modify('-2 days'), $now->modify('-1 day')));

        $tester = new \Symfony\Component\Console\Tester\CommandTester($this->service(\Koh\Poppy\Typo3\Command\PurgeCommand::class));
        self::assertSame(0, $tester->execute([]));
        self::assertNull($storage->findSession('old'));
    }

    private function loginCookie(int $userId): string
    {
        $manager = \TYPO3\CMS\Core\Session\UserSessionManager::create('FE');
        $session = $manager->elevateToFixatedUserSession($manager->createAnonymousSession(), $userId);

        return $session->getJwt();
    }

    private function fetchAs(string $login, string $path): ResponseInterface
    {
        return $this->executeFrontendSubRequest((new InternalRequest(self::BASE . $path))->withCookieParams(['fe_typo_user' => $login]));
    }

    /** @param array<string, mixed> $form */
    private function postAs(string $login, string $path, array $form): ResponseInterface
    {
        return $this->executeFrontendSubRequest((new InternalRequest(self::BASE . $path))
            ->withMethod('POST')
            ->withCookieParams(['fe_typo_user' => $login])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody($form)
            ->withBody($this->stream(http_build_query($form))));
    }

    private function formToken(string $html): string
    {
        preg_match('/name="_token" value="([^"]+)"/', $html, $match);
        self::assertArrayHasKey(1, $match, $html);

        return html_entity_decode($match[1] ?? '');
    }

    private function clock(): \Koh\Poppy\Typo3\Tests\Functional\Support\FrozenClock
    {
        $clock = TestDoubles::clock();
        self::assertInstanceOf(\Koh\Poppy\Typo3\Tests\Functional\Support\FrozenClock::class, $clock);

        return $clock;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    /** @return array<string, mixed> */
    private function whoAmI(string $cookie): array
    {
        return $this->json($this->whoAmIResponse($cookie));
    }

    private function whoAmIResponse(string $cookie, string $method = 'GET'): ResponseInterface
    {
        return $this->executeFrontendSubRequest((new InternalRequest(self::BASE . '/__poppy_test/whoami'))
            ->withMethod($method)
            ->withCookieParams([EndpointsMiddleware::COOKIE => $cookie]));
    }

    /** @param array<string, mixed> $settings */
    private function writeSite(array $settings = []): void
    {
        $this->service(SiteWriter::class)->write('acme', [
            'rootPageId' => 1,
            'base' => self::BASE . '/',
            'websiteTitle' => 'ACME',
            'dependencies' => ['koh/poppy'],
            'settings' => $settings,
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
            ],
        ]);
        $this->service(SiteFinder::class)->getAllSites(false);
    }

    /** A request with the Session header and Poppy-Version, and signed in with a DPoP-bound access token if given. */
    private function sessionPost(string $path, string $json, ?string $jwt = null, string $version = '1.0', ?string $accessToken = null): ResponseInterface
    {
        $now = $this->now();
        $request = (new InternalRequest(self::BASE . $path))
            ->withMethod('POST')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Poppy-Session', $jwt ?? $this->agent->sessionJwt('POST', self::BASE . $path, self::ISSUER, $now, $accessToken))
            ->withHeader('Poppy-Version', $version)
            ->withBody($this->stream($json));
        if ($accessToken !== null) {
            $request = $request
                ->withHeader('Authorization', 'DPoP ' . $accessToken)
                ->withHeader('DPoP', $this->agent->dpopProof('POST', self::BASE . $path, $now, $accessToken));
        }

        return $this->executeFrontendSubRequest($request);
    }

    /** @return array{string, string} step 1: the code on the page and the cookie that binds it */
    private function loadJoinPage(): array
    {
        $page = $this->fetch('/poppy/browser-session');
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        self::assertSame('no-store', $page->getHeaderLine('Cache-Control'));
        preg_match('/name="code" value="([^"]+)"/', (string) $page->getBody(), $code);
        preg_match('/^__Host-poppy_join=([^;]+);/', $page->getHeaderLine('Set-Cookie'), $binding);

        return [$code[1] ?? '', $binding[1] ?? ''];
    }

    private function submitJoin(string $code, string $binding): ResponseInterface
    {
        return $this->executeFrontendSubRequest((new InternalRequest(self::BASE . '/poppy/browser-session'))
            ->withMethod('POST')
            ->withCookieParams(['__Host-poppy_join' => $binding])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['code' => $code])
            ->withBody($this->stream('code=' . rawurlencode($code))));
    }

    /**
     * A whole join, signed in with the access token if given; the site's cookie value.
     *
     * @param array<string> $setCookies the Set-Cookie headers of step 3
     */
    private function join(?string $accessToken, array &$setCookies = []): string
    {
        [$code, $binding] = $this->loadJoinPage();
        $authorized = $this->sessionPost('/poppy/browser-session/authorize', json_encode(['code' => $code], JSON_THROW_ON_ERROR), accessToken: $accessToken);
        self::assertSame(204, $authorized->getStatusCode(), (string) $authorized->getBody());
        $response = $this->submitJoin($code, $binding);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $setCookies = $response->getHeader('Set-Cookie');
        foreach ($setCookies as $cookie) {
            if (preg_match('/^' . preg_quote(EndpointsMiddleware::COOKIE, '/') . '=([^;]+)/', $cookie, $match) === 1) {
                return rawurldecode($match[1]);
            }
        }
        self::fail('no browser cookie');
    }

    private function fetch(string $path): ResponseInterface
    {
        return $this->executeFrontendSubRequest(new InternalRequest(self::BASE . $path));
    }

    /** @param array<string, string> $form */
    private function post(string $path, array $form, ?string $dpop = null): ResponseInterface
    {
        $request = (new InternalRequest(self::BASE . $path))
            ->withMethod('POST')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->stream(http_build_query($form, '', '&', PHP_QUERY_RFC3986)));

        return $this->executeFrontendSubRequest($dpop !== null ? $request->withHeader('DPoP', $dpop) : $request);
    }

    private function stream(string $content): Stream
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write($content);
        $stream->rewind();

        return $stream;
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, (string) $response->getBody());

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function now(): \DateTimeImmutable
    {
        return TestDoubles::clock()->now();
    }
}
