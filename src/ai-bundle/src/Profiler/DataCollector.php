<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\AiBundle\Profiler;

use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\TraceableToolbox;
use Symfony\AI\Agent\TraceableAgent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\JobResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\AI\Store\TraceableStore;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @phpstan-import-type PlatformCallData from TraceablePlatform
 * @phpstan-import-type MessageStoreData from TraceableMessageStore
 * @phpstan-import-type StoreData from TraceableStore
 *
 * @phpstan-type CollectedCaller array{agent: string, run: int|null}
 * @phpstan-type Dependencies array{
 *     agents: array<string, array{platforms: list<string>, tools: array<string, string|null>, stores: list<string>}>,
 *     toolboxes: array<string, array<string, string|null>>,
 *     unassigned_tools: list<string>,
 * }
 * @phpstan-type CollectedAgentData array{
 *     input: string|MessageBag|UserMessage,
 *     options: array<string, mixed>,
 *     called_at: \DateTimeImmutable,
 *     agent: string,
 * }
 * @phpstan-type CollectedPlatformCallData array{
 *     model: string,
 *     input: array<mixed>|string|object,
 *     options: array<string, mixed>,
 *     result: string|iterable<mixed>|object|null,
 *     result_type: 'tool_calls'|'vectors'|'job'|'binary'|'text'|'error',
 *     metadata: Metadata,
 *     error?: array{class: class-string, message: string},
 *     callers: list<CollectedCaller>,
 *     platform: string,
 *     known_messages: int,
 *     tool_results: array<string, ToolResult>,
 * }
 * @phpstan-type CollectedBinaryResultData array{
 *     mime_type: string|null,
 *     size: int,
 *     data_uri: string|null,
 * }
 */
final class DataCollector extends AbstractDataCollector implements LateDataCollectorInterface
{
    /**
     * @var TraceablePlatform[]
     */
    private readonly array $platforms;

    /**
     * @var TraceableToolbox[]
     */
    private readonly array $toolboxes;

    /**
     * @var ToolboxInterface[]
     */
    private readonly array $toolSources;

    /**
     * @var TraceableMessageStore[]
     */
    private readonly array $messageStores;

    /**
     * @var TraceableAgent[]
     */
    private readonly array $agents;

    /**
     * @var TraceableStore[]
     */
    private readonly array $stores;

    /**
     * @param iterable<TraceablePlatform>     $platforms
     * @param iterable<TraceableToolbox>      $toolboxes
     * @param iterable<ToolboxInterface>      $toolSources
     * @param iterable<TraceableMessageStore> $messageStores
     * @param iterable<TraceableAgent>        $agents
     * @param iterable<TraceableStore>        $stores
     * @param Dependencies|array{}            $dependencies  the platforms, tools and stores of each agent and the tools of each toolbox
     */
    public function __construct(
        iterable $platforms,
        iterable $toolboxes,
        iterable $toolSources,
        iterable $messageStores,
        iterable $agents,
        iterable $stores,
        private readonly array $dependencies = [],
    ) {
        $this->platforms = iterator_to_array($platforms);
        $this->toolboxes = iterator_to_array($toolboxes);
        $this->toolSources = iterator_to_array($toolSources);
        $this->messageStores = iterator_to_array($messageStores);
        $this->agents = iterator_to_array($agents);
        $this->stores = iterator_to_array($stores);
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        // Deferred to lateCollect() to avoid blocking the response.
    }

    public function lateCollect(): void
    {
        $agentCalls = [];
        $agentRuns = [];
        foreach ($this->agents as $id => $agent) {
            $agentRuns[$agent->getName()] = ['id' => (string) $id, 'offset' => \count($agentCalls)];
            foreach ($agent->getCalls() as $call) {
                $agentCalls[] = $call + ['agent' => (string) $id];
            }
        }

        $platformCalls = [];
        foreach ($this->platforms as $id => $platform) {
            foreach ($this->awaitCallResults($platform) as $call) {
                $platformCalls[] = $call + ['platform' => (string) $id];
            }
        }
        foreach ($platformCalls as $key => $call) {
            $platformCalls[$key]['callers'] = $this->resolveCallers($call['callers'] ?? [], $agentRuns);
        }

        $this->data = [
            'instances' => [
                'platform' => $this->describeInstances($this->platforms),
                'toolbox' => $this->describeInstances($this->toolboxes),
                'message_store' => $this->describeInstances($this->messageStores),
                'agent' => $this->describeInstances($this->agents),
                'store' => $this->describeInstances($this->stores),
            ],
            'dependencies' => $this->dependencies,
            'tools' => $this->getAllTools(),
            'platform_calls' => $platformCalls,
            'tool_calls' => array_merge(...array_values(array_map(static fn (TraceableToolbox $toolbox) => $toolbox->getCalls(), $this->toolboxes))),
            'messages' => array_merge(...array_values(array_map(static fn (TraceableMessageStore $messageStore): array => $messageStore->getCalls(), $this->messageStores))),
            'agents' => $agentCalls,
            'stores' => array_merge(...array_values(array_map(static fn (TraceableStore $store): array => $store->getCalls(), $this->stores))),
        ];
    }

