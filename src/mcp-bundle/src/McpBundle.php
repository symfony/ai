<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\McpBundle;

use Mcp\Client\Builder as McpSdkClientBuilder;
use Mcp\Client\Client as McpSdkClient;
use Mcp\Client\Handler\Notification\LoggingNotificationHandler;
use Mcp\Client\Handler\Request\ElicitationRequestHandler;
use Mcp\Client\Handler\Request\ListRootsRequestHandler;
use Mcp\Client\Handler\Request\SamplingRequestHandler;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Client\Transport\StdioTransport;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\CacheScope;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Icon;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Attribute\McpPrompt;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Handler\Notification\NotificationHandlerInterface;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionLock;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Session\SymfonyLockSessionLock;
use Mcp\Server\Stateless\RequestStateCodec;
use Mcp\Server\Subscription\InMemoryNotificationBus;
use Mcp\Server\Subscription\NotificationBusInterface;
use Mcp\Server\Subscription\PublishingEventDispatcher;
use Mcp\Server\Wire\CachePolicy;
use Symfony\AI\McpBundle\App\McpAppRenderer;
use Symfony\AI\McpBundle\Attribute\AsMcpApp;
use Symfony\AI\McpBundle\Cache\CacheStoreFactory;
use Symfony\AI\McpBundle\Client\McpClient;
use Symfony\AI\McpBundle\Client\McpClientInterface;
use Symfony\AI\McpBundle\Client\ServerConnection;
use Symfony\AI\McpBundle\Client\ServerLogForwarder;
use Symfony\AI\McpBundle\Client\TransportFactory;
use Symfony\AI\McpBundle\Command\DebugCommand;
use Symfony\AI\McpBundle\Command\McpCommand;
use Symfony\AI\McpBundle\Controller\McpController;
use Symfony\AI\McpBundle\DependencyInjection\CachedElementLoaderPass;
use Symfony\AI\McpBundle\DependencyInjection\McpAppPass;
use Symfony\AI\McpBundle\DependencyInjection\McpPass;
use Symfony\AI\McpBundle\DependencyInjection\ServerScopePass;
use Symfony\AI\McpBundle\Exception\LogicException;
use Symfony\AI\McpBundle\Http\MiddlewareFactory;
use Symfony\AI\McpBundle\Profiler\DataCollector;
use Symfony\AI\McpBundle\Routing\RouteLoader;
use Symfony\AI\McpBundle\Server\Handler\Request\FilteredListToolsHandler;
use Symfony\AI\McpBundle\Session\FrameworkSessionStore;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Twig\Environment;

final class McpBundle extends AbstractBundle
{
    /**
     * The kinds of element a server can expose, mapped to the tag carrying them.
     */
    public const ELEMENT_KINDS = [
        'tools' => 'mcp.tool',
        'prompts' => 'mcp.prompt',
        'resources' => 'mcp.resource',
        'resource_templates' => 'mcp.resource_template',
        'apps' => 'mcp.app',
    ];

