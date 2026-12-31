<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Tests\StructuredOutput\Validator;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Event\ResultErrorEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\EventListener\StringToMessageBagListener;
use Symfony\AI\Platform\EventListener\TemplateRendererListener;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\PlainConverter;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\Serializer;
use Symfony\AI\Platform\StructuredOutput\Streaming\PartialObjectStreamListener;
use Symfony\AI\Platform\StructuredOutput\Validator\ValidatorResultConverter;
use Symfony\AI\Platform\StructuredOutput\Validator\ValidatorSubscriber;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\Booking;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\City;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UserWithConstraints;
use Symfony\AI\Platform\Tests\Fixtures\StructuredOutput\UserWithValidationGroups;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Validator\Constraints\GroupSequence;

final class ValidatorSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents()
    {
        $this->assertSame([
            InvocationEvent::class => ['processInput', 10],
            ResultEvent::class => ['processResult', -10],
        ], ValidatorSubscriber::getSubscribedEvents());
    }

    public function testProcessResultWithResponseFormat()
    {
        $subscriber = new ValidatorSubscriber();

        $model = new Model('gpt-4');

        $object = new UserWithConstraints();

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('supports')->willReturn(true);
        $converter->method('convert')->willReturn(new ObjectResult($object));

        $options = [PlatformSubscriber::RESPONSE_FORMAT => 'SomeClass'];
        $deferred = new DeferredResult($converter, new InMemoryRawResult(), $options);
        $event = new ResultEvent($model, $deferred, $options);

        $subscriber->processResult($event);

        $newDeferred = $event->getDeferredResult();
        $this->assertInstanceOf(ValidatorResultConverter::class, $newDeferred->getResultConverter());

        $this->expectException(ValidationException::class);
        $event->getDeferredResult()->asObject();
    }

    public function testIgnoreValidationWhenNoResponseFormatSet()
    {
        $subscriber = new ValidatorSubscriber();

        $model = new Model('gpt-4');

        $object = new UserWithConstraints();

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('supports')->willReturn(true);
        $converter->method('convert')->willReturn(new ObjectResult($object));

        $options = [];
        $deferred = new DeferredResult($converter, new InMemoryRawResult(), $options);
        $event = new ResultEvent($model, $deferred, $options);

        $subscriber->processResult($event);

        $newDeferred = $event->getDeferredResult();
        $this->assertSame($converter, $newDeferred->getResultConverter());
        $this->assertSame($object, $event->getDeferredResult()->asObject());
    }

    public function testStreamingPartialsAreNotValidated()
    {
        $stream = $this->buildStreamWithListener([
            '{"id":1,"name":"',  // partial: name still empty → would violate NotBlank
            'Alice"}',
        ]);

        // Wrap the converter chain like the real subscribers do.
        $deferred = new DeferredResult(
            new ValidatorResultConverter(new PlainConverter($stream), $this->createValidator()),
            new InMemoryRawResult(),
            [PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class],
        );

        // Trigger converter chain (which injects the validator into the listener).
        $deferred->getResult();

        $partials = iterator_to_array($deferred->asStreamedObject(), false);

        // Partials must be emitted regardless of whether they would individually fail validation.
        $this->assertNotEmpty($partials);
        foreach ($partials as $object) {
            $this->assertInstanceOf(UserWithConstraints::class, $object);
        }
    }

    public function testStreamingFinalObjectIsValidated()
    {
        $stream = $this->buildStreamWithListener([
            '{"id":1,"name":""}',  // final violates NotBlank
        ]);

        $deferred = new DeferredResult(
            new ValidatorResultConverter(new PlainConverter($stream), $this->createValidator()),
            new InMemoryRawResult(),
            [PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class],
        );

        $deferred->getResult();

        $this->expectException(ValidationException::class);

        $deferred->asObject();
    }

    public function testStreamingFinalObjectIsValidatedAgainstTheGivenGroups()
    {
        $stream = $this->buildStreamWithListener([
            '{"id":1,"name":""}',  // violates NotBlank, which is in the Default group only
        ]);

        $deferred = new DeferredResult(
            new ValidatorResultConverter(new PlainConverter($stream), $this->createValidator(), ['strict']),
            new InMemoryRawResult(),
            [PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class],
        );

        $deferred->getResult();

        $this->assertInstanceOf(UserWithConstraints::class, $deferred->asObject());
    }

    public function testProcessInputKeepsOwnOptionsFromReachingTheProvider()
    {
        $subscriber = new ValidatorSubscriber();

        $event = new InvocationEvent(new Model('gpt-4'), new MessageBag(), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATE_RESPONSE => ['strict'],
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
            'temperature' => 0.5,
        ]);

        $subscriber->processInput($event);

        $this->assertSame([
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            'temperature' => 0.5,
        ], $event->getOptions());
    }

    public function testProcessInputRemovesOwnOptionsWithoutResponseFormat()
    {
        $subscriber = new ValidatorSubscriber();

        $event = new InvocationEvent(new Model('gpt-4'), new MessageBag(), [
            ValidatorSubscriber::VALIDATE_RESPONSE => true,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
            'temperature' => 0.5,
        ]);

        $subscriber->processInput($event);

        $this->assertSame(['temperature' => 0.5], $event->getOptions());
    }

    public function testProcessInputLeavesOtherOptionsUntouched()
    {
        $subscriber = new ValidatorSubscriber();

        $options = ['temperature' => 0.5];
        $event = new InvocationEvent(new Model('gpt-4'), new MessageBag(), $options);

        $subscriber->processInput($event);

        $this->assertSame($options, $event->getOptions());
    }

    public function testNegativeRetriesAreRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The number of retries must not be negative, -1 given.');

        new ValidatorSubscriber(null, -1);
    }

    public function testValidationCanBeDisabled()
    {
        $invalidUser = new UserWithConstraints();

        $event = $this->createResultEvent($invalidUser, new ValidatorSubscriber(), [
            ValidatorSubscriber::VALIDATE_RESPONSE => false,
        ]);

        $this->assertSame($invalidUser, $event->getDeferredResult()->asObject());
    }

    public function testValidationGroupsLimitTheConstraintsBeingChecked()
    {
        $user = new UserWithValidationGroups();
        $user->age = 1;

        // "name" is blank, but NotBlank is in the Default group only.
        $event = $this->createResultEvent($user, new ValidatorSubscriber(), [
            ValidatorSubscriber::VALIDATE_RESPONSE => ['strict'],
        ]);

        $this->assertSame($user, $event->getDeferredResult()->asObject());
    }

    public function testValidationGroupsAreEnforced()
    {
        $user = new UserWithValidationGroups();
        $user->name = 'Alice';

        // "age" is zero, and Positive is in the "strict" group.
        $event = $this->createResultEvent($user, new ValidatorSubscriber(), [
            ValidatorSubscriber::VALIDATE_RESPONSE => new GroupSequence(['Default', 'strict']),
        ]);

        $this->expectException(ValidationException::class);

        $event->getDeferredResult()->asObject();
    }

    public function testInvalidValidateResponseOptionIsRejectedBeforeTheRequest()
    {
        $calls = [];
        $provider = $this->createProvider($calls, ['{"id":1,"name":"Alice"}']);

        try {
            $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
                PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
                ValidatorSubscriber::VALIDATE_RESPONSE => 1,
            ]);
            $this->fail(\sprintf('Expected a "%s" to be thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The "validate_response" option must be a boolean, a validation group, a list of validation groups or an instance of "Symfony\\Component\\Validator\\Constraints\\GroupSequence", "int" given.', $e->getMessage());
            $this->assertCount(0, $calls);
        }
    }

    public function testInvalidValidationRetriesOptionIsRejectedBeforeTheRequest()
    {
        $calls = [];
        $provider = $this->createProvider($calls, ['{"id":1,"name":"Alice"}']);

        try {
            $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
                PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
                ValidatorSubscriber::VALIDATION_RETRIES => 'two',
            ]);
            $this->fail(\sprintf('Expected a "%s" to be thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The "validation_retries" option must be a non-negative integer, "string" given.', $e->getMessage());
            $this->assertCount(0, $calls);
        }
    }

    public function testNegativeValidationRetriesOptionIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "validation_retries" option must be a non-negative integer, -1 given.');

        $this->createResultEvent(new UserWithConstraints(), new ValidatorSubscriber(), [
            ValidatorSubscriber::VALIDATION_RETRIES => -1,
        ]);
    }

    public function testRetryHandsTheViolationsBackToTheModel()
    {
        $calls = [];
        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":1,"name":"Alice"}',
        ]);

        $user = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject(UserWithConstraints::class);

        $this->assertSame('Alice', $user->name);
        $this->assertCount(2, $calls);

        $retryMessages = $calls[1]->getMessages();
        $this->assertCount(3, $retryMessages);
        $this->assertSame('{"id":-1,"name":""}', $this->textOf($retryMessages[1]));

        $correction = $this->textOf($retryMessages[2]);
        $this->assertStringContainsString('did not pass validation', $correction);
        $this->assertStringContainsString('id:', $correction);
        $this->assertStringContainsString('name:', $correction);
    }

    public function testRetryAsksForTheSameMissingPropertiesAgain()
    {
        $user = new UserWithConstraints();
        $user->id = 1;
        $user->name = 'Alice';

        $schemas = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(InvocationEvent::class, static function (InvocationEvent $event) use (&$schemas): void {
            $schemas[] = $event->getOptions()['response_format']['json_schema']['schema'];
        }, -100);

        $calls = [];
        $provider = $this->createProvider($calls, [
            '{"createdAt":"2026-01-01T00:00:00+00:00","age":-1}',
            '{"createdAt":"2026-01-01T00:00:00+00:00","age":30}',
        ], null, $dispatcher);

        $result = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => $user,
            PlatformSubscriber::MISSING_PROPERTIES_ONLY => true,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject();

        $this->assertSame($user, $result);
        $this->assertSame('Alice', $user->name);
        $this->assertSame(30, $user->age);
        $this->assertCount(2, $schemas);
        $this->assertSame(['createdAt', 'age'], array_keys($schemas[0]['properties']));
        $this->assertSame($schemas[0], $schemas[1]);
    }

    public function testRetriesAreBounded()
    {
        $calls = [];
        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":-2,"name":""}',
            '{"id":-3,"name":""}',
        ]);

        $deferred = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
        ]);

        try {
            $deferred->asObject();
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ValidationException::class));
        } catch (ValidationException) {
            $this->assertCount(3, $calls);
        }
    }

    public function testRetryDispatchesTheResultConvertedEventOnce()
    {
        $calls = [];
        $converted = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ResultConvertedEvent::class, static function (ResultConvertedEvent $event) use (&$converted): void {
            $converted[] = $event->getResult();
        });

        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":1,"name":"Alice"}',
        ], null, $dispatcher);

        $user = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject(UserWithConstraints::class);

        $this->assertCount(1, $converted);
        $this->assertSame($user, $converted[0]->getContent());
    }

    public function testFailedRetriesDispatchTheResultErrorEventOnce()
    {
        $calls = [];
        $errors = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ResultErrorEvent::class, static function (ResultErrorEvent $event) use (&$errors): void {
            $errors[] = $event->getError();
        });

        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":-2,"name":""}',
        ], null, $dispatcher);

        $deferred = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ]);

        try {
            $deferred->asObject();
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ValidationException::class));
        } catch (ValidationException) {
            $this->assertCount(2, $calls);
            $this->assertCount(1, $errors);
        }
    }

    public function testRetryPassesTheListenersWithTheOriginalInputAndModel()
    {
        $calls = [];
        $models = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(InvocationEvent::class, function (InvocationEvent $event) use (&$models): void {
            $models[] = $event->getModel()->getName();
            $event->setModel(new Model($event->getModel()->getName().'-routed', Capability::cases()));

            $input = $event->getInput();
            $this->assertInstanceOf(MessageBag::class, $input);
            $event->setInput($input->with(Message::ofUser('Context')));
        });

        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":-2,"name":""}',
            '{"id":1,"name":"Alice"}',
        ], null, $dispatcher);

        $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
        ])->asObject();

        $this->assertSame(['gpt-4o', 'gpt-4o', 'gpt-4o'], $models);

        $messages = $calls[2]->getMessages();
        $this->assertCount(6, $messages);
        $this->assertSame('Who is the user?', $this->textOf($messages[0]));
        $this->assertSame('{"id":-1,"name":""}', $this->textOf($messages[1]));
        $this->assertSame('{"id":-2,"name":""}', $this->textOf($messages[3]));
        $this->assertSame('Context', $this->textOf($messages[5]));
    }

    public function testRetryContinuesAStringInputThatBecameAMessageBag()
    {
        $calls = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(InvocationEvent::class, new StringToMessageBagListener());

        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":1,"name":"Alice"}',
        ], null, $dispatcher);

        $user = $provider->invoke('gpt-4o', 'Who is the user?', [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject(UserWithConstraints::class);

        $this->assertSame('Alice', $user->name);
        $this->assertCount(3, $calls[1]->getMessages());
        $this->assertSame('Who is the user?', $this->textOf($calls[1]->getMessages()[0]));
    }

    public function testRetryDoesNotRenderTheRejectedAnswerIntoThePrompt()
    {
        $calls = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TemplateRendererListener(new TemplateRendererRegistry([new StringTemplateRenderer()]), new ObjectNormalizer()));

        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":"Rejected"}',
            '{"id":-2,"name":"Rejected"}',
            '{"id":1,"name":"Alice"}',
        ], null, $dispatcher);

        $user = new UserWithConstraints();
        $user->name = 'Original';

        $result = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser(Template::string('Complete {user.name}'))), [
            'template_vars' => ['user' => $user],
            'template_options' => ['normalizer_context' => ['attributes' => ['name']]],
            PlatformSubscriber::RESPONSE_FORMAT => $user,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
        ])->asObject();

        $this->assertSame($user, $result);
        $this->assertSame('Alice', $user->name);
        $this->assertSame('Complete Original', $this->textOf($calls[1]->getMessages()[0]));
        $this->assertSame('Complete Original', $this->textOf($calls[2]->getMessages()[0]));
    }

    public function testRetryDoesNotRenderRejectedNestedValuesIntoThePrompt()
    {
        $city = new City('Berlin');
        $booking = new Booking(null, $city);

        $calls = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TemplateRendererListener(new TemplateRendererRegistry([new StringTemplateRenderer()]), new Serializer()));
        $provider = $this->createProvider($calls, [
            '{"nights":-1,"city":{"population":1,"country":"Wrong","mayor":"Wrong"}}',
            '{"nights":-2,"city":{"population":2,"country":"Wrong","mayor":"Wrong"}}',
            '{"nights":3,"city":{"population":3500000,"country":"Germany","mayor":"Kai Wegner"}}',
        ], null, $dispatcher);

        $template = Template::string('Complete {booking.city.name}, {booking.city.country}, {city.mayor}');
        $result = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser($template)), [
            'template_vars' => ['booking' => $booking, 'city' => $city],
            PlatformSubscriber::RESPONSE_FORMAT => $booking,
            PlatformSubscriber::MISSING_PROPERTIES_ONLY => true,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
        ])->asObject();

        $this->assertSame($booking, $result);
        $this->assertSame($city, $booking->city);
        $this->assertSame('Kai Wegner', $city->mayor);
        $this->assertCount(3, $calls);
        $prompt = $this->textOf($calls[0]->getMessages()[0]);
        $this->assertStringNotContainsString('Wrong', $prompt);
        $this->assertSame($prompt, $this->textOf($calls[1]->getMessages()[0]));
        $this->assertSame($prompt, $this->textOf($calls[2]->getMessages()[0]));
    }

    public function testTokenUsageOfAllAttemptsIsReported()
    {
        $extractor = $this->createStub(TokenUsageExtractorInterface::class);
        $extractor->method('extract')->willReturnOnConsecutiveCalls(
            new TokenUsage(null, null, null, null, null, null, null, null, null, null, 1),
            new TokenUsage(null, null, null, null, null, null, null, null, null, null, 10),
            new TokenUsage(null, null, null, null, null, null, null, null, null, null, 100),
        );

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('supports')->willReturn(true);
        $converter->method('getTokenUsageExtractor')->willReturn($extractor);
        $converter->method('convert')->willReturnOnConsecutiveCalls(
            new TextResult('{"id":-1,"name":""}'),
            new TextResult('{"id":-2,"name":""}'),
            new TextResult('{"id":1,"name":"Alice"}'),
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $dispatcher->addSubscriber(new ValidatorSubscriber(null, 2));

        $provider = new Provider('mock', [new MockModelClient('')], [$converter], new FallbackModelCatalog(), null, $dispatcher);
        $deferred = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
        ]);
        $deferred->asObject();

        $this->assertSame(111, $deferred->getMetadata()->get('token_usage')->getTotalTokens());
    }

    public function testOptionsOfTheModelAreUsedAndNotSentToTheProvider()
    {
        $answers = ['{"id":-1,"name":""}', '{"id":-2,"name":""}', '{"id":1,"name":"Alice"}'];
        $client = new MockModelClient(static function () use (&$answers): string {
            return array_shift($answers);
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $dispatcher->addSubscriber(new ValidatorSubscriber());

        $provider = new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog(), null, $dispatcher);
        $model = new Model('gpt-4o', Capability::cases(), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATE_RESPONSE => true,
            ValidatorSubscriber::VALIDATION_RETRIES => 2,
        ]);

        $user = $provider->invoke($model, new MessageBag(Message::ofUser('Who is the user?')))->asObject(UserWithConstraints::class);

        $this->assertSame('Alice', $user->name);
        $this->assertCount(3, $client->getCalls());
        foreach ($client->getCalls() as $call) {
            $this->assertSame([PlatformSubscriber::RESPONSE_FORMAT], array_keys($call['options']));
        }
    }

    public function testRetryDoesNotKeepTheOptionsOfAReplacedModel()
    {
        $answers = ['{"id":-1,"name":""}', '{"id":1,"name":"Alice"}'];
        $client = new MockModelClient(static function () use (&$answers): string {
            return array_shift($answers);
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $dispatcher->addSubscriber(new ValidatorSubscriber());
        $dispatcher->addListener(InvocationEvent::class, static function (InvocationEvent $event): void {
            $event->setModel(new Model('replacement', Capability::cases(), ['temperature' => 0.1, PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.2]]));
        });

        $provider = new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog(), null, $dispatcher);
        $model = new Model('original', Capability::cases(), ['temperature' => 0.9, PlatformOptions::PROVIDER_OPTIONS => ['reasoning' => 'high']]);

        $provider->invoke($model, new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject();

        $this->assertCount(2, $client->getCalls());
        foreach ($client->getCalls() as $call) {
            $this->assertSame(0.1, $call['options']['temperature']);
            $this->assertSame(['top_p' => 0.2], $call['options'][PlatformOptions::PROVIDER_OPTIONS]);
        }
    }

    public function testRetryDoesNotKeepTheOptionsOfAModelReplacedBeforeTheSubscriber()
    {
        $answers = ['{"id":-1,"name":""}', '{"id":1,"name":"Alice"}'];
        $client = new MockModelClient(static function () use (&$answers): string {
            return array_shift($answers);
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $dispatcher->addSubscriber(new ValidatorSubscriber());
        $dispatcher->addListener(InvocationEvent::class, static function (InvocationEvent $event): void {
            $event->setModel(new Model('replacement', Capability::cases(), ['temperature' => 0.1, PlatformOptions::PROVIDER_OPTIONS => ['top_p' => 0.2]]));
        }, 20);

        $provider = new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog(), null, $dispatcher);
        $model = new Model('original', Capability::cases(), ['temperature' => 0.9, PlatformOptions::PROVIDER_OPTIONS => ['reasoning' => 'high']]);

        $provider->invoke($model, new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
            ValidatorSubscriber::VALIDATION_RETRIES => 1,
        ])->asObject();

        $this->assertCount(2, $client->getCalls());
        foreach ($client->getCalls() as $call) {
            $this->assertSame(0.1, $call['options']['temperature']);
            $this->assertSame(['top_p' => 0.2], $call['options'][PlatformOptions::PROVIDER_OPTIONS]);
        }
    }

    public function testNoRetryHappensByDefault()
    {
        $calls = [];
        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":1,"name":"Alice"}',
        ]);

        $deferred = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
        ]);

        try {
            $deferred->asObject();
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ValidationException::class));
        } catch (ValidationException) {
            $this->assertCount(1, $calls);
        }
    }

    public function testRetryCountCanBeConfiguredOnTheSubscriber()
    {
        $calls = [];
        $provider = $this->createProvider($calls, [
            '{"id":-1,"name":""}',
            '{"id":1,"name":"Alice"}',
        ], new ValidatorSubscriber(null, 1));

        $user = $provider->invoke('gpt-4o', new MessageBag(Message::ofUser('Who is the user?')), [
            PlatformSubscriber::RESPONSE_FORMAT => UserWithConstraints::class,
        ])->asObject(UserWithConstraints::class);

        $this->assertSame('Alice', $user->name);
        $this->assertCount(2, $calls);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createResultEvent(object $object, ValidatorSubscriber $subscriber, array $options): ResultEvent
    {
        $options[PlatformSubscriber::RESPONSE_FORMAT] = $object::class;

        $model = new Model('gpt-4');
        $invocation = new InvocationEvent($model, new MessageBag(), $options);
        $subscriber->processInput($invocation);

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('supports')->willReturn(true);
        $converter->method('convert')->willReturn(new ObjectResult($object));

        $event = new ResultEvent($model, new DeferredResult($converter, new InMemoryRawResult(), $invocation->getOptions()), $invocation->getOptions());
        $subscriber->processResult($event);

        return $event;
    }

    private function textOf(MessageInterface $message): string
    {
        $content = $message->getContent();

        $this->assertIsArray($content);
        $this->assertInstanceOf(Text::class, $content[0]);

        return $content[0]->getText();
    }

    /**
     * @param list<MessageBag> $calls
     * @param list<string>     $answers
     */
    private function createProvider(array &$calls, array $answers, ?ValidatorSubscriber $subscriber = null, EventDispatcher $dispatcher = new EventDispatcher()): ProviderInterface
    {
        $dispatcher->addSubscriber(new PlatformSubscriber());
        $dispatcher->addSubscriber($subscriber ?? new ValidatorSubscriber());

        // The model client only sees the normalized payload, so record the inputs on the event instead.
        $dispatcher->addListener(InvocationEvent::class, static function (InvocationEvent $event) use (&$calls): void {
            $calls[] = $event->getInput();
        }, -100);

        return MockPlatformFactory::createProvider(
            static function () use (&$calls, $answers): string {
                return $answers[\count($calls) - 1];
            },
            new FallbackModelCatalog(),
            null,
            $dispatcher,
        );
    }

    /**
     * @param string[] $chunks
     */
    private function buildStreamWithListener(array $chunks): StreamResult
    {
        $generator = (static function () use ($chunks): \Generator {
            foreach ($chunks as $chunk) {
                yield new TextDelta($chunk);
            }
        })();

        return new StreamResult(
            $generator,
            [new PartialObjectStreamListener(new Serializer(), UserWithConstraints::class)],
        );
    }

    private function createValidator(): \Symfony\Component\Validator\Validator\ValidatorInterface
    {
        return \Symfony\Component\Validator\Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }
}
