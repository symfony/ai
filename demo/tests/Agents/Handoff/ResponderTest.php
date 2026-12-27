<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Agents\Handoff;

use App\Agents\Handoff\Responder;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\MultiAgent\Handoff\Decision;
use Symfony\AI\Agent\MultiAgent\MultiAgent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;

/**
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = <<<'TWIG'
        {% block handed_off %}{{ handoff.specialist }}: {{ handoff.reasoning }}{% endblock %}
        {% block answer_updated %}answer: {{ answer }}{% endblock %}
        TWIG;

    #[DataProvider('provideDecisions')]
    public function testTheHandoffAndTheAnswerArePublished(string $agentName, string $specialist)
    {
        $messages = self::conversation(Message::ofUser('Can I get a refund?'));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_MODEL_REQUEST),
            new Progress(MultiAgent::STAGE_HANDOFF, payload: new Decision($agentName, 'Because.')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Yes')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta(', sure.')),
            new Result(new TextResult('Yes, sure.'), $messages->with(Message::ofAssistant('Yes, sure.'))),
        ]));

        $response = $responder->respond($this->turn($messages, self::TEMPLATE))->latestAs(Role::Assistant);

        $this->assertSame([$specialist.': Because.', 'answer: Yes', 'answer: Yes, sure.'], $this->published);
        $this->assertSame('Yes, sure.', $response->asText());
        $this->assertSame(['specialist' => $specialist, 'reasoning' => 'Because.'], $response->getMetadata()->get('handoff'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDecisions(): iterable
    {
        yield 'a specialist' => ['billing', 'billing'];
        yield 'no agent' => ['', 'fallback'];
        yield 'an unknown agent' => ['sales', 'fallback'];
    }
}
