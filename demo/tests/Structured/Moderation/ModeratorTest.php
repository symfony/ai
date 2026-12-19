<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Structured\Moderation;

use App\Structured\Moderation\Moderator;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\TypeSafe\Factory;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class ModeratorTest extends TestCase
{
    public function testCommentIsModeratedWithBothQuestionsInOneCall()
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): JsonMockResponse {
            $requests[] = json_decode($options['body'], true);

            return new JsonMockResponse([
                'model' => 'jev-1.13.0',
                'answers' => [
                    'moderation' => ['type' => 'choice', 'choice' => 'flag', 'probabilities' => ['allow' => 0.21, 'flag' => 0.684, 'reject' => 0.106], 'confidence' => 0.6],
                    'reaction' => ['type' => 'choice', 'choice' => 'thumbs_up', 'probabilities' => ['fire' => 0.091, 'thumbs_up' => 0.52, 'thinking' => 0.31, 'angry' => 0.079], 'confidence' => 0.5],
                ],
                'usage' => ['input_tokens' => 120, 'output_tokens' => 20],
            ]);
        });

        $moderator = new Moderator(Factory::createPlatform('test-key', $httpClient));

        $verdict = $moderator->moderate('Decision models land in Symfony AI', 'Check out my channel, link in bio');

        $this->assertSame([
            'decision' => 'flag',
            'probability' => 0.68,
            'reactions' => ['fire' => 0.09, 'thumbs_up' => 0.52, 'thinking' => 0.31, 'angry' => 0.08],
        ], $verdict);

        $this->assertCount(1, $requests);
        $this->assertSame(['moderation', 'reaction'], array_keys($requests[0]['questions']));
    }
}
