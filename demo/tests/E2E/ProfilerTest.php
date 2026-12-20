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
 * the Symfony AI panel. The recipe chat is used as example, because its agent runs in the streaming
 * request, while the agents with tools run in the Messenger worker.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ProfilerTest extends E2ETestCase
{
    public function testPanelReportsTheAgentCall()
    {
        $this->visit('/structured/recipe');
        $this->chat('A quick vegetarian pasta recipe, please.');
        $this->waitForElementCount('#recipe-stream-target h2');
        $this->waitForRemoval('#recipe-stream-source');

        // The agent is called in the streaming request, the last one that hits the profiler.
        $panel = $this->openAiPanel();

        $this->assertSelectorTextContains('#collector-content', 'Platform Calls');
        $this->assertSelectorTextContains('#collector-content', 'Tools');
        $this->assertSelectorTextContains('#collector-content', 'Tool Calls');

        $calls = $panel->platformCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('gpt-6-luna', $calls[0]['model']);
        $this->assertStringContainsString('System:', $calls[0]['input']);
        $this->assertStringContainsString('User:', $calls[0]['input']);

        // The platform reports the token usage of every call back as metadata.
        $this->assertStringContainsString('token_usage', $calls[0]['metadata']);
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
