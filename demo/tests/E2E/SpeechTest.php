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
 * The microphone of the browser is faked by Chrome, which loops the audio fixture of the monorepo,
 * see E2ETestCase. Without it, the speech-to-text model would only receive silence.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SpeechTest extends E2ETestCase
{
    public function testTalkingToTheBotIsAnsweredWithAudio()
    {
        $this->startWorker();

        $this->visit('/agents/speech');
        $this->assertSelectorTextContains('#welcome h4', 'Talk to the other demos');

        $this->click('#micro-start');
        $this->client->waitForVisibility('#micro-stop');

        // Give the fake microphone time to record the whole audio fixture.
        sleep(4);

        $this->click('#micro-stop');

        // The worker transcribes and answers in the background, Mercure pushes the answer as audio.
        $this->waitForElementCount('#chat-body audio', 1);
        $this->waitForRemoval('[data-pending]');

        // The question is transcribed by the speech-to-text model and shown as user message.
        $this->assertNotSame('', $this->textOf('#chat-body .user-message:not(.loading)'));

        // The answer of the agent is converted to speech, and played back as audio element.
        $this->assertSelectorExists('#chat-body audio[autoplay][src^="data:audio"]');

        // Only the arriving answer is played, not the one of a reloaded conversation.
        $this->client->reload();
        $this->client->waitForVisibility('#chat-body');
        $this->assertSelectorExists('#chat-body audio[src^="data:audio"]');
        $this->assertSelectorNotExists('#chat-body audio[autoplay]');
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
