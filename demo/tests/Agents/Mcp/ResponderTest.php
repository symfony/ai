<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Agents\Mcp;

use App\Agents\Mcp\Responder;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = <<<'TWIG'
        {% block tool_called %}tool: {{ tool }}{% endblock %}
        {% block answer_updated %}answer: {{ answer }}{% endblock %}
        TWIG;

    public function testEveryToolCallAndTheAnswerArePublished()
    {
        $messages = self::conversation(Message::ofUser('Weather in Berlin?'));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_1', 'weather_get_weather', ['city' => 'Berlin'])),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Sunny')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta(' and warm.')),
            new Result(new TextResult('Sunny and warm.'), $messages->with(Message::ofAssistant('Sunny and warm.'))),
        ]));

        $response = $responder->respond($this->turn($messages, self::TEMPLATE))->latestAs(Role::Assistant);

        $this->assertSame(['tool: weather_get_weather', 'answer: Sunny', 'answer: Sunny and warm.'], $this->published);
        $this->assertSame('Sunny and warm.', $response->asText());
        $this->assertSame(['weather_get_weather'], $response->getMetadata()->get('tool_calls'));
    }
}
