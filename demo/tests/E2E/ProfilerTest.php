<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\E2E;

/**
 * Verifies the profiler integration of the AI bundle itself: the toolbar block, and the sections of
 * the Symfony AI panel. The blog bot is used as example, because it exercises an agent, a tool, and
 * the vectorization of the search query in a single request.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ProfilerTest extends E2ETestCase
{
    public function testToolbarAndPanelReportTheAgentCall()
    {
        if (!Store::isAvailable()) {
            $this->markTestSkipped('The database of the demo is not reachable, start it with "docker compose up -d".');
        }

        Store::ensureIndexed();

        $this->visit('/blog');
        $this->chat('What happened in the last week of Symfony?');
        $this->waitForBotMessage();

        // The toolbar is replaced with the one of the live component request, which called the agent.
        $this->client->waitForVisibility('.sf-toolbar-block-ai');

        $toolbarCalls = $this->textOf('.sf-toolbar-block-ai .sf-toolbar-value');
        $this->assertSelectorExists('.sf-toolbar-block-ai a[href*="panel=ai"]');

        $panel = $this->openAiPanel(platformCalls: 3);

        $this->assertSelectorTextContains('#collector-content', 'Platform Calls');
        $this->assertSelectorTextContains('#collector-content', 'Tools');
        $this->assertSelectorTextContains('#collector-content', 'Tool Calls');

        // Two calls of the agent and the vectorization of the search query - more if the model searches again.
        $this->assertGreaterThanOrEqual(3, \count($panel->platformCalls()));
        $this->assertStringContainsString((string) \count($panel->platformCalls()), $toolbarCalls);
        $calls = array_values(array_filter($panel->platformCalls(), static fn (array $call) => 'gpt-6-luna' === $call['model']));
        $this->assertGreaterThanOrEqual(2, \count($calls));

        // First call: the conversation, resulting in the tool call of the agent.
        $this->assertSame('gpt-6-luna', $calls[0]['model']);
        $this->assertStringContainsString('System:', $calls[0]['input']);
        $this->assertStringContainsString('User:', $calls[0]['input']);
        $this->assertStringContainsString('similarity_search', $calls[0]['options']);
        $this->assertStringContainsString('Tool call', $calls[0]['result']);

        // Second call: the result of the tool is sent back to the model.
        $this->assertStringContainsString('Tool:', $calls[1]['input']);

        // The platform reports the token usage of every call back as metadata.
        foreach ($panel->platformCalls() as $call) {
            $this->assertStringContainsString('token_usage', $call['metadata']);
        }

        // The tool of the agent is registered, and the actual call of it is a step of the trace.
        $panel->assertToolRegistered('similarity_search');
        $this->assertSelectorExists('#collector-content .ai-step-tool');
    }

    public function testToolbarShowsNoAiBlockWithoutPlatformCall()
    {
        $this->client->waitForVisibility('.sf-toolbar-block-config');

        $this->assertSelectorNotExists('.sf-toolbar-block-ai');
    }

    public function testPanelIsEmptyForRequestsWithoutPlatformCall()
    {
        $panel = $this->openAiPanel(platformCalls: 0);

        $panel->assertMetrics(platformCalls: 0, toolCalls: 0);
        $this->assertSelectorNotExists('#collector-content .ai-step');
        $this->assertSame([], $panel->platformCalls());
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
