<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Configuration;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Typed access to the settings of the koh/poppy set.
 *
 * A site that does not include the set has none of these settings, and that —
 * not the value of poppy.enabled — is what keeps it out: installing the
 * extension must not make every site of an installation speak for itself.
 */
final readonly class SiteSettings
{
    /**
     * @param array<string, string>      $scopes        the site's own scopes, name => description
     * @param array<string, string|null> $excludedTasks task => how to do it instead
     * @param list<string>               $allowClients
     * @param list<string>               $blockClients
     */
    public function __construct(
        public bool $enabled,
        public bool $server,
        public string $organizationName,
        public bool $directSignIn,
        public bool $deviceSignIn,
        public array $scopes,
        public int $loginPage,
        public bool $browserSession,
        public bool $webUnscoped,
        public string $writeScope,
        public bool $feedback,
        public array $excludedTasks,
        public int $accessTokenTtl,
        public int $refreshTokenTtl,
        public array $allowClients,
        public array $blockClients,
        public bool $dpopNonces,
        public string $templateRootPath = '',
    ) {}

    public static function includesSet(Site $site): bool
    {
        return $site->getSettings()->has('poppy.enabled');
    }

    public static function fromSite(Site $site): self
    {
        $name = self::string($site, 'poppy.organizationName');
        if ($name === '') {
            $title = $site->getConfiguration()['websiteTitle'] ?? '';
            $name = is_string($title) && trim($title) !== '' ? trim($title) : $site->getIdentifier();
        }

        $loginPage = (int) self::string($site, 'poppy.loginPage');

        $scopes = [];
        foreach (self::list($site, 'poppy.scopes') as $entry) {
            // A scope name may itself contain a colon (orders:read): split at ": ".
            [$scope, $description] = self::pair($entry);
            if ($scope !== '') {
                $scopes[$scope] = $description !== '' ? $description : $scope;
            }
        }

        $excluded = [];
        foreach (self::list($site, 'poppy.excludedTasks') as $entry) {
            [$task, $instead] = self::pair($entry);
            if ($task !== '') {
                $excluded[$task] = $instead !== '' ? $instead : null;
            }
        }

        return new self(
            enabled: self::includesSet($site) && self::bool($site, 'poppy.enabled', true),
            server: self::bool($site, 'poppy.server', true),
            organizationName: $name,
            // Sign-in needs a page where a website user can sign in. Without
            // one the site offers signed-out Sessions only, which is a
            // complete deployment on its own.
            directSignIn: $loginPage > 0 && self::bool($site, 'poppy.signIn.direct', true),
            deviceSignIn: $loginPage > 0 && self::bool($site, 'poppy.signIn.device', false),
            scopes: $scopes,
            loginPage: $loginPage,
            browserSession: self::bool($site, 'poppy.browserSession', true),
            webUnscoped: self::bool($site, 'poppy.web.unscoped', true),
            writeScope: self::string($site, 'poppy.web.writeScope'),
            feedback: self::bool($site, 'poppy.feedback', true),
            excludedTasks: $excluded,
            accessTokenTtl: max(60, min(86400, (int) (self::string($site, 'poppy.accessTokenTtl') ?: 3600))),
            refreshTokenTtl: max(0, (int) (self::string($site, 'poppy.refreshTokenTtl') ?: 7776000)),
            allowClients: self::csv(self::string($site, 'poppy.clients.allow')),
            blockClients: self::csv(self::string($site, 'poppy.clients.block')),
            dpopNonces: self::bool($site, 'poppy.dpopNonces', false),
            templateRootPath: self::string($site, 'poppy.templateRootPath'),
        );
    }

    private static function bool(Site $site, string $identifier, bool $default): bool
    {
        return (bool) $site->getSettings()->get($identifier, $default);
    }

    private static function string(Site $site, string $identifier): string
    {
        $value = $site->getSettings()->get($identifier, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @return list<string> */
    private static function list(Site $site, string $identifier): array
    {
        $value = $site->getSettings()->get($identifier, []);
        if (is_string($value)) {
            $value = explode("\n", $value);
        }

        return is_array($value) ? array_values(array_filter(array_map(static fn(mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $value), static fn(string $item): bool => $item !== '')) : [];
    }

    /** @return array{string, string} the entry split at its first ": " */
    private static function pair(string $entry): array
    {
        $parts = explode(': ', $entry, 2);

        return [trim($parts[0]), trim($parts[1] ?? '')];
    }

    /** @return list<string> */
    private static function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $item): bool => $item !== ''));
    }
}
