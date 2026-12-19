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
 * Answers with the fake microphone of Chrome, see E2ETestCase, so only the voice input is covered:
 * judging the answers needs a TypeSafe key as well.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class PartyGameTest extends E2ETestCase
{
    public function testSpokenAnswerIsTranscribedForConfirmation()
    {
        $this->visit('/party-game');

        foreach (['Alice', 'Bob'] as $count => $player) {
            $this->type('input[name="nameInput"]', $player);
            $this->click('.party-name-row button[type="submit"]');
            $this->waitForElementCount('.party-chip', $count + 1);
        }

        $this->click('button[data-live-action-param="startGame"]');
        $this->waitForElementCount('button[data-live-action-param="beginPassing"]');
        $this->click('button[data-live-action-param="beginPassing"]');
        $this->waitForElementCount('button[data-live-action-param="imHere"]');
        $this->click('button[data-live-action-param="imHere"]');
        $this->waitForElementCount('#party-mic-btn');

        $this->click('#party-mic-btn');
        $this->client->waitForElementToContain('#party-mic-btn', 'Stop recording');

        // Give the fake microphone time to record the whole audio fixture.
        sleep(4);

        $this->click('#party-mic-btn');
        $this->waitForElementCount('.party-voice-heard');

        $this->assertNotSame('', trim($this->textOf('.party-voice-heard'), ' “”'));
        $this->assertSelectorNotExists('.party-tag-unedited');

        $panel = $this->openAiPanel(platformCalls: 2);

        // Transcription of the recording, and the cleanup of the transcript.
        $panel->assertMetrics(platformCalls: 2);
        $panel->assertPlatformCall('whisper-1', tokenUsage: false);
        $panel->assertPlatformCall('gpt-6-luna');
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
