<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Structured\Moderation;

use Symfony\AI\Platform\Decision\Answer\Answers;
use Symfony\AI\Platform\Decision\Question\ChoiceQuestion;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Decides about a blog comment before readers see it, and guesses their reaction.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class Moderator
{
    public const DECISIONS = [
        'allow' => 'On topic and respectful',
        'flag' => 'Off topic or self-promotion, a human should look',
        'reject' => 'Insulting, hateful or spam',
    ];

    public const REACTIONS = [
        'fire' => 'Excited, enthusiastic',
        'thumbs_up' => 'Positive, agreeing',
        'thinking' => 'Questioning, unsure',
        'angry' => 'Angry, hostile',
    ];

    /**
     * @param non-empty-string $model
     */
    public function __construct(
        #[Autowire(service: 'ai.platform.typesafe')]
        private readonly PlatformInterface $platform,
        private readonly string $model = 'jev-latest',
    ) {
    }

    /**
     * @return array{decision: string, probability: float, reactions: array<string, float>}
     */
    public function moderate(string $post, string $comment): array
    {
        $result = $this->platform->invoke($this->model, ['blog_post' => $post, 'comment' => $comment], ['questions' => [
            'moderation' => new ChoiceQuestion('Should the comment be published below the blog_post?', self::DECISIONS),
            'reaction' => new ChoiceQuestion('Which reaction will readers of the blog_post most likely give the comment?', self::REACTIONS),
        ]]);

        $answers = $result->asObject(Answers::class);
        $moderation = $answers->getChoice('moderation');
        $reactions = $answers->getChoice('reaction')->getProbabilities();

        return [
            'decision' => $moderation->getChoice(),
            'probability' => round($moderation->getProbabilities()[$moderation->getChoice()] ?? $moderation->getConfidence(), 2),
            'reactions' => \array_map(static fn (float $probability): float => round($probability, 2), $reactions),
        ];
    }
}
