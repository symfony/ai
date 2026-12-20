<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\JsonSchemaProvider;
use Symfony\AI\Platform\Contract\JsonSchema\Enricher\SchemaAttributeEnricher;
use Symfony\AI\Platform\Contract\JsonSchema\Factory as SchemaFactory;
use Symfony\AI\Platform\Contract\JsonSchema\Provider\SchemaProviderInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\AttributePropertySchemaEnricher;

require_once dirname(__DIR__).'/bootstrap.php';

final class CategoryProvider implements SchemaProviderInterface
{
    /**
     * @param list<string> $categories
     */
    public function __construct(private readonly array $categories)
    {
    }

    public function getSchemaFragment(array $context = []): array
    {
        return ['enum' => $this->categories];
    }
}

final class IssueQuery
{
    /**
     * @param string $category Category of the issue
     */
    public function __construct(
        #[JsonSchemaProvider(CategoryProvider::class)]
        public readonly string $category,
    ) {
    }
}

$schemaFactory = new SchemaFactory([
    new AttributePropertySchemaEnricher(),
    new SchemaAttributeEnricher([
        CategoryProvider::class => new CategoryProvider(['bug', 'feature', 'docs', 'chore']),
    ]),
]);

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new PlatformSubscriber(new ResponseFormatFactory($schemaFactory)));

$platform = Factory::createPlatform(env('OPENAI_API_KEY'), http_client(), eventDispatcher: $dispatcher);
$messages = new MessageBag(
    Message::forSystem('Classify the user request into a category.'),
    Message::ofUser('I found a typo in the README.'),
);

$result = $platform->invoke('gpt-6-luna', $messages, ['response_format' => IssueQuery::class]);

dump($result->asObject());
