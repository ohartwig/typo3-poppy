<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Tests\Functional\Support;

use Koh\Poppy\Client\ClientAuthenticator;
use Koh\Poppy\Jose\Base64Url;
use Koh\Poppy\Session\ProtocolVersion;
use Koh\Poppy\Session\SessionJwtVerifier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A Personal Agent as Poppy 1.0 describes one: published metadata, a signing
 * key in its jwks_uri for client assertions and delegations, a delegated key
 * that signs Session JWTs, and a separate DPoP key.
 */
final class PersonalAgent
{
    public const USER = 'usr_Q7c1vK';

    public const SID = 'Yx2b7Qd_Kp8mR3vT1nWc4A';

    public readonly KeyPair $signingKey;

    public KeyPair $delegatedKey;

    public KeyPair $dpopKey;

    public function __construct(
        public readonly string $clientId = 'https://agent.example/agent.json',
        public readonly string $jwksUri = 'https://agent.example/jwks.json',
        public readonly string $redirectUri = 'https://agent.example/oauth/callback',
        ?KeyPair $signingKey = null,
    ) {
        $this->signingKey = $signingKey ?? KeyPair::ec(kid: 'sig-1');
        $this->delegatedKey = KeyPair::ec();
        $this->dpopKey = KeyPair::ec();
    }

    /** @param array<string, mixed> $overrides */
    public function publish(FakeHttpClient $http, array $overrides = []): void
    {
        $http->serveJson($this->clientId, $overrides + [
            'client_id' => $this->clientId,
            'client_name' => 'Example Agent',
            'logo_uri' => 'https://agent.example/logo.png',
            'jwks_uri' => $this->jwksUri,
            'redirect_uris' => [$this->redirectUri],
            'token_endpoint_auth_method' => 'private_key_jwt',
        ]);
        $http->serveJson($this->jwksUri, ['keys' => [$this->signingKey->publicJwk + ['use' => 'sig']]]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $header
     *
     * @return array<string, string>
     */
    public function clientAuthentication(string $issuer, \DateTimeImmutable $now, array $overrides = [], array $header = []): array
    {
        return [
            'client_id' => $this->clientId,
            'client_assertion_type' => ClientAuthenticator::ASSERTION_TYPE,
            'client_assertion' => $this->signingKey->sign($overrides + [
                'iss' => $this->clientId,
                'sub' => $this->clientId,
                'aud' => $issuer,
                'iat' => $now->getTimestamp(),
                'exp' => $now->getTimestamp() + 60,
                'jti' => self::jti(),
            ], $header + (isset($this->signingKey->publicJwk['kid']) ? ['kid' => $this->signingKey->publicJwk['kid']] : [])),
        ];
    }

    /**
     * A delegation (5.2): a key from jwks_uri vouches for the delegated key.
     *
     * @param array<string, mixed> $overrides claims
     * @param array<string, mixed> $header    header members
     */
    public function delegation(\DateTimeImmutable $now, array $overrides = [], array $header = [], ?KeyPair $signer = null, ?KeyPair $delegated = null): string
    {
        $signer ??= $this->signingKey;
        $delegated ??= $this->delegatedKey;

        return $signer->sign($overrides + [
            'iss' => $this->clientId,
            'cnf' => ['jwk' => $delegated->publicJwk],
            'iat' => $now->getTimestamp() - 60,
            'exp' => $now->getTimestamp() + 3600,
            'jti' => self::jti(),
        ], $header + ['typ' => SessionJwtVerifier::DELEGATION_TYPE] + (isset($signer->publicJwk['kid']) ? ['kid' => $signer->publicJwk['kid']] : []));
    }

    /**
     * A Session JWT for one request, signed with the delegated key (5.2).
     *
     * @param array<string, mixed> $overrides claims
     * @param array<string, mixed> $header    header members
     */
    public function sessionJwt(
        string $method,
        string $htu,
        string $audience,
        \DateTimeImmutable $now,
        ?string $accessToken = null,
        array $overrides = [],
        array $header = [],
        ?string $delegation = null,
        ?KeyPair $key = null,
    ): string {
        $key ??= $this->delegatedKey;
        $claims = $overrides + [
            'iss' => $this->clientId,
            'aud' => $audience,
            'sid' => self::SID,
            'sub' => self::USER,
            'htm' => $method,
            'htu' => $htu,
            'iat' => $now->getTimestamp(),
            'jti' => self::jti(),
        ];
        if ($accessToken !== null && !array_key_exists('ath', $overrides)) {
            $claims['ath'] = Base64Url::encode(hash('sha256', $accessToken, true));
        }

        return $key->sign($claims, $header + [
            'typ' => SessionJwtVerifier::TYPE,
            'kid' => $this->delegatedKey->thumbprint(),
            'poppy_dlg' => $delegation ?? $this->delegation($now),
        ]);
    }

    /**
     * Adds what every request to a resource carries: the Session header and
     * `Poppy-Version`, and with an access token the Authorization header and,
     * for a DPoP token, a proof.
     *
     * @param array<string, mixed> $claims Session JWT claim overrides
     */
    public function sign(ServerRequestInterface $request, string $audience, \DateTimeImmutable $now, ?string $accessToken = null, string $tokenType = 'DPoP', array $claims = []): ServerRequestInterface
    {
        $method = $request->getMethod();
        $url = (string) $request->getUri()->withQuery('')->withFragment('');
        $request = $request
            ->withHeader(SessionJwtVerifier::HEADER, $this->sessionJwt($method, $url, $audience, $now, $accessToken, $claims))
            ->withHeader(ProtocolVersion::HEADER, ProtocolVersion::CURRENT);
        if ($accessToken === null) {
            return $request;
        }

        $request = $request->withHeader('Authorization', $tokenType . ' ' . $accessToken);

        return $tokenType === 'DPoP' ? $request->withHeader('DPoP', $this->dpopProof($method, $url, $now, $accessToken)) : $request;
    }

    /** @param array<string, mixed> $overrides */
    public function dpopProof(string $method, string $htu, \DateTimeImmutable $now, ?string $accessToken = null, array $overrides = [], ?KeyPair $key = null): string
    {
        $claims = $overrides + ['jti' => self::jti(), 'htm' => $method, 'htu' => $htu, 'iat' => $now->getTimestamp()];
        if ($accessToken !== null && !array_key_exists('ath', $overrides)) {
            $claims['ath'] = Base64Url::encode(hash('sha256', $accessToken, true));
        }
        $key ??= $this->dpopKey;

        return $key->sign($claims, ['typ' => 'dpop+jwt', 'jwk' => $key->publicJwk]);
    }

    public static function jti(): string
    {
        return Base64Url::encode(random_bytes(16));
    }
}