    public function getName(): string
    {
        return 'ai';
    }

    public static function getTemplate(): string
    {
        return '@Ai/data_collector.html.twig';
    }

    /**
     * @return CollectedPlatformCallData[]
     */
    public function getPlatformCalls(): array
    {
        // Linked on read to keep tool results out of the stored profile twice.
        return $this->linkPlatformCalls($this->data['platform_calls'] ?? [], $this->getToolCalls());
    }

    public function hasCalls(): bool
    {
        return [] !== $this->getPlatformCalls()
            || [] !== $this->getToolCalls()
            || [] !== $this->getAgents()
            || [] !== $this->getStores()
            || [] !== $this->getMessages();
    }

    /**
     * @return list<string>
     */
    public function getConfiguredPlatforms(): array
    {
        return $this->data['instances']['platform'] ?? [];
    }

    /**
     * @return list<string>
     */
    public function getConfiguredToolboxes(): array
    {
        return $this->data['instances']['toolbox'] ?? [];
    }

    /**
     * @return list<string>
     */
    public function getConfiguredMessageStores(): array
    {
        return $this->data['instances']['message_store'] ?? [];
    }

    /**
     * @return list<string>
     */
    public function getConfiguredAgents(): array
    {
        return $this->data['instances']['agent'] ?? [];
    }

    /**
     * @return list<string>
     */
    public function getConfiguredStores(): array
    {
        return $this->data['instances']['store'] ?? [];
    }

    /**
     * @return Tool[]
     */
    public function getTools(): array
    {
        return $this->data['tools'] ?? [];
    }

    /**
     * @return ToolResult[]
     */
    public function getToolCalls(): array
    {
        return $this->data['tool_calls'] ?? [];
    }

    /**
     * @return MessageStoreData[]
     */
    public function getMessages(): array
    {
        return $this->data['messages'] ?? [];
    }

    /**
     * @return CollectedAgentData[]
     */
    public function getAgents(): array
    {
        return $this->data['agents'] ?? [];
    }

    /**
     * @return StoreData[]
     */
    public function getStores(): array
    {
        return $this->data['stores'] ?? [];
    }

    /**
     * @return Dependencies|array{}
     */
    public function getDependencies(): array
    {
        return $this->data['dependencies'] ?? [];
    }

    /**
     * The indexed tagged iterators key every traceable service by the id of the decorated service.
     *
     * @param array<array-key, object> $instances
     *
     * @return list<string>
     */
    private function describeInstances(array $instances): array
    {
        return array_map(\strval(...), array_keys($instances));
    }

    /**
     * @return Tool[]
     */
    private function getAllTools(): array
    {
        $uniqueTools = [];

        foreach ($this->toolSources as $toolbox) {
            // Only what is already listed: describing the setup must not open a connection.
            $tools = $toolbox instanceof DeferredToolbox ? $toolbox->getLoadedTools() : $toolbox->getTools();

            foreach ($tools as $tool) {
                $reference = $tool->getReference();
                $key = $tool->getName().'::'.$reference->getClass().'::'.$reference->getMethod();

                if (!isset($uniqueTools[$key])) {
                    $uniqueTools[$key] = $tool;
                }
            }
        }

        return array_values($uniqueTools);
    }

    /**
     * @param list<array{agent: string, call: int}>         $callers
     * @param array<string, array{id: string, offset: int}> $agentRuns
     *
     * @return list<CollectedCaller>
     */
    private function resolveCallers(array $callers, array $agentRuns): array
    {
        $resolved = [];
        foreach ($callers as $caller) {
            $run = $agentRuns[$caller['agent']] ?? null;
            if (null === $run) {
                $resolved[] = ['agent' => $caller['agent'], 'run' => null];
                continue;
            }

            $resolved[] = ['agent' => $run['id'], 'run' => $run['offset'] + $caller['call'] + 1];
        }

        return $resolved;
    }

