<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Structured\Movies;

use App\DataFixtures\MovieFixtures;
use App\Structured\Movies\Data\MovieAnswer;
use App\Structured\Movies\Data\MovieSuggestion;
use App\Structured\Movies\MovieRepository;
use App\Structured\Movies\Responder;
use App\Structured\Movies\Suggestions;
use App\Structured\Movies\Watchlist;
use App\Tests\Conversation\TurnTrait;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryDelta;
use Symfony\AI\Platform\Result\Stream\Delta\CommentaryStart;
use Symfony\AI\Platform\Result\Stream\Delta\PartialObjectDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\ToolCallState;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = <<<'TWIG'
        {% block step_added %}added: {{ step.type }} {{ step.type == 'tool' ? step.name ~ ' ' ~ step.arguments|json_encode : step.text }}{% endblock %}
        {% block step_updated %}updated: {{ step.text }}{% endblock %}
        {% block answer_updated %}answer: {{ answer }} [{{ suggestions|map(s => s.movie.title)|join(', ') }}]{% endblock %}
        {% block watchlist_updated %}watchlist: {{ movies|map(m => m.title)|join(', ') }}{% endblock %}
        TWIG;

    private Watchlist $watchlist;

    protected function setUp(): void
    {
        $this->watchlist = new Watchlist(new ArrayAdapter(), $this->movies());
    }

    public function testStepsAndPartialAnswersArePublished()
    {
        $messages = self::conversation(Message::ofUser('Movies by Christopher Nolan'));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryStart()),
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryDelta('Searching')),
            new Progress(Progress::STAGE_DELTA, payload: new CommentaryDelta(' his movies.')),
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_1', 'search_by_director', ['director' => 'Christopher Nolan'])),
            new Progress(Progress::STAGE_DELTA, payload: new PartialObjectDelta($this->answer('Here'), '')),
            new Progress(Progress::STAGE_DELTA, payload: new PartialObjectDelta($this->answer('Here is one.', ['1']), '')),
            new Progress(Progress::STAGE_DELTA, payload: new PartialObjectDelta($this->answer('Here is one.', ['1' => 'Mind-bending.']), '')),
            new Result(new ObjectResult($this->answer('Here is one.', ['1' => 'Mind-bending.'])), $messages->with(Message::ofAssistant('{"answer": "Here is one."}'))),
        ]), $this->suggestions(), $this->watchlist);

        $response = $responder->respond($this->turn($messages, self::TEMPLATE))->latestAs(Role::Assistant);

        $this->assertSame([
            'added: commentary ',
            'updated: Searching',
            'updated: Searching his movies.',
            'added: tool search_by_director {"director":"Christopher Nolan"}',
            'answer: Here []',
            // the suggestion is still streamed, its id may not be complete yet
            'answer: Here is one. []',
            'answer: Here is one. [Inception]',
        ], $this->published);

        // the JSON the agent stored is replaced by the readable answer
        $this->assertSame('Here is one.', $response->asText());
        $this->assertSame([
            ['type' => 'commentary', 'text' => 'Searching his movies.'],
            ['type' => 'tool', 'name' => 'search_by_director', 'arguments' => ['director' => 'Christopher Nolan']],
        ], $response->getMetadata()->get('steps'));
        $this->assertCount(1, $response->getMetadata()->get('movies'));
    }

    public function testSuspendedToolCallsKeepTheStepsOnTheWaitingMessage()
    {
        $messages = self::conversation(Message::ofUser('Put Inception on my watchlist'));
        $searchCall = new ToolCall('call_1', 'movie_search', ['query' => 'Inception']);
        $watchlistCall = (new ToolCall('call_2', 'add_to_watchlist', ['id' => 1]))->suspend('The tool call needs approval.');
        $waiting = $messages
            ->with(Message::ofAssistant($searchCall, $watchlistCall))
            ->with(Message::ofToolCall($searchCall, '[{"id": 1, "title": "Inception"}]'));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_TOOL_CALL, payload: $searchCall),
            new Progress(Progress::STAGE_SUSPENSION, payload: [$watchlistCall]),
            new Result(new ToolCallResult([$watchlistCall]), $waiting),
        ]), $this->suggestions(), $this->watchlist);

        $response = $responder->respond($this->turn($messages, self::TEMPLATE));

        $this->assertSame(['added: tool movie_search {"query":"Inception"}'], $this->published);
        $this->assertSame([$watchlistCall], $response->getOpenToolCalls(ToolCallState::Suspended));
        $this->assertSame([
            ['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'Inception']],
        ], $response->latestAs(Role::Assistant)->getMetadata()->get('steps'));
    }

    public function testResumedReplyContinuesTheStepsAndPublishesTheWatchlist()
    {
        $searchCall = new ToolCall('call_1', 'movie_search', ['query' => 'Nolan']);
        $approvedCall = (new ToolCall('call_2', 'add_to_watchlist', ['id' => 1]))->suspend()->approve();
        $rejectedCall = (new ToolCall('call_3', 'add_to_watchlist', ['id' => 2]))->suspend()->reject('The user rejected the tool call.');
        $waiting = Message::ofAssistant($searchCall, $approvedCall, $rejectedCall);
        $waiting->getMetadata()->add('steps', [['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'Nolan']]]);
        $messages = self::conversation(Message::ofUser('Put two Nolan movies on my watchlist'), $waiting, Message::ofToolCall($searchCall, '[]'));

        // the toolbox of the agent executes the approved call
        $this->watchlist->open($messages->getId());
        $this->watchlist->add(1);

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_TOOL_CALL, payload: $approvedCall),
            new Progress(Progress::STAGE_TOOL_RESULT, payload: Message::ofToolCall($rejectedCall, 'The user rejected the tool call.')),
            new Result(new ObjectResult($this->answer('Added Inception.', ['1' => 'On your list.'])), $messages->with(Message::ofAssistant('{"answer": "Added Inception."}'))),
        ]), $this->suggestions(), $this->watchlist);

        $response = $responder->respond($this->turn($messages, self::TEMPLATE))->latestAs(Role::Assistant);

        $this->assertSame([
            'added: tool add_to_watchlist {"id":1}',
            'added: tool add_to_watchlist {"id":2}',
            'watchlist: Inception',
        ], $this->published);
        $this->assertSame([
            ['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'Nolan']],
            ['type' => 'tool', 'name' => 'add_to_watchlist', 'arguments' => ['id' => 1]],
            ['type' => 'tool', 'name' => 'add_to_watchlist', 'arguments' => ['id' => 2], 'rejected' => true],
        ], $response->getMetadata()->get('steps'));
    }

    public function testRedeliveredStartedToolCallKeepsTheSteps()
    {
        $searchCall = new ToolCall('call_1', 'movie_search', ['query' => 'Nolan']);
        $startedCall = (new ToolCall('call_2', 'add_to_watchlist', ['id' => 1]))->suspend()->approve()->start();
        $waiting = Message::ofAssistant($searchCall, $startedCall);
        $waiting->getMetadata()->add('steps', [['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'Nolan']]]);
        $messages = self::conversation(Message::ofUser('Put Inception on my watchlist'), $waiting, Message::ofToolCall($searchCall, '[]'));

        $this->assertSame([$startedCall], $messages->getOpenToolCalls(ToolCallState::Started));
        $this->assertSame([], $messages->getOpenToolCalls(ToolCallState::Approved, ToolCallState::Rejected, ToolCallState::Fulfilled));

        $responder = new Responder(self::agent([
            new Progress(Progress::STAGE_SUSPENSION, payload: [$startedCall]),
            new Result(new ToolCallResult([$startedCall]), $messages),
        ]), $this->suggestions(), $this->watchlist);

        $response = $responder->respond($this->turn($messages, self::TEMPLATE));

        $this->assertSame([
            ['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'Nolan']],
        ], $response->latestAs(Role::Assistant)->getMetadata()->get('steps'));
    }

    /**
     * @param array<string|int, string> $movies reasons by movie id, or ids still waiting for their reason
     */
    private function answer(string $text, array $movies = []): MovieAnswer
    {
        $answer = new MovieAnswer();
        $answer->answer = $text;

        foreach ($movies as $id => $reason) {
            $suggestion = new MovieSuggestion();
            if (array_is_list($movies)) {
                $suggestion->id = $reason;
            } else {
                $suggestion->id = (string) $id;
                $suggestion->reason = $reason;
            }
            $answer->movies[] = $suggestion;
        }

        return $answer;
    }

    private function suggestions(): Suggestions
    {
        return new Suggestions($this->movies());
    }

    private function movies(): MovieRepository
    {
        $inception = MovieFixtures::fromFile(__DIR__.'/../../../../fixtures/movies/inception.md');
        $movies = $this->createStub(MovieRepository::class);
        $movies->method('find')->willReturnCallback(static fn (mixed $id): ?object => 1 === $id ? $inception : null);

        return $movies;
    }
}
