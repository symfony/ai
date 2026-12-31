<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Multimodal\ImageEdit;

use App\Multimodal\ImageEdit\Pictures;
use App\Multimodal\ImageEdit\Responder;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;

final class ResponderTest extends TestCase
{
    use TurnTrait;

    /**
     * @var list<array{prompt: string, image: string, options: array<string, mixed>}>
     */
    private array $requests = [];

    public function testFirstEditStartsFromTheGivenPicture()
    {
        $messages = self::conversation(Message::ofUser(new Text('Add a hat'), new Image('original', 'image/jpeg')));

        $answer = $this->createResponder()->respond($this->turn($messages, ''))->latestAs(Role::Assistant);

        $this->assertSame('Add a hat', $this->requests[0]['prompt']);
        $this->assertSame('original', $this->requests[0]['image']);
        $this->assertSame('jpeg', $this->requests[0]['options']['output_format']);
        $this->assertSame('Here you go.', $answer->asText());
        $this->assertSame('data:image/jpeg;base64,'.base64_encode('edited'), $answer->getMetadata()->get('picture'));
    }

    public function testNextEditStartsFromThePreviousResult()
    {
        $edited = Message::ofAssistant('Here you go.');
        $edited->getMetadata()->add('picture', 'data:image/jpeg;base64,'.base64_encode('edited'));
        $messages = self::conversation(
            Message::ofUser(new Text('Add a hat'), new Image('original', 'image/jpeg')),
            $edited,
            Message::ofUser('Make it red'),
        );

        $messages = $this->createResponder()->respond($this->turn($messages, ''));

        $this->assertSame('Make it red', $this->requests[0]['prompt']);
        $this->assertSame('edited', $this->requests[0]['image']);
        $this->assertSame('edited', Pictures::latest($messages)?->asBinary());
    }

    private function createResponder(): Responder
    {
        return new Responder(MockPlatformFactory::createPlatform(function (Model $model, string $prompt, array $options): BinaryResult {
            $providerOptions = $options[PlatformOptions::PROVIDER_OPTIONS];
            $image = $providerOptions['image'];
            \assert($image instanceof Image);
            $this->requests[] = ['prompt' => $prompt, 'image' => $image->asBinary(), 'options' => $providerOptions];

            return new BinaryResult('edited', 'image/jpeg');
        }));
    }
}
