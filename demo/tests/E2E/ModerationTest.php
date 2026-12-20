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
final class ModerationTest extends E2ETestCase
{
    public function testCommentGetsADecisionAndReactions()
    {
        $this->visit('/structured/moderation');

        $this->click('.chat-prompt');
        $this->waitForElementCount('.moderation-comment .moderation-decision');

        $this->assertSelectorIsVisible('.moderation-decision');
        $this->assertMatchesRegularExpression('/^(Allowed|Flagged for review|Rejected) · [01]\.\d\d$/', $this->textOf('.moderation-decision'));
        $this->assertSelectorCount(4, '.moderation-reaction');

        $panel = $this->openAiPanel();
        $panel->assertPlatformCall('jev-latest');
    }

    protected function requiredApiKeys(): array
    {
        return ['TYPESAFE_API_KEY'];
    }
}
