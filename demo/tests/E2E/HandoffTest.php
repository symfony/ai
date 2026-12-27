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
final class HandoffTest extends E2ETestCase
{
    public function testTheQuestionIsHandedOffToTheSpecialistThatAnswers()
    {
        $this->startWorker();

        $this->visit('/agents/handoff');
        $this->assertSelectorTextContains('#welcome h4', 'Elephant Hosting Support');

        $this->chat('How much is the Herd plan per month?');

        // Only the prompt of the billing agent contains the price.
        $this->assertStringContainsString('29', $this->waitForBotMessage());
        $this->assertStringContainsString('Billing', $this->textOf('#chat-body .research-log summary'));

        // The next question is routed on its own.
        $this->chat('My app shows a 502 error since the last deployment');
        $this->assertStringContainsString('502', $this->waitForBotMessage(2));
        $this->assertStringContainsString('Technical', $this->textOf('#chat-body .research-log summary', 1));
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
