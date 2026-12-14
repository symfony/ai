<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\Azure\Tests\Meta;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Azure\Meta\LlamaResultConverter;
use Symfony\AI\Platform\Bridge\Generic\Completions\TokenUsageExtractor;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class LlamaResultConverterTest extends TestCase
{
    public function testConvertsTextResult()
    {
        $result = (new LlamaResultConverter())->convert($this->createRawResult([
            'choices' => [['message' => ['content' => 'Visit the Louvre.'], 'finish_reason' => 'stop']],
        ]));

        $this->assertSame('Visit the Louvre.', $result->getContent());
    }

    public function testThrowsModelNotFoundExceptionForUnknownDeployment()
    {
        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "https://example.models.ai.azure.com/chat/completions": Not Found');

        (new LlamaResultConverter())->convert($this->createRawResult(['detail' => 'Not Found'], 404));
    }

    public function testThrowsAuthenticationExceptionForInvalidKey()
    {
        $this->expectException(AuthenticationException::class);

        (new LlamaResultConverter())->convert($this->createRawResult(['error' => ['message' => 'Invalid key']], 401));
    }

    public function testExtractsTokenUsage()
    {
        $extractor = (new LlamaResultConverter())->getTokenUsageExtractor();

        $this->assertInstanceOf(TokenUsageExtractor::class, $extractor);

        $tokenUsage = $extractor->extract($this->createRawResult([
            'model' => 'Meta-Llama-3.3-70B-Instruct',
            'choices' => [['message' => ['content' => 'Visit the Louvre.'], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => 12,
                'completion_tokens' => 5,
                'total_tokens' => 17,
            ],
        ]));

        $this->assertInstanceOf(TokenUsage::class, $tokenUsage);
        $this->assertSame(12, $tokenUsage->getPromptTokens());
        $this->assertSame(5, $tokenUsage->getCompletionTokens());
        $this->assertSame(17, $tokenUsage->getTotalTokens());
        $this->assertSame('Meta-Llama-3.3-70B-Instruct', $tokenUsage->getModel());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRawResult(array $body, int $status = 200): RawHttpResult
    {
        $httpClient = new MockHttpClient(new JsonMockResponse($body, ['http_code' => $status]));

        return new RawHttpResult($httpClient->request('POST', 'https://example.models.ai.azure.com/chat/completions'));
    }
}
