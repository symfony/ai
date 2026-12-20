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
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class McpTest extends E2ETestCase
{
    public function testTheAgentAnswersWithToolsOfARemoteMcpServer()
    {
        $this->startWorker();

        $this->visit('/agents/mcp');
        $this->assertSelectorTextContains('#welcome h4', 'Remote MCP Servers');

        // The weather server needs no exact identifier looked up first.
        $this->chat('What is the weather in Berlin right now?');

        // The worker answers in the background, and Mercure pushes every call of a remote tool while it runs.
        $this->waitForElementCount('[id^="mcp-tool-calls-"] .research-step-tool');

        // The agent knows nothing on its own, so an answer means the remote tool ran.
        $this->assertStringContainsString('Berlin', $this->waitForBotMessage());

        // The answer is grounded in the weather server, whose tools carry its prefix.
        $this->assertStringContainsString('weather_', $this->textOf('#chat-body .research-log .research-step-tool'));
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
