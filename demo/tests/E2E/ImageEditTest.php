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
final class ImageEditTest extends E2ETestCase
{
    public function testPictureIsEditedInTheWorker()
    {
        $this->startWorker();

        $this->visit('/multimodal/image-editing');
        $this->assertSelectorTextContains('#welcome h4', 'Edit a Picture');

        // The composer stays disabled until a picture to start from is picked.
        $this->click('.image-edit-preset');
        $this->client->waitForVisibility('#chat-message:not([disabled])');

        $this->chat('Add a small red hat.');

        // The original picture is part of the instruction, the edited one is pushed via Mercure.
        $this->waitForElementCount('#chat-body img[alt="Original picture"]');
        $this->waitForElementCount('#chat-body img[alt="Edited picture"]', 1, 300);

        $edited = $this->crawler()->filter('#chat-body img[alt="Edited picture"]')->attr('src');
        $this->assertStringStartsWith('/multimodal/image-editing/image/', (string) $edited);
    }

    protected function requiredApiKeys(): array
    {
        return ['OPENAI_API_KEY'];
    }
}