    /**
     * The cache pools the bundle creates on demand, see {@see self::registerDefaultCachePool()}.
     *
     * Named constants because the auto-registration only fires for the configured default: a
     * default changed in config/options.php alone would silently stop creating the pool.
     */
    public const DEFAULT_SESSION_CACHE_POOL = 'cache.mcp.sessions';
    public const DEFAULT_NOTIFICATION_CACHE_POOL = 'cache.mcp.notifications';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->import('../config/options.php');
    }

    /**
     * @param array{servers: array<string, array<string, mixed>>, clients: array<string, array<string, mixed>>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->registerMcpAttributes($builder);
        $this->configureApps($builder);

        $builder->registerForAutoconfiguration(LoaderInterface::class)
            ->addTag('mcp.loader');

        $builder->registerForAutoconfiguration(RequestHandlerInterface::class)
            ->addTag('mcp.request_handler');

        $builder->registerForAutoconfiguration(NotificationHandlerInterface::class)
            ->addTag('mcp.notification_handler');

        // Always registered: the recipe imports the "mcp" routes whatever the configuration.
        $this->configureRouting($config['servers'], $builder);

        if ([] === $config['servers'] && [] === $config['clients']) {
            return;
        }

        $container->import('../config/services.php');

        // Always defined: the debug command reads it even when only clients are configured.
        $builder->setParameter('mcp.servers.unassigned', []);

        if ([] !== $config['servers']) {
            $this->configureServers($config['servers'], $builder);
        }

        if ([] !== $config['clients']) {
            $this->configureClients($config['clients'], $builder);
        }

        $this->configureDebugCommand($builder);
    }

    public function build(ContainerBuilder $container): void
    {
        // McpAppPass runs before McpPass so the bound app-renderer handler services it creates are
        // included in the handler service locators McpPass builds.
        $container->addCompilerPass(new McpAppPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new McpPass());
        $container->addCompilerPass(new ServerScopePass());
        $container->addCompilerPass(new CachedElementLoaderPass());
    }

    /**
     * @param array<string, array<string, mixed>> $clients
     */
    private function configureClients(array $clients, ContainerBuilder $container): void
    {
        $logger = new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE);
        $clientReferences = [];

        foreach ($clients as $clientName => $client) {
            $connectionReferences = [];

            foreach ($client['servers'] as $serverName => $server) {
                $id = \sprintf('mcp.client.%s.server.%s', $clientName, $serverName);

                $container->setDefinition($id.'.transport', $this->clientTransport($server, $logger, $container))
                    ->addTag('monolog.logger', ['channel' => 'mcp']);

                $container->setDefinition($id.'.builder', $this->clientBuilder($clientName, $serverName, $client, $server, $logger));

                $container->register($id.'.client', McpSdkClient::class)
                    ->setFactory([new Reference($id.'.builder'), 'build'])
                    ->addTag('monolog.logger', ['channel' => 'mcp']);

                $container->register($id, ServerConnection::class)
                    ->setArguments([$clientName, $serverName, new Reference($id.'.client'), new Reference($id.'.transport')])
                    ->addTag('mcp.client.connection', ['client' => $clientName, 'server' => $serverName])
                    // Stdio connections own a child process; a worker must not carry one across messages.
                    ->addTag('kernel.reset', ['method' => 'reset']);

                $connectionReferences[$serverName] = new Reference($id);
            }

            $locatorId = \sprintf('mcp.client.%s.locator', $clientName);
            $container->register($locatorId, ServiceLocator::class)
                ->setArguments([$connectionReferences])
                ->addTag('container.service_locator');

            $container->register('mcp.client.'.$clientName, McpClient::class)
                ->setArguments([$clientName, new Reference($locatorId)])
                ->addTag('mcp.client', ['name' => $clientName]);

            $container->registerAliasForArgument('mcp.client.'.$clientName, McpClientInterface::class, $clientName);

            $clientReferences[$clientName] = new Reference('mcp.client.'.$clientName);
        }

        if (1 === \count($clients)) {
            $container->setAlias(McpClientInterface::class, 'mcp.client.'.array_key_first($clients));
        }

        $container->register('mcp.client.locator', ServiceLocator::class)
            ->setArguments([$clientReferences])
            ->addTag('container.service_locator');
    }

    /**
     * @param array<string, mixed> $server
     */
    private function clientTransport(array $server, Reference $logger, ContainerBuilder $container): Definition
    {
        if ('stdio' === $server['transport']) {
            return (new Definition(StdioTransport::class))
                ->setFactory([TransportFactory::class, 'stdio'])
                ->setArguments([
                    $server['command'],
                    $server['cwd'],
                    $server['env'],
                    $server['inherit_env'],
                    $server['max_buffer_size'],
                    $logger,
                ]);
        }

        // Falls back to the SDK's PSR-18 discovery when the framework's client is unavailable.
        $httpClient = null !== $server['http_client']
            ? new Reference($server['http_client'])
            : new Reference('psr18.http_client', ContainerBuilder::NULL_ON_INVALID_REFERENCE);

        return (new Definition(HttpTransport::class))
            ->setFactory([TransportFactory::class, 'http'])
            ->setArguments([
                $server['url'],
                $server['headers'],
                $httpClient,
                new Reference('mcp.psr17_factory'),
                new Reference('mcp.psr17_factory'),
                $logger,
                $server['max_sse_buffer_bytes'],
            ]);
    }

    /**
     * @param array<string, mixed> $client
     * @param array<string, mixed> $server
     */
    private function clientBuilder(string $clientName, string $serverName, array $client, array $server, Reference $logger): Definition
    {
        $definition = (new Definition(McpSdkClientBuilder::class))
            ->setFactory([McpSdkClient::class, 'builder'])
            ->addMethodCall('setClientInfo', [
                $client['client_info']['name'] ?? $clientName,
                $client['client_info']['version'],
                $client['client_info']['description'],
            ])
            ->addMethodCall('setCapabilities', [new Definition(ClientCapabilities::class, [
                // Advertised only when a handler backs them, otherwise the server gets "method not found".
                null !== $client['roots'],
                $client['capabilities']['roots_list_changed'],
                null !== $client['sampling'],
                null !== $client['elicitation'],
            ])])
            ->addMethodCall('setInitTimeout', [$server['init_timeout'] ?? $client['init_timeout']])
            ->addMethodCall('setRequestTimeout', [$server['request_timeout'] ?? $client['request_timeout']])
            ->addMethodCall('setMaxRetries', [$server['max_retries'] ?? $client['max_retries']])
            ->addMethodCall('setLogger', [$logger])
            ->addTag('monolog.logger', ['channel' => 'mcp']);

        if (null !== $client['protocol_version']) {
            $definition->addMethodCall('setProtocolVersion', [$this->protocolVersion($client['protocol_version'])]);
        }

        if (null !== $client['roots']) {
            $definition->addMethodCall('addRequestHandler', [
                new Definition(ListRootsRequestHandler::class, [new Reference($client['roots']), $logger]),
            ]);
        }

        if (null !== $client['sampling']) {
            $definition->addMethodCall('addRequestHandler', [
                new Definition(SamplingRequestHandler::class, [new Reference($client['sampling']), $logger]),
            ]);
        }

        if (null !== $client['elicitation']) {
            $definition->addMethodCall('addRequestHandler', [
                new Definition(ElicitationRequestHandler::class, [new Reference($client['elicitation']), $logger]),
            ]);
        }

        if ($client['forward_server_logs']) {
            $definition->addMethodCall('addNotificationHandler', [
                new Definition(LoggingNotificationHandler::class, [
                    new Definition(ServerLogForwarder::class, [$clientName, $serverName, $logger]),
                ]),
            ]);
        }

        return $definition;
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     */
    private function configureServers(array $servers, ContainerBuilder $container): void
    {
        $this->assertServersAreIsolated($servers);

        $elements = [];
        $maxBodyBytes = [];
        foreach ($servers as $name => $server) {
            $maxBodyBytes[$name] = $server['http']['max_body_bytes'];

            foreach (array_keys(self::ELEMENT_KINDS) as $kind) {
                // Normalized so a leading backslash in the configuration is irrelevant.
                $elements[$name][$kind] = array_values(array_map(
                    static fn (string $pattern): string => ltrim($pattern, '\\'),
                    $server['registry'][$kind],
                ));
            }

            $this->configureServer($name, $server, $container);
        }

        // The compiler passes are registered in build(), before this extension is loaded, so a
        // container parameter is the only channel to hand them the per-server element lists and body limits.
        $container->setParameter('mcp.servers.elements', $elements);
        $container->setParameter('mcp.servers.max_body_bytes', $maxBodyBytes);

        $this->registerServerLocator('mcp.server_locator.builder', array_keys($servers), 'builder', $container);
        $this->registerServerLocator('mcp.server_locator.registry', array_keys($servers), 'registry', $container);

        $this->configureCommands($servers, $container);
        $this->configureProfiler($servers, $container);
    }

    /**
     * One debug command covers the whole component, so it is registered once both sides have had
     * their chance to create the locators it reads.
     */
    private function configureDebugCommand(ContainerBuilder $container): void
    {
        foreach (['mcp.server_locator.builder', 'mcp.server_locator.registry', 'mcp.client.locator'] as $locatorId) {
            if (!$container->hasDefinition($locatorId)) {
                $container->register($locatorId, ServiceLocator::class)
                    ->setArguments([[]])
                    ->addTag('container.service_locator');
            }
        }

        $container->register('mcp.debug_command', DebugCommand::class)
            ->setArguments([
                new Reference('mcp.server_locator.builder'),
                new Reference('mcp.server_locator.registry'),
                new Reference('mcp.client.locator'),
                // Filled by McpPass, which runs after this extension; the placeholder is resolved later.
                '%mcp.servers.unassigned%',
            ])
            ->addTag('console.command');
    }

    /**
     * @param array<string, mixed> $server
     */
    private function configureServer(string $name, array $server, ContainerBuilder $container): void
    {
        $registryId = \sprintf('mcp.server.%s.registry', $name);
        $builderId = \sprintf('mcp.server.%s.builder', $name);

        $container->register($registryId, Registry::class)
            ->setArguments([$this->registryDispatcher($name, $server['subscriptions']), new Reference('logger')])
            ->addTag('monolog.logger', ['channel' => 'mcp']);

        $builderDefinition = $container->register($builderId, Builder::class)
            ->setFactory([Server::class, 'builder'])
            ->addMethodCall('setServerInfo', [
                $server['name'] ?? $name,
                $server['version'],
                $server['description'],
                $this->iconDefinitions($server['icons']),
                $server['website_url'],
            ])
            ->addMethodCall('setPaginationLimit', [$server['pagination_limit']])
            ->addMethodCall('setInstructions', [$server['instructions']])
            ->addMethodCall('setEventDispatcher', [new Reference('event_dispatcher')])
            ->addMethodCall('setRegistry', [new Reference($registryId)]);

        if (null !== $server['tool_list_filter']) {
            $builderDefinition->addMethodCall('addRequestHandler', [new Definition(FilteredListToolsHandler::class, [
                new Reference($registryId),
                new Reference($server['tool_list_filter']),
                $server['pagination_limit'],
            ])]);
        }

        $builderDefinition
            ->addMethodCall('addRequestHandlers', [new TaggedIteratorArgument('mcp.request_handler')])
            ->addMethodCall('addNotificationHandlers', [new TaggedIteratorArgument('mcp.notification_handler')])
            ->addMethodCall('addLoaders', [new TaggedIteratorArgument('mcp.loader')])
            ->addMethodCall('setLogger', [new Reference('logger')])
            ->addTag('mcp.server.builder', ['server' => $name])
            ->addTag('monolog.logger', ['channel' => 'mcp']);

        if ('none' !== $server['session']['store']) {
            $container->getDefinition($builderId)
                ->addMethodCall('setSession', [new Reference($this->configureSessionStore($name, $server['session'], $container))]);
        }

        if ($server['session']['lock']['enabled']) {
            $container->getDefinition($builderId)
                ->addMethodCall('setSessionLock', [new Reference($this->configureSessionLock($name, $server['session'], $container))]);
        }

        $this->configureProtocolVersions($server['protocol_versions'], $builderId, $container);
        $this->configureModernEra($name, $server, $builderId, $container);

        $container->register('mcp.server.'.$name, Server::class)
            ->setFactory([new Reference($builderId), 'build']);

        $container->registerAliasForArgument('mcp.server.'.$name, Server::class, $name.' server');

        if (!$server['transports']['http']) {
            return;
        }

        $container->register(\sprintf('mcp.server.%s.middleware_factory', $name), MiddlewareFactory::class)
            ->setArguments([$server['http']['allowed_hosts'], $server['http']['allowed_origins']]);

        $container->register(\sprintf('mcp.server.%s.controller', $name), McpController::class)
            ->setArguments([
                new Reference('mcp.server.'.$name),
                new Reference('mcp.psr_http_factory'),
                new Reference('mcp.http_foundation_factory'),
                new Reference('mcp.psr17_factory'),
                new Reference('mcp.psr17_factory'),
                new Reference(\sprintf('mcp.server.%s.middleware_factory', $name)),
                new Reference('logger'),
                $server['http']['max_body_bytes'],
                new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ])
            ->setPublic(true)
            ->addTag('controller.service_arguments')
            ->addTag('monolog.logger', ['channel' => 'mcp']);
    }

    /**
     * Narrows the revisions the server answers for, in either era.
     *
     * Left unset the SDK's own support stands: the handshake negotiates over every
     * handshake-era revision, and the modern leg answers for every modern one.
     *
     * @param list<string> $versions
     */
    private function configureProtocolVersions(array $versions, string $builderId, ContainerBuilder $container): void
    {
        if ([] === $versions) {
            return;
        }

        $builder = $container->getDefinition($builderId);
        $modern = array_values(array_filter($versions, static fn (string $version): bool => ProtocolVersion::from($version)->isModern()));
        $handshake = array_values(array_filter($versions, static fn (string $version): bool => !ProtocolVersion::from($version)->isModern()));

        if ([] === $modern) {
            $builder->addMethodCall('withoutModernEra');
        } else {
            $builder->addMethodCall('setModernVersions', [array_map($this->protocolVersion(...), $modern)]);
        }

        // The handshake negotiates rather than declares, so the SDK pins it to one
        // revision instead of taking a list. Config validation keeps it to one.
        if ([] !== $handshake) {
            $builder->addMethodCall('setProtocolVersion', [$this->protocolVersion($handshake[0])]);
        }
    }

    private function protocolVersion(string $version): Definition
    {
        return (new Definition(ProtocolVersion::class))
            ->setFactory([ProtocolVersion::class, 'from'])
            ->setArguments([$version]);
    }

    /**
     * The builder calls that only mean something to the modern-era (2026-07-28)
     * leg: which revisions it answers for, multi-round-trip state, cache hints
     * and subscription delivery.
     *
     * The two eras share one endpoint — the transport classifies each request and
     * routes it — so none of this changes how a handshake-era client is served.
     *
     * @param array{
     *     request_state: array{key: string|null, ttl: int},
     *     cache: array{ttl_ms: int, scope: string, methods: array<string, array{ttl_ms: int, scope: string}>},
     *     subscriptions: array{bus: string, cache_pool: string, lifetime: float},
     *     ...
     * } $server
     */
    private function configureModernEra(string $name, array $server, string $builderId, ContainerBuilder $container): void
    {
        $builder = $container->getDefinition($builderId);

        if (null !== $key = $server['request_state']['key']) {
            if (1 !== preg_match('/^%[^%]+%$/', $container->resolveEnvPlaceholders($key)) && \strlen($key) < RequestStateCodec::MINIMUM_KEY_BYTES) {
                throw new LogicException(\sprintf('The "request_state.key" of server "%s" must be at least %d bytes, got %d: below that the signature protecting the carried state is forgeable, and the SDK refuses it.', $name, RequestStateCodec::MINIMUM_KEY_BYTES, \strlen($key)));
            }

            $builder->addMethodCall('setRequestState', [$key, $server['request_state']['ttl'], new Reference('mcp.request_state_binder')]);
        }

        // "private, immediately stale" is what the SDK does without a policy, so only a
        // configuration that departs from it is worth building one for.
        if (0 !== $server['cache']['ttl_ms'] || 'private' !== $server['cache']['scope'] || [] !== $server['cache']['methods']) {
            $policy = (new Definition(CachePolicy::class))
                ->setFactory([CachePolicy::class, 'default'])
                ->setArguments([$server['cache']['ttl_ms'], $this->cacheScope($server['cache']['scope'])]);

            foreach ($server['cache']['methods'] as $method => $override) {
                $policy = (new Definition(CachePolicy::class))
                    ->setFactory([$policy, 'withMethod'])
                    ->setArguments([$method, $override['ttl_ms'], $this->cacheScope($override['scope'])]);
            }

            $builder->addMethodCall('setCachePolicy', [$policy]);
        }

        if (self::publishesNotifications($server['subscriptions'])) {
            $builder
                ->addMethodCall('setNotificationBus', [$this->notificationBus($name, $server['subscriptions'], $container)])
                ->addMethodCall('setSubscriptionLifetime', [$server['subscriptions']['lifetime']]);
        }
    }

    private function cacheScope(string $scope): Definition
    {
        return (new Definition(CacheScope::class))
            ->setFactory([CacheScope::class, 'from'])
            ->setArguments([$scope]);
    }

    /**
     * One predicate for both halves, so the registry and the protocol cannot disagree about
     * whether there is a bus.
     *
     * @param array{bus: string, cache_pool: string, lifetime: float} $subscriptions
     */
    private static function publishesNotifications(array $subscriptions): bool
    {
        return 'none' !== $subscriptions['bus'];
    }

    private static function notificationBusId(string $name): string
    {
        return \sprintf('mcp.server.%s.notification_bus', $name);
    }

    /**
     * The dispatcher a server's registry announces its changes to.
     *
     * The SDK wraps the dispatcher in a {@see PublishingEventDispatcher} itself, but only around a
     * registry it builds, and this bundle always supplies one — so without this the configured bus
     * is read by every stream and written to by nothing.
     *
     * Per server, because the registries are per server.
     *
     * @param array{bus: string, cache_pool: string, lifetime: float} $subscriptions
     */
    private function registryDispatcher(string $name, array $subscriptions): Reference|Definition
    {
        if (!self::publishesNotifications($subscriptions)) {
            return new Reference('event_dispatcher');
        }

        // By id: the bus is registered after this, and a forward reference resolves fine.
        return new Definition(PublishingEventDispatcher::class, [
            new Reference(self::notificationBusId($name)),
            new Reference('event_dispatcher'),
        ]);
    }

    /**
     * @param array{bus: string, cache_pool: string, lifetime: float} $subscriptions
     */
    private function notificationBus(string $name, array $subscriptions, ContainerBuilder $container): Reference
    {
        $id = self::notificationBusId($name);

        if ('memory' === $subscriptions['bus']) {
            $container->register($id, InMemoryNotificationBus::class);
        } else {
            $this->registerDefaultCachePool($subscriptions['cache_pool'], self::DEFAULT_NOTIFICATION_CACHE_POOL, $container);

            $container->register($id, NotificationBusInterface::class)
                ->setFactory([CacheStoreFactory::class, 'notificationBus'])
                ->setArguments([
                    new Reference($subscriptions['cache_pool']),
                    // Namespaced per server: two servers left on the default pool would otherwise
                    // share one cursor, so each would read the other's notifications and their
                    // publishes would overwrite each other under the same sequence number.
                    \sprintf('mcp-%s-notifications.', $name),
                    new Reference('logger'),
                ])
                ->addTag('monolog.logger', ['channel' => 'mcp']);
        }

        // registryDispatcher() publishes the registry's own changes; everything else is the
        // application calling publish(), so the bus has to be reachable.
        $container->registerAliasForArgument($id, NotificationBusInterface::class, $name.' notification bus');

        return new Reference($id);
    }

    /**
     * Creates the default pool as a child of cache.app, so the common case needs no services.yaml entry.
     *
     * Only ever for the configured default: any other id is the application's own service,
     * and inventing one would hide a typo behind a working-looking cache.
     */
    private function registerDefaultCachePool(string $id, string $default, ContainerBuilder $container): void
    {
        if ($id !== $default || $container->hasDefinition($id) || $container->hasAlias($id)) {
            return;
        }

        $container->setDefinition($id, new ChildDefinition('cache.app'))
            ->addTag('cache.pool')
            ->addTag('kernel.test_state', ['method' => 'clear']);
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     */
    private function configureRouting(array $servers, ContainerBuilder $container): void
    {
        $routes = [];
        foreach ($servers as $name => $server) {
            if (!$server['transports']['http']) {
                continue;
            }

            $routes[] = [
                'name' => $name,
                'path' => $this->httpPath($name, $server),
                'controller' => \sprintf('mcp.server.%s.controller::handle', $name),
            ];
        }

        $container->register('mcp.server.route_loader', RouteLoader::class)
            ->setArguments([$routes])
            ->addTag('routing.loader');
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     */
    private function configureCommands(array $servers, ContainerBuilder $container): void
    {
        $stdio = array_filter($servers, static fn (array $server): bool => $server['transports']['stdio']);
        if ([] === $stdio) {
            return;
        }

        $container->register('mcp.server.command', McpCommand::class)
            ->setArguments([
                $this->registerServerLocator('mcp.server_locator.stdio', array_keys($stdio), null, $container),
                new Reference('logger'),
            ])
            ->addTag('console.command')
            ->addTag('monolog.logger', ['channel' => 'mcp']);
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     */
    private function configureProfiler(array $servers, ContainerBuilder $container): void
    {
        if (!$container->getParameter('kernel.debug')) {
            return;
        }

        // The collector builds every server itself so each profiled request shows the full
        // capability set, not only the one that happened to serve an MCP request.
        $container->setDefinition('mcp.data_collector', (new Definition(DataCollector::class))
            ->setArguments([
                new Reference('mcp.server_locator.builder'),
                new Reference('mcp.server_locator.registry'),
            ])
            ->addTag('data_collector', ['id' => 'mcp']));
    }

    /**
     * @param list<string> $names
     */
    private function registerServerLocator(string $locatorId, array $names, ?string $suffix, ContainerBuilder $container): Reference
    {
        $references = [];
        foreach ($names as $name) {
            $references[$name] = new Reference(null === $suffix ? 'mcp.server.'.$name : \sprintf('mcp.server.%s.%s', $name, $suffix));
        }

        $container->register($locatorId, ServiceLocator::class)
            ->setArguments([$references])
            ->addTag('container.service_locator');

        return new Reference($locatorId);
    }

    /**
     * @param array<string, mixed> $server
     */
    private function httpPath(string $name, array $server): string
    {
        // Always derived from the name: a count-dependent default ("/mcp" for the only server")
        // would silently move an existing endpoint the day a second server is added.
        return $server['http']['path'] ?? '/mcp/'.$name;
    }

    /**
     * Session ids are not namespaced by server and the SDK's session manager accepts any id
     * present in the store, so two servers sharing a store means a session minted on one is
     * valid on the other — across a firewall boundary that is privilege escalation.
     *
     * @param array<string, array<string, mixed>> $servers
     */
    private function assertServersAreIsolated(array $servers): void
    {
        $paths = [];
        $stores = [];

        foreach ($servers as $name => $server) {
            if ($server['transports']['http']) {
                $path = $this->httpPath($name, $server);
                if (isset($paths[$path])) {
                    throw new LogicException(\sprintf('The MCP servers "%s" and "%s" are both configured on the HTTP path "%s". Give each server its own "http.path".', $paths[$path], $name, $path));
                }
                $paths[$path] = $name;
            }

            $session = $server['session'];
            $key = match ($session['store']) {
                'file' => 'file:'.$this->sessionDirectory($name, $session),
                'cache' => 'cache:'.$session['cache_pool'].':'.$this->sessionPrefix($name, $session),
                'framework' => 'framework:'.$this->sessionPrefix($name, $session),
                default => null,
            };

            if (null === $key) {
                continue;
            }

            if (isset($stores[$key])) {
                throw new LogicException(\sprintf('The MCP servers "%s" and "%s" share the same session storage. Sessions are not namespaced by server, so a session created on one would be accepted by the other; give each server its own "session.directory" or "session.prefix".', $stores[$key], $name));
            }
            $stores[$key] = $name;
        }
    }

    /**
     * @param list<array{src: string, mime_type: string|null, sizes: list<string>}> $icons
     *
     * @return list<Definition>|null
     */
    private function iconDefinitions(array $icons): ?array
    {
        if ([] === $icons) {
            // Not an empty array: the SDK would advertise "icons": [] in the initialize result.
            return null;
        }

        return array_map(
            static fn (array $icon): Definition => new Definition(Icon::class, [$icon['src'], $icon['mime_type'], $icon['sizes']]),
            $icons,
        );
    }

    private function configureApps(ContainerBuilder $builder): void
    {
        $builder->registerAttributeForAutoconfiguration(
            AsMcpApp::class,
            static function (ChildDefinition $definition, AsMcpApp $attribute, \Reflector $reflector): void {
                $definition->addTag('mcp.app');
            }
        );

        // The Twig-backed renderer (used for template-based apps) is only available when Twig is.
        // Aliased to its class so custom #[AsMcpApp] handlers can autowire it.
        if (class_exists(Environment::class)) {
            $builder->register(McpAppRenderer::SERVICE_ID, McpAppRenderer::class)
                ->setArguments([new Reference('twig')]);
            $builder->setAlias(McpAppRenderer::class, McpAppRenderer::SERVICE_ID);
        }
    }

    /**
     * The tag records which method carries the attribute, so {@see McpPass} can reflect it at compile
     * time and register the element with the server builder (replacing file-based discovery).
     */
    private function registerMcpAttributes(ContainerBuilder $builder): void
    {
        $mcpAttributes = [
            McpTool::class => 'mcp.tool',
            McpPrompt::class => 'mcp.prompt',
            McpResource::class => 'mcp.resource',
            McpResourceTemplate::class => 'mcp.resource_template',
        ];

        foreach ($mcpAttributes as $attributeClass => $tag) {
            $builder->registerAttributeForAutoconfiguration(
                $attributeClass,
                static function (ChildDefinition $definition, object $attribute, \Reflector $reflector) use ($tag, $attributeClass): void {
                    if ($reflector instanceof \ReflectionMethod) {
                        $definition->addTag($tag, ['method' => $reflector->getName()]);

                        return;
                    }

                    if ($reflector instanceof \ReflectionClass && !$reflector->hasMethod('__invoke')) {
                        throw new LogicException(\sprintf('The class "%s" uses #[%s] as a class-level attribute but has no "__invoke()" method. Add an __invoke() method or move the attribute to a method.', $reflector->getName(), $attributeClass));
                    }

                    $definition->addTag($tag, ['method' => '__invoke']);
                }
            );
        }
    }

    /**
     * @param array{store: string, directory: string|null, cache_pool: string, prefix: string|null, ttl: int, lock: array{enabled: bool, factory: string|null, timeout: float, ttl: float}} $session
     */
    private function configureSessionStore(string $name, array $session, ContainerBuilder $container): string
    {
        $id = \sprintf('mcp.server.%s.session.store', $name);
        $prefix = $this->sessionPrefix($name, $session);

        if ('memory' === $session['store']) {
            $container->register($id, InMemorySessionStore::class)
                ->setArguments([$session['ttl']]);

            return $id;
        }

        if ('cache' === $session['store']) {
            $this->registerDefaultCachePool($session['cache_pool'], self::DEFAULT_SESSION_CACHE_POOL, $container);

            $container->register($id, SessionStoreInterface::class)
                ->setFactory([CacheStoreFactory::class, 'sessionStore'])
                ->setArguments([new Reference($session['cache_pool']), $prefix, $session['ttl']]);

            return $id;
        }

        if ('framework' === $session['store']) {
            $container->register($id, FrameworkSessionStore::class)
                ->setArguments([new Reference('session.handler'), $prefix, $session['ttl']]);

            return $id;
        }

        $container->register($id, FileSessionStore::class)
            ->setArguments([$this->sessionDirectory($name, $session), $session['ttl']]);

        return $id;
    }

    /**
     * @param array{store: string, directory: string|null, cache_pool: string, prefix: string|null, ttl: int, lock: array{enabled: bool, factory: string|null, timeout: float, ttl: float}} $session
     */
    private function configureSessionLock(string $name, array $session, ContainerBuilder $container): string
    {
        $id = \sprintf('mcp.server.%s.session.lock', $name);

        if (null !== $session['lock']['factory']) {
            $container->register($id, SymfonyLockSessionLock::class)
                ->setArguments([
                    new Reference($session['lock']['factory']),
                    $session['lock']['timeout'],
                    $session['lock']['ttl'],
                    $this->sessionPrefix($name, $session).'session-',
                    new Reference('logger'),
                ])
                ->addTag('monolog.logger', ['channel' => 'mcp']);

            return $id;
        }

        $container->register($id, FileSessionLock::class)
            ->setArguments([
                $this->sessionDirectory($name, $session),
                $session['lock']['timeout'],
                new Reference('logger'),
            ])
            ->addTag('monolog.logger', ['channel' => 'mcp']);

        return $id;
    }

    /**
     * @param array{directory: string|null, ...} $session
     */
    private function sessionDirectory(string $name, array $session): string
    {
        return $session['directory'] ?? '%kernel.cache_dir%/mcp-sessions/'.$name;
    }

    /**
     * @param array{prefix: string|null, ...} $session
     */
    private function sessionPrefix(string $name, array $session): string
    {
        return $session['prefix'] ?? \sprintf('mcp-%s-', $name);
    }
}
