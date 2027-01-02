<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\PartyGame;

use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Thin UI shell over {@see Game}: reads screen state through it, forwards every mutation
 * to it, and owns only the bits that never survive a page reload (the two text inputs and
 * the speech-to-text confirm/edit/re-record flow).
 *
 * @phpstan-import-type Verdict from Game
 * @phpstan-import-type RoundHistory from Game
 * @phpstan-import-type Award from Game
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
#[AsLiveComponent('party_game')]
final class TwigComponent
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public ?string $nameInput = null;

    #[LiveProp]
    public ?string $nameError = null;

    #[LiveProp(writable: true)]
    public ?string $answerInput = null;

    public function __construct(
        private readonly Game $game,
        private readonly Judge $judge,
    ) {
    }

    public function getGame(): Game
    {
        return $this->game;
    }

    public function colorFor(string $player): int
    {
        $index = array_search($player, $this->game->getPlayers(), true);

        return (false === $index ? 0 : $index) % 8;
    }

    /**
     * @return list<array{player: string, tally: array{convincing: int, creative: int, unhinged: int}, total: int}>
     */
    public function getTallyRows(): array
    {
        $tally = $this->game->getTally();
        $rows = \array_map(
            static fn (string $player): array => ['player' => $player, 'tally' => $tally[$player], 'total' => array_sum($tally[$player])],
            $this->game->getPlayers(),
        );

        usort($rows, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function getCreativityLevels(): array
    {
        return Judge::CREATIVITY_LEVELS;
    }

    /**
     * @return list<string>
     */
    public function getChaosLevels(): array
    {
        return Judge::CHAOS_LEVELS;
    }

    /**
     * @return array<string, array{title: string, icon: string, metric: string}>
     */
    public function getBadges(): array
    {
        return [
            'convincing' => ['title' => 'Most Convincing', 'icon' => '🤝', 'metric' => 'convincing'],
            'creative' => ['title' => 'Most Creative', 'icon' => '💡', 'metric' => 'creativity'],
            'unhinged' => ['title' => 'Most Unhinged', 'icon' => '🌪️', 'metric' => 'chaos'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getVibeLabels(): array
    {
        return [
            'sincere' => '💖 Sincere vibe',
            'smooth' => '😎 Smooth talker vibe',
            'chaotic' => '🎪 Chaotic vibe',
            'lazy' => '🥱 Low-effort vibe',
        ];
    }

    #[LiveAction]
    public function addPlayer(): void
    {
        $result = $this->game->addPlayer($this->nameInput ?? '');

        if (true === $result) {
            $this->nameInput = null;
            $this->nameError = null;

            return;
        }

        $this->nameError = $result;
    }

    #[LiveAction]
    public function removePlayer(#[LiveArg] string $name): void
    {
        $this->game->removePlayer($name);
    }

    #[LiveAction]
    public function setRounds(#[LiveArg] int $rounds): void
    {
        $this->game->setRounds($rounds);
    }

    #[LiveAction]
    public function startGame(): void
    {
        $this->game->startGame();
    }

    #[LiveAction]
    public function beginPassing(): void
    {
        $this->game->beginPassing();
    }

    #[LiveAction]
    public function imHere(): void
    {
        $this->game->imHere();
    }

    #[LiveAction]
    public function submitAnswer(): void
    {
        $text = $this->answerInput ?? '';
        if ('' === trim($text)) {
            return;
        }

        $this->answerInput = null;

        if ($this->game->submitAnswer($text)) {
            $this->judgeNow();
        }
    }

    #[LiveAction]
    public function retryJudging(): void
    {
        if ('judging' === $this->game->getScreen()) {
            $this->judgeNow();
        }
    }

    #[LiveAction]
    public function advanceReveal(): void
    {
        $this->game->advanceReveal();
    }

    #[LiveAction]
    public function nextRound(): void
    {
        $this->game->finishRoundOrContinue(false);
    }

    #[LiveAction]
    public function endNow(): void
    {
        $this->game->finishRoundOrContinue(true);
    }

    #[LiveAction]
    public function playAgain(): void
    {
        $this->game->playAgain();
    }

    #[LiveAction]
    public function newCrew(): void
    {
        $this->game->newCrew();
    }

    #[LiveAction]
    public function reset(): void
    {
        $this->game->reset();
    }

    private function judgeNow(): void
    {
        $prompt = $this->game->getPrompt();
        \assert(null !== $prompt);

        try {
            $answers = $this->game->getAnswers();
            $judgements = $this->judge->judgeAll($prompt['text'], array_column($answers, 'text'));

            $verdicts = [];
            foreach ($answers as $i => $answer) {
                $verdicts[] = ['player' => $answer['player'], 'text' => $answer['text']] + $judgements[$i];
            }
            $this->game->recordVerdicts($verdicts);
        } catch (\Throwable $e) {
            $this->game->recordJudgingError(\sprintf('The judge could not reach a verdict: %s', $e->getMessage()));
        }
    }
}
