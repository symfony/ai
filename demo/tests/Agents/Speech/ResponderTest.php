<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Agents\Speech;

use App\Agents\Speech\Responder;
use App\Audio\RecordingFactory;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\SpeechAgent;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Component\Filesystem\Filesystem;

final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = '{% block status_updated %}status: {{ status }}{% endblock %}{% block transcribed %}transcript: {{ transcript }}{% endblock %}';

    private ?string $recording = null;

    public function testCallsASubagentWaitsForAreRejected()
    {
        $delegation = new MessageBag(Message::ofUser('Add Inception'), new AssistantMessage((new ToolCall('inner', 'add_to_watchlist', ['id' => 1]))->suspend()));
        $outer = (new ToolCall('outer', 'movies', ['message' => 'Add Inception']))->delegate($delegation);
        $suspended = self::conversation(Message::ofUser('Add Inception'), new AssistantMessage($outer));
        $answered = self::conversation(Message::ofUser('Add Inception'), Message::ofAssistant('I cannot add it.'));

        $updates = new \ArrayIterator([
            [new Progress(Progress::STAGE_MODEL_REQUEST), new Result(new ToolCallResult([$outer]), $suspended)],
            [new Progress(Progress::STAGE_MODEL_REQUEST), new Result(new BinaryResult('mp3', 'audio/mpeg'), $answered)],
        ]);
        $inputs = [];
        $responder = new Responder(self::agent(static function () use ($updates): \Generator {
            yield from $updates->current();
            $updates->next();
        }, static function (MessageBag $input) use (&$inputs): void {
            $inputs[] = $input;
        }), new RecordingFactory(new Filesystem()));

        $responder->respond($this->turn(self::conversation(Message::ofUser(new Audio('wav', 'audio/webm'))), self::TEMPLATE));

        $this->assertCount(2, $inputs);
        // only the first call transcribes the recording
        $this->assertSame(['status: Looking for an answer ...'], $this->published);
        [$decided] = $inputs[1]->latestAs(Role::Assistant)->getToolCalls();
        $this->assertTrue($decided->isApproved());
        $delegation = $decided->getDelegation();
        $this->assertInstanceOf(MessageBag::class, $delegation);
        [$inner] = $delegation->latestAs(Role::Assistant)->getToolCalls();
        $this->assertTrue($inner->isRejected());
    }

    public function testRecordingIsAnsweredWithSpeech()
    {
        $messages = self::conversation(Message::ofUser(new Audio('wav', 'audio/webm;codecs=opus')));
        $transcribed = self::conversation(Message::ofUser('Hello'), Message::ofAssistant('Hi there!'));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_MODEL_REQUEST),
            new Progress(SpeechAgent::STAGE_TRANSCRIPTION, payload: 'Hello'),
            new Progress(Progress::STAGE_MODEL_REQUEST),
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_1', 'symfony_blog', ['message' => 'News?'])),
            new Result(new BinaryResult('mp3', 'audio/mpeg'), $transcribed),
        ], $this->recordInput(...)), new RecordingFactory(new Filesystem()));

        $answered = $responder->respond($this->turn($messages, self::TEMPLATE));
        $response = $answered->latestAs(Role::Assistant);

        $this->assertSame(['transcript: Hello', 'status: Looking for an answer ...', 'status: Asking the "symfony_blog" subagent ...'], $this->published);
        $this->assertSame('wav', $this->recording);
        $this->assertSame('data:audio/mpeg;base64,'.base64_encode('mp3'), $response->getMetadata()->get('speech'));
        $this->assertSame(['symfony_blog'], $response->getMetadata()->get('tool_calls'));

        // the stored recording is continued by its transcript
        $this->assertTrue($messages->latestAs(Role::User)->getId()->equals($answered->latestAs(Role::User)->getId()));
        $this->assertSame('Hello', $answered->latestAs(Role::User)->asText());
    }

    public function testAnswerWithoutSpeechFails()
    {
        $responder = new Responder(self::agent([new Result(new TextResult('Hi there!'))]), new RecordingFactory(new Filesystem()));

        $this->expectException(\UnexpectedValueException::class);

        $responder->respond($this->turn(self::conversation(Message::ofUser(new Audio('wav', 'audio/webm'))), self::TEMPLATE));
    }

    private function recordInput(MessageBag $input): void
    {
        $audio = $input->latestAs(Role::User)->getAudioContent();
        $this->assertNotNull($audio->asPath(), 'Speech-to-text needs the recording as file');
        $this->recording = $audio->asBinary();
    }
}
