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
final class PartyGameTest extends E2ETestCase
{
    public function testTypedAnswersAreJudged()
    {
        $this->visit('/structured/party-game');

        foreach (['Alice', 'Bob'] as $count => $player) {
            $this->type('input[name="nameInput"]', $player);
            $this->click('.party-name-row button[type="submit"]');
            $this->waitForElementCount('.party-chip', $count + 1);
        }

        $this->click('button[data-live-action-param="startGame"]');
        $this->waitForElementCount('button[data-live-action-param="beginPassing"]');
        $this->click('button[data-live-action-param="beginPassing"]');

        foreach (['My dog ate it, he was very hungry.', 'A dragon flew by and took it, I swear.'] as $answer) {
            $this->waitForElementCount('button[data-live-action-param="imHere"]');
            $this->click('button[data-live-action-param="imHere"]');
            $this->waitForElementCount('#party-answer');
            $this->type('#party-answer', $answer);
            $this->click('.party-actions button[type="submit"]');
        }

        $this->waitForElementCount('#party-reveal-card');

        $panel = $this->openAiPanel(platformCalls: 2);

        // One decision call per answer.
        $panel->assertMetrics(platformCalls: 2);
        $panel->assertPlatformCall('jev-latest');
    }

    protected function requiredApiKeys(): array
    {
        return ['TYPESAFE_API_KEY'];
    }
}
