<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\Poppy\Typo3\Poppy;

use Koh\Poppy\Discovery\PoppyDocument;
use Koh\Poppy\PoppyServer;
use Koh\Poppy\Tasks\TaskCoverage;
use Koh\Poppy\Typo3\Configuration\SiteSettings;
use TYPO3\CMS\Core\Site\Entity\Site;

/** The Company a site is: its document and, when the authorization server runs, the server and its public URLs. */
final readonly class Company
{
    public function __construct(
        public Site $site,
        public SiteSettings $settings,
        public string $baseUrl,
        public string $domain,
        public PoppyDocument $document,
        public ?PoppyServer $server,
        public ?string $browserSessionEndpoint,
        public ?string $feedbackEndpoint,
        public ?string $tasksEndpoint = null,
        public ?TaskCoverage $taskCoverage = null,
    ) {}

    /**
     * The site's descriptions of these scopes, for the consent pages.
     *
     * @param list<string> $scopes
     *
     * @return list<array{scope: string, description: string}>
     */
    public function describe(array $scopes): array
    {
        return array_map(fn(string $scope): array => [
            'scope' => $scope,
            'description' => $this->server?->configuration->scope($scope)->description ?? $scope,
        ], $scopes);
    }

    /** The public URL of a path on the site's host — what DPoP proofs and Session JWTs name. */
    public function url(string $path): string
    {
        return $this->baseUrl . '/' . ltrim($path, '/');
    }
}
