<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Cursor\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Cursor\Cursor;
use Symfony\AI\Platform\Bridge\Cursor\ModelClient;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Model;

final class ModelClientTest extends TestCase
{
    use FakeCliTrait;

    public function testSupportsCursorOnly()
    {
        $this->assertTrue((new ModelClient())->supports(new Cursor('auto')));
        $this->assertFalse((new ModelClient())->supports(new Model('auto')));
    }

    public function testRunsInAskModeAndSendsTheConversationThroughStandardInput()
    {
        $this->request([
            'prompt' => 'Say "a & b" | c',
            'instructions' => ['Be brief.'],
            'history' => ['User: Hello', 'Assistant: Hi.'],
        ]);

        $this->assertSame(['-p', '--output-format', 'stream-json', '--stream-partial-output', '--trust', '--mode', 'ask', '--model', 'composer-2.5'], $this->arguments());
        $this->assertSame(
            "Instructions:\nBe brief.\n\nPrevious messages of this conversation:\nUser: Hello\nAssistant: Hi.\n\nSay \"a & b\" | c",
            file_get_contents($this->directory.'/stdin'),
        );
    }

    public function testResumesASessionWithoutResendingItsHistory()
    {
        $this->request(['prompt' => 'Again', 'history' => ['User: Hello']], ['session_id' => 'session-1']);

        $this->assertSame(['--resume', 'session-1'], \array_slice($this->arguments(), -2));
        $this->assertSame('Again', file_get_contents($this->directory.'/stdin'));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['tools' => [['name' => 'clock']]]])]
    #[TestWith([['response_format' => 'json']])]
    #[TestWith([['session_id' => 'a & calc']])]
    #[TestWith([['mode' => 'agent']])]
    public function testRejectsUnsupportedOrUnsafeOptions(array $options)
    {
        $this->expectException(InvalidArgumentException::class);

        $this->request('Hi', $options);
    }

    /**
     * @param array<string, mixed>|string $payload
     * @param array<string, mixed>        $options
     */
    private function request(array|string $payload, array $options = []): void
    {
        $client = new ModelClient(cliBinary: $this->createFakeCli(), workspace: $this->directory, environment: ['FAKE_CURSOR_DIRECTORY' => $this->directory]);
        $client->request(new Cursor('composer-2.5'), $payload, $options)->getData();
    }

    /**
     * @return list<string>
     */
    private function arguments(): array
    {
        return explode("\n", (string) file_get_contents($this->directory.'/arguments'));
    }
}
