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

final class ResponderTest extends TestCase
{
    use TurnTrait;

    private const TEMPLATE = <<<'TWIG'
        {% block step_added %}added: {{ step.type }} {{ step.type == 'tool' ? step.name ~ ' ' ~ step.arguments|json_encode : step.text }}{% endblock %}
        {% block step_updated %}updated: {{ step.text }}{% endblock %}
        {% block answer_updated %}answer: {{ answer }} [{{ suggestions|map(s => s.movie.title)|join(', ') }}]{% endblock %}
        TWIG;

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
        ]), $this->suggestions());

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
        $inception = MovieFixtures::fromFile(__DIR__.'/../../../../fixtures/movies/inception.md');
        $movies = $this->createStub(MovieRepository::class);
        $movies->method('find')->willReturnCallback(static fn (mixed $id): ?object => 1 === $id ? $inception : null);

        return new Suggestions($movies);
    }
}
