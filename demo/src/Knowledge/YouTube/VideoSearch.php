<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Knowledge\YouTube;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\Effect;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Searches YouTube without an API key, via the internal API of its web client.
 *
 * The API is undocumented and may change any time - fine for a demo, not for production.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
#[AsTool('youtube_search', 'Searches YouTube for videos, returns their IDs, titles and channels', effects: [Effect::ReadOnly, Effect::OpenWorld])]
final class VideoSearch
{
    private const URL = 'https://www.youtube.com/youtubei/v1/search?prettyPrint=false';
    private const CLIENT_VERSION = '2.20250101.00.00';
    // Filters the results by type "video", leaving out channels, playlists and shorts shelves
    private const ONLY_VIDEOS = 'EgIQAQ==';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @param string $query The search terms
     *
     * @return list<SearchResult>
     */
    public function __invoke(string $query, int $limit = 5): array
    {
        $response = $this->httpClient->request('POST', self::URL, [
            'json' => [
                'context' => ['client' => ['clientName' => 'WEB', 'clientVersion' => self::CLIENT_VERSION, 'hl' => 'en', 'gl' => 'US']],
                'query' => $query,
                'params' => self::ONLY_VIDEOS,
            ],
        ]);

        $results = [];
        foreach ($this->findVideos($response->toArray()) as $video) {
            $results[] = new SearchResult(
                $video['videoId'],
                $this->text($video['title'] ?? null) ?? $video['videoId'],
                $this->text($video['ownerText'] ?? null),
                $this->text($video['lengthText'] ?? null),
                $this->text($video['publishedTimeText'] ?? null),
            );

            if (\count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * The results are nested deep in the layout of the page, next to ads and shelves.
     *
     * @param array<mixed> $data
     *
     * @return \Generator<array{videoId: string, ...}>
     */
    private function findVideos(array $data): \Generator
    {
        foreach ($data as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }

            if ('videoRenderer' === $key && \is_string($value['videoId'] ?? null)) {
                yield $value;

                continue;
            }

            yield from $this->findVideos($value);
        }
    }

    private function text(mixed $text): ?string
    {
        if (!\is_array($text)) {
            return null;
        }

        if (\is_string($text['simpleText'] ?? null)) {
            return $text['simpleText'];
        }

        if (!\is_array($text['runs'] ?? null)) {
            return null;
        }

        return implode('', \array_map(static fn (mixed $run): string => \is_array($run) && \is_string($run['text'] ?? null) ? $run['text'] : '', $text['runs']));
    }
}
