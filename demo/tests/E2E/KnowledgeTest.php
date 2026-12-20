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

use Facebook\WebDriver\WebDriver;
use Facebook\WebDriver\WebDriverBy;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class KnowledgeTest extends E2ETestCase
{
    public function testResearchIsPushedToTheBrowserViaMercure()
    {
        $this->startWorker();

        $this->visit('/knowledge?sources=wikipedia');
        $this->assertSelectorCount(1, '.source-toggle[aria-pressed="true"]');

        $this->chat('What is the Symfony framework? Answer in one sentence.');

        // The worker narrates each step before taking it, and Mercure pushes it while the research runs.
        $this->waitForElementCount('[id^="research-steps-"] .research-step-commentary');
        $this->waitForElementCount('[id^="research-steps-"] .research-step-tool');

        // What the model answers is up to the articles it reads, so only the grounding is asserted:
        // an answer about the topic, and the sources the agent used for it.
        $this->waitForRemoval('[id^="research-answer-"]');
        $this->assertStringContainsString('Symfony', $this->waitForBotMessage());

        $this->assertSelectorExists('#chat-body .research-log .research-step-tool');
        $this->assertSelectorExists('#chat-body .message-sources .source-pill');
        $this->assertSelectorExists('#chat-body a[href*="wikipedia.org"]');

        // A follow-up continues the stored conversation
        $this->chat('Who created it? Answer in one sentence.');
        $this->assertStringNotContainsString('Sorry, something went wrong', $this->waitForBotMessage(2));
    }

    public function testSourcesAreToggled()
    {
        $this->visit('/knowledge');
        $this->assertSelectorCount(4, '.source-toggle[aria-pressed="true"]');

        foreach (['blog', 'wikipedia', 'youtube', 'document'] as $count => $source) {
            $this->click(\sprintf('.source-toggle[data-live-source-param="%s"]', $source));
            $this->client->wait(10)->until(
                static fn (WebDriver $driver) => 3 - $count === \count($driver->findElements(WebDriverBy::cssSelector('.source-toggle[aria-pressed="true"]'))) ?: null,
            );
        }

        // Without any source, the agent still answers, only without tools of a source
        $this->assertSelectorAttributeContains('#chat-message', 'placeholder', 'Ask without any source');
        $this->assertSelectorIsEnabled('#chat-message');
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