    /**
     * @param array<array<string, mixed>> $platformCalls
     * @param ToolResult[]                $toolCalls
     *
     * @return CollectedPlatformCallData[]
     */
    private function linkPlatformCalls(array $platformCalls, array $toolCalls): array
    {
        $toolResults = [];
        foreach ($toolCalls as $toolResult) {
            $toolResults[$toolResult->getToolCall()->getId()] = $toolResult;
        }

        $previousInputs = [];
        foreach ($platformCalls as $key => $call) {
            $call['known_messages'] = 0;
            if ($call['input'] instanceof MessageBag) {
                $messageIds = array_map(static fn (MessageInterface $message): string => $message->getId()->toRfc4122(), $call['input']->getMessages());
                foreach ($previousInputs as $previousIds) {
                    $call['known_messages'] = max($call['known_messages'], $this->countCommonPrefix($previousIds, $messageIds));
                }
                $previousInputs[] = $messageIds;
            }

            $call['tool_results'] = [];
            if ('tool_calls' === $call['result_type']) {
                foreach ($call['result'] as $toolCall) {
                    if ($toolCall instanceof ToolCall && isset($toolResults[$toolCall->getId()])) {
                        $call['tool_results'][$toolCall->getId()] = $toolResults[$toolCall->getId()];
                    }
                }
            }

            $platformCalls[$key] = $call;
        }

        return $platformCalls;
    }

    /**
     * @param list<string> $previousIds
     * @param list<string> $messageIds
     */
    private function countCommonPrefix(array $previousIds, array $messageIds): int
    {
        $count = 0;
        $limit = min(\count($previousIds), \count($messageIds));
        while ($count < $limit && $previousIds[$count] === $messageIds[$count]) {
            ++$count;
        }

        return $count;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function awaitCallResults(TraceablePlatform $platform): array
    {
        $calls = $platform->getCalls();
        $resultCache = $platform->getResultCache();
        foreach ($calls as $key => $call) {
            try {
                $result = $call['result']->getResult();

                if (isset($resultCache[$result])) {
                    $call['result'] = $resultCache[$result];
                    $call['result_type'] = 'text';
                } else {
                    $call['result'] = $this->unwrapNestedResults($result);
                    $call['result_type'] = match (true) {
                        $result instanceof ToolCallResult => 'tool_calls',
                        $result instanceof VectorResult => 'vectors',
                        $result instanceof JobResult => 'job',
                        $result instanceof BinaryResult => 'binary',
                        default => 'text',
                    };
                }

                $call['metadata'] = $result->getMetadata();
            } catch (\Throwable $exception) {
                // Recording instead of re-throwing prevents replacing the user's response with a 500 during kernel.response.
                $call['result'] = null;
                $call['result_type'] = 'error';
                $call['metadata'] = new Metadata();
                $call['error'] = ['class' => $exception::class, 'message' => $exception->getMessage()];
            }

            $calls[$key] = $call;
        }

        return $calls;
    }

    /**
     * Nested parts carry the raw HTTP response, which cannot be serialized into the profile.
     */
    private function unwrapNestedResults(mixed $result): mixed
    {
        if ($result instanceof JobResult) {
            // Jobs have no result yet other than a handle to follow up on.
            return $result->getContent()->toArray();
        }

        if ($result instanceof StreamResult) {
            return null;
        }

        if ($result instanceof BinaryResult) {
            return $this->describeBinaryResult($result);
        }

        if ($result instanceof ResultInterface) {
            return $this->unwrapNestedResults($result->getContent());
        }

        if (\is_array($result)) {
            return array_map($this->unwrapNestedResults(...), $result);
        }

        return $result;
    }

    /**
     * Only media the browser can play inline is kept, any other binary would bloat the profile without being viewable.
     *
     * @return CollectedBinaryResultData
     */
    private function describeBinaryResult(BinaryResult $result): array
    {
        $mimeType = $result->getMimeType();
        $isPlayable = null !== $mimeType && 1 === preg_match('#^(audio|image|video)/#', $mimeType);

        return [
            'mime_type' => $mimeType,
            'size' => \strlen($result->getContent()),
            'data_uri' => $isPlayable ? $result->toDataUri() : null,
        ];
    }
}
