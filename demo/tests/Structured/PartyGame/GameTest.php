<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Structured\PartyGame;

use App\Structured\PartyGame\Game;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class GameTest extends TestCase
{
    private Game $game;

    protected function setUp(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $this->game = new Game($requestStack);
    }

    public function testAddPlayerRejectsEmptyAndDuplicateNames()
    {
        $this->assertSame('Type a name first.', $this->game->addPlayer('   '));
        $this->assertTrue($this->game->addPlayer('  Alice   Smith '));
        $this->assertSame('alice smith is already in. Another name?', $this->game->addPlayer('alice smith'));

        $this->assertSame(['Alice Smith'], $this->game->getPlayers());
    }

    public function testGameCannotStartWithASinglePlayer()
    {
        $this->game->addPlayer('Alice');
        $this->game->startGame();

        $this->assertSame('setup', $this->game->getScreen());
    }

    public function testTurnOrderRotatesEveryRound()
    {
        $this->startWith(['Alice', 'Bob', 'Carol']);
        $this->assertSame(['Alice', 'Bob', 'Carol'], $this->game->getOrder());

        $this->playRound([0.9, 0.2, 0.1]);
        $this->game->finishRoundOrContinue();

        $this->assertSame(2, $this->game->getRound());
        $this->assertSame(['Bob', 'Carol', 'Alice'], $this->game->getOrder());
    }

    public function testAnswersMoveTheTurnUntilEveryoneHasAnswered()
    {
        $this->startWith(['Alice', 'Bob']);
        $this->game->beginPassing();
        $this->game->imHere();

        $this->assertFalse($this->game->submitAnswer('   '));
        $this->assertFalse($this->game->submitAnswer('first'));
        $this->assertSame('handoff', $this->game->getScreen());
        $this->assertSame('Bob', $this->game->getCurrentPlayer());

        $this->game->imHere();
        $this->assertTrue($this->game->submitAnswer('second'));
        $this->assertSame('judging', $this->game->getScreen());
    }

    public function testActionsOutsideTheirScreenAreIgnored()
    {
        $this->startWith(['Alice', 'Bob']);

        $this->assertFalse($this->game->submitAnswer('too early'));
        $this->game->advanceReveal();
        $this->game->removePlayer('Alice');
        $this->game->finishRoundOrContinue(true);

        $this->assertSame('round-intro', $this->game->getScreen());
        $this->assertSame([], $this->game->getAnswers());
        $this->assertSame(['Alice', 'Bob'], $this->game->getPlayers());
    }

    public function testBadgesGoToTheBestPlayerAndNotToAFullTie()
    {
        $this->startWith(['Alice', 'Bob']);
        $this->playRound([0.9, 0.2], creativity: [1.0, 1.0]);

        $this->assertSame('round-summary', $this->game->getScreen());
        $this->assertSame(['convincing' => 1, 'creative' => 0, 'unhinged' => 0], $this->game->getTally()['Alice']);
        $this->assertSame(['convincing' => 0, 'creative' => 0, 'unhinged' => 1], $this->game->getTally()['Bob']);
        $this->assertSame([], $this->game->getLastAwards()['creative']['winners']);
    }

    public function testChampionsAndTitles()
    {
        $this->startWith(['Alice', 'Bob']);
        $this->playRound([0.9, 0.2]);
        $this->game->finishRoundOrContinue(true);

        $this->assertSame('final', $this->game->getScreen());
        $this->assertSame(['Bob'], array_column($this->game->champions(), 'player'));
        $this->assertSame('Silver-Tongued Legend', $this->game->titleFor(['convincing' => 2, 'creative' => 1, 'unhinged' => 0]));
        $this->assertSame('Undisputed Jury Favourite', $this->game->titleFor(['convincing' => 1, 'creative' => 1, 'unhinged' => 0]));
        $this->assertSame('Participation Trophy Holder', $this->game->titleFor(['convincing' => 0, 'creative' => 0, 'unhinged' => 0]));
    }

    public function testLastRoundEndsTheGame()
    {
        $this->game->addPlayer('Alice');
        $this->game->addPlayer('Bob');
        $this->game->setRounds(1);
        $this->game->startGame();
        $this->playRound([0.5, 0.4]);

        $this->game->finishRoundOrContinue();

        $this->assertSame('final', $this->game->getScreen());
    }

    /**
     * @param list<string> $players
     */
    private function startWith(array $players): void
    {
        foreach ($players as $player) {
            $this->game->addPlayer($player);
        }
        $this->game->startGame();
    }

    /**
     * @param list<float>      $convincing
     * @param list<float>|null $creativity
     */
    private function playRound(array $convincing, ?array $creativity = null): void
    {
        $this->game->beginPassing();
        foreach ($this->game->getOrder() as $i => $player) {
            $this->game->imHere();
            $this->game->submitAnswer('answer of '.$player);
        }

        $verdicts = [];
        foreach ($this->game->getAnswers() as $i => $answer) {
            $verdicts[] = $answer + [
                'convincing' => $convincing[$i],
                'verdict' => 'Buying it',
                'creativity' => $creativity[$i] ?? (float) $i,
                'creativityLevel' => 'Decent',
                'creativityProbabilities' => [0.25, 0.25, 0.25, 0.25],
                'chaos' => (float) $i,
                'chaosLevel' => 'Quirky',
                'chaosProbabilities' => [0.25, 0.25, 0.25, 0.25],
                'vibe' => 'sincere',
            ];
        }
        $this->game->recordVerdicts($verdicts);

        foreach ($verdicts as $ignored) {
            $this->game->advanceReveal();
        }
    }
}
