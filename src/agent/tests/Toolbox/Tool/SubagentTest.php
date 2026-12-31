<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Tests\Toolbox\Tool;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\MockResponse;
use Symfony\AI\Agent\Toolbox\Exception\ToolErrorException;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\Tool\Subagent;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

final class SubagentTest extends TestCase
{
    private MockAgent $agent;
    private Subagent $subagent;

    protected function setUp(): void
    {
        $this->agent = new MockAgent();
        $this->subagent = new Subagent($this->agent);
    }

    public function testItCallsAgentAndReturnsContent()
    {
        $sources = [
            new Source('doc1', 'ref1', 'content1'),
            new Source('doc2', 'ref2', 'content2'),
        ];

        $response = new MockResponse($responseContent = 'It will be sunny today!');
        $response->getMetadata()->add('sources', $sources);

        $this->agent->addResponse($userPrompt = 'What is the weather?', $response);

        $result = ($this->subagent)($userPrompt, $collectedSources = new SourceCollection());

        $this->assertSame($responseContent, $result);
        $this->assertSame($sources, $collectedSources->all());

        $this->agent->assertCallCount(1);
        $this->agent->assertCalledWith($userPrompt);
    }

    public function testItReturnsTheTextOfAnAnswerWithReasoning()
    {
        $source = new Source('doc1', 'ref1', 'content1');
        $answer = new MultiPartResult([new ThinkingResult('Let me think.'), new TextResult('It will be sunny today!')]);
        $answer->getMetadata()->add('sources', [$source]);

        $agent = $this->createStub(AgentInterface::class);
        $agent->method('call')->willReturn(new Execution(static function () use ($answer): \Generator {
            yield new Result($answer);
        }));
        $subagent = new Subagent($agent);

        $this->assertSame('It will be sunny today!', $subagent('What is the weather?', $collectedSources = new SourceCollection()));
        $this->assertSame([$source], $collectedSources->all());
    }

    public function testToolboxInjectsSourceCollectionAndHidesItFromSchema()
    {
        $source = new Source('doc1', 'ref1', 'content1');
        $response = new MockResponse('It will be sunny today!');
        $response->getMetadata()->add('sources', [$source]);

        $this->agent->addResponse('What is the weather?', $response);

        $factory = (new MemoryToolFactory())->addTool($this->subagent, 'weather', 'Ask the weather agent');
        $toolbox = new Toolbox([$this->subagent], $factory);

        $this->assertSame(['message'], array_keys($toolbox->getTools()[0]->getParameters()['properties']));

        $result = $toolbox->execute(new ToolCall('call_1', 'weather', ['message' => 'What is the weather?']));

        $this->assertSame('It will be sunny today!', $result->getResult());
        $this->assertSame([$source], $result->getSources()?->all());
    }

    public function testInvokingASubagentThatWaitsForADecisionFails()
    {
        $messages = new MessageBag(new AssistantMessage((new ToolCall('id1', 'delete_file'))->suspend()));

        $agent = $this->createStub(AgentInterface::class);
        $agent->method('getName')->willReturn('janitor');
        $agent->method('call')->willReturn(new Execution(static function () use ($messages): \Generator {
            yield new Result(new ToolCallResult($messages->getOpenToolCalls()), $messages);
        }));

        $this->expectException(ToolErrorException::class);
        $this->expectExceptionMessage('The agent "janitor" suspended its calls of "delete_file", which cannot be approved when it runs as a tool.');

        (new Subagent($agent))('Clean up', new SourceCollection());
    }

    public function testSuspendedToolCallsFailTheToolCallOfAnAgentWithoutMessages()
    {
        $suspended = (new ToolCall('id1', 'delete_file'))->suspend();

        $agent = $this->createStub(AgentInterface::class);
        $agent->method('getName')->willReturn('janitor');
        $agent->method('call')->willReturn(new Execution(static function () use ($suspended): \Generator {
            yield new Result(new ToolCallResult([$suspended]));
        }));

        $this->expectException(ToolErrorException::class);
        $this->expectExceptionMessage('The agent "janitor" suspended its calls of "delete_file", which cannot be approved when it runs as a tool.');

        (new Subagent($agent))('Clean up', new SourceCollection());
    }
}
