<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\Cursor\Contract\CursorContract;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\ModelRouterInterface;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates a platform on the Cloud Agents API when only an API key is given, and on the local CLI otherwise.
 * To run the CLI with an API key, pass it as "CURSOR_API_KEY" in $environment.
 *
 * @author Gumbraise
 */
final class Factory
{
    /**
     * @param string|null           $apiKey      Cursor API key; without $cliBinary nor $workspace, selects the API
     * @param string|null           $workspace   Directory the CLI may work in; null denies every tool
     * @param array<string, string> $environment Environment of the CLI
     * @param non-empty-string      $name
     */
    public static function createProvider(
        #[\SensitiveParameter]
        ?string $apiKey = null,
        ?string $cliBinary = null,
        ?string $workspace = null,
        ?float $timeout = 300,
        array $environment = [],
        ModelCatalogInterface $modelCatalog = new ModelCatalog(),
        ?Contract $contract = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?LoggerInterface $logger = null,
        string $name = 'cursor',
        ?HttpClientInterface $httpClient = null,
    ): ProviderInterface {
        if (null !== $apiKey && '' !== $apiKey && null === $cliBinary && null === $workspace) {
            $httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient ?? HttpClient::create());
            $modelClient = new Api\ModelClient($httpClient, $apiKey, $timeout);
            $resultConverter = new Api\ResultConverter();
        } else {
            if (null !== $apiKey && '' !== $apiKey) {
                $environment['CURSOR_API_KEY'] = $apiKey;
            }

            $modelClient = new ModelClient($cliBinary, $workspace, $timeout, $environment, $logger ?? new NullLogger());
            $resultConverter = new ResultConverter();
        }

        return new Provider(
            $name,
            [$modelClient],
            [$resultConverter],
            $modelCatalog,
            $contract ?? CursorContract::create(),
            $eventDispatcher,
        );
    }

    /**
     * @param string|null           $apiKey      Cursor API key; without $cliBinary nor $workspace, selects the API
     * @param string|null           $workspace   Directory the CLI may work in; null denies every tool
     * @param array<string, string> $environment Environment of the CLI
     * @param non-empty-string      $name
     */
    public static function createPlatform(
        #[\SensitiveParameter]
        ?string $apiKey = null,
        ?string $cliBinary = null,
        ?string $workspace = null,
        ?float $timeout = 300,
        array $environment = [],
        ModelCatalogInterface $modelCatalog = new ModelCatalog(),
        ?Contract $contract = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?LoggerInterface $logger = null,
        string $name = 'cursor',
        ?ModelRouterInterface $modelRouter = null,
        ?HttpClientInterface $httpClient = null,
    ): Platform {
        return new Platform(
            [self::createProvider($apiKey, $cliBinary, $workspace, $timeout, $environment, $modelCatalog, $contract, $eventDispatcher, $logger, $name, $httpClient)],
            $modelRouter ?? new CatalogBasedModelRouter(),
            $eventDispatcher,
        );
    }
}
