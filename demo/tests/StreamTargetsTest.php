<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Result\ToolCall;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Turbo ignores a stream without a matching element, so the targets of the worker's updates have to
 * exist in the placeholder of their conversation - and only there.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[CoversNothing]
final class StreamTargetsTest extends TestCase
{
    /**
     * @param list<array{string, array<string, mixed>}> $updates
     */
    #[DataProvider('provideTemplates')]
    public function testUpdatesOnlyTargetTheirConversation(string $template, string $placeholder, array $updates)
    {
        $twig = new Environment(new FilesystemLoader(__DIR__.'/../templates'), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('ux_icon', static fn (string $name): string => ''));
        $twig->addFunction(new TwigFunction('live_action', static fn (string $name, array $arguments = []): string => ''));
        $twig->addFunction(new TwigFunction('path', static fn (string $name, array $parameters = []): string => '/'.$name));
        $twig->addFilter(new TwigFilter('markdown_to_html', static fn (string $markdown): string => $markdown));
        $twig->addFunction(new TwigFunction('movie_suggestions', static fn (iterable $suggestions): array => []));
        $twig->addFunction(new TwigFunction('movie', static fn (int|string $id): ?object => null));

        $page = $twig->createTemplate(\sprintf("{%% import '%s' as bot %%}{{ bot.%s(conversation) }}", $template, $placeholder));
        $current = $page->render(['conversation' => 'current']);
        $next = $page->render(['conversation' => 'next']);

        foreach ($updates as [$block, $context]) {
            $html = $twig->load($template)->renderBlock($block, ['conversation' => 'current'] + $context);

            if (1 !== preg_match('/<turbo-stream action="\w+" target="([^"]+)">/', $html, $matches)) {
                $this->fail(\sprintf('The block "%s" renders no Turbo Stream.', $block));
            }

            // A step is updated after it was added to the list, all other targets are part of the placeholder
            $added = 'step_updated' === $block ? $twig->load($template)->renderBlock('step_added', ['conversation' => 'current'] + $context) : '';

            $this->assertStringContainsString(\sprintf('id="%s"', $matches[1]), $current.$added, $block);
            $this->assertStringNotContainsString(\sprintf('id="%s"', $matches[1]), $next, $block);
        }
    }

    /**
     * @return iterable<string, array{string, string, list<array{string, array<string, mixed>}>}>
     */
    public static function provideTemplates(): iterable
    {
        $commentary = ['type' => 'commentary', 'text' => 'Searching'];
        $message = Message::ofAssistant('Done.');
        $question = Message::ofUser('Hello');

        yield 'Movies' => ['movies/_reply.html.twig', 'answering', [
            ['step_added', ['step' => $commentary, 'index' => 0]],
            ['step_added', ['step' => ['type' => 'tool', 'name' => 'movie_search', 'arguments' => ['query' => 'dreams']], 'index' => 1]],
            ['step_updated', ['step' => $commentary, 'index' => 0]],
            ['answer_updated', ['answer' => 'Do', 'suggestions' => []]],
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
            ['finished', ['message' => Message::ofAssistant($suspended = (new ToolCall('call_1', 'add_to_watchlist', ['id' => 1]))->suspend()), 'question' => $question, 'waiting' => [$suspended]]],
        ]];

        yield 'Knowledge' => ['knowledge/_reply.html.twig', 'researching', [
            ['step_added', ['step' => $commentary, 'index' => 0]],
            ['step_added', ['step' => ['type' => 'tool', 'text' => 'Searching', 'source' => 'youtube'], 'index' => 1]],
            ['step_updated', ['step' => $commentary, 'index' => 0]],
            ['answer_updated', ['answer' => 'Do']],
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
        ]];

        yield 'MCP' => ['mcp/_reply.html.twig', 'answering', [
            ['tool_called', ['tool' => 'weather_get_weather']],
            ['answer_updated', ['answer' => 'Do']],
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
        ]];

        yield 'Handoff' => ['handoff/_reply.html.twig', 'answering', [
            ['handed_off', ['handoff' => ['specialist' => 'billing', 'reasoning' => 'About a refund']]],
            ['answer_updated', ['answer' => 'Do']],
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
        ]];

        yield 'Speech' => ['speech/_reply.html.twig', 'answering', [
            ['transcribed', ['transcript' => 'Hello']],
            ['status_updated', ['status' => 'Answering']],
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
        ]];

        yield 'Image editing' => ['image_edit/_reply.html.twig', 'editing', [
            ['finished', ['message' => $message, 'question' => $question, 'waiting' => []]],
        ]];
    }
}
