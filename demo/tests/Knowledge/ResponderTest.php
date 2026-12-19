<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Knowledge;

use App\Knowledge\Responder;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = <<<'TWIG'
        {% block step_added %}added {{ index }}: {{ step.type }} {{ step.text }}{% endblock %}
        {% block step_updated %}updated {{ index }}: {{ step.text }}{% endblock %}
        {% block answer_updated %}answer: {{ answer }}{% endblock %}
        TWIG;

    public function testEveryStepOfTheResearchIsPublished()
    {
        $messages = self::conversation(Message::ofUser('Who created Symfony?'));
        $options = [];

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryStart()),
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryDelta('Let me')),
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryDelta(' look.')),
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_1', 'wikipedia_search', ['query' => 'Symfony'])),
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_2', 'wikipedia_article', ['title' => 'Symfony'])),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Fabien')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta(' Potencier.')),
            new Result(new TextResult('Fabien Potencier.'), $messages->with(Message::ofAssistant('Fabien Potencier.'))),
        ], static function (MessageBag $input, array $callOptions) use (&$options): void {
            $options = $callOptions;
        }));

        $response = $responder->respond($this->turn($messages, self::TEMPLATE, ['tools' => ['clock', 'wikipedia_search', 'wikipedia_article']]))->latestAs(Role::Assistant);

        $this->assertSame([
            'added 0: commentary ',
            'updated 0: Let me',
            'updated 0: Let me look.',
            'added 1: tool Searching Wikipedia for "Symfony"',
            'added 2: tool Reading the article "Symfony"',
            'answer: Fabien',
            'answer: Fabien Potencier.',
        ], $this->published);

        // only the tools of the selected sources are offered to the model
        $this->assertSame(['clock', 'wikipedia_search', 'wikipedia_article'], $options['tools']);

        $this->assertSame('Fabien Potencier.', $response->asText());
        $this->assertSame([
            ['type' => 'commentary', 'text' => 'Let me look.'],
            ['type' => 'tool', 'text' => 'Searching Wikipedia for "Symfony"', 'icon' => 'wikipedia'],
            ['type' => 'tool', 'text' => 'Reading the article "Symfony"', 'icon' => 'wikipedia'],
        ], $response->getMetadata()->get('steps'));
    }
}
