<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Capability;

use Symfony\AI\Mate\Attribute\MateResourceTemplate;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\AI\Mate\Encoding\SecretRedactor;
use Symfony\AI\Mate\Exception\RuntimeException;

/**
 * Resource templates for accessing Symfony profiler data.
 *
 * @phpstan-type ProfileResourceData array{
 *     uri: string,
 *     mimeType: string,
 *     text: string,
 * }
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ProfilerResourceTemplate
{
    public function __construct(
        private readonly ?ProfilerDataProvider $dataProvider = null,
    ) {
    }

    /**
     * @return ProfileResourceData
     */
    #[MateResourceTemplate(
        uriTemplate: 'symfony-profiler://profile/{token}',
        name: 'symfony-profile-data',
        description: 'Full profile details including metadata (method, url, status, time, ip) and complete list of available collectors with URIs for accessing collector-specific data'
    )]
    public function getProfileResource(string $token): array
    {
        $dataProvider = $this->getDataProvider();
        $profileData = $dataProvider->findProfile($token);
        if (null === $profileData) {
            return [
                'uri' => "symfony-profiler://profile/{$token}",
                'mimeType' => 'text/plain',
                'text' => ResponseEncoder::encode(['error' => 'Profile not found']),
            ];
        }

        $profile = $profileData->getProfile();
        $collectors = $dataProvider->listAvailableCollectors($token);

        $collectorResources = [];
        foreach ($collectors as $collectorName) {
            $collectorResources[] = [
                'name' => $collectorName,
                'uri' => \sprintf('symfony-profiler://profile/%s/%s', $token, $collectorName),
            ];
        }

        $data = [
            'token' => $profile->getToken(),
            'method' => $profile->getMethod(),
            'url' => SecretRedactor::redactUrl($profile->getUrl()),
            'status_code' => $profile->getStatusCode(),
            'time' => $profile->getTime(),
            'ip' => $profile->getIp(),
            'parent_profile' => $profile->getParentToken() ? \sprintf('symfony-profiler://profile/%s', $profile->getParentToken()) : null,
            'collectors' => $collectorResources,
        ];

        if (null !== $profileData->getContext()) {
            $data['context'] = $profileData->getContext();
        }

        return [
            'uri' => "symfony-profiler://profile/{$token}",
            'mimeType' => 'text/plain',
            'text' => ResponseEncoder::encodeUntrusted($data),
        ];
    }

    /**
     * @return ProfileResourceData
     */
    #[MateResourceTemplate(
        uriTemplate: 'symfony-profiler://profile/{token}/{collector}',
        name: 'symfony-collector-data',
        description: 'Detailed collector-specific data (e.g., request parameters, response content, database queries, events, exceptions). Use symfony-profiler://profile/{token} resource to discover available collectors'
    )]
    public function getCollectorResource(string $token, string $collector): array
    {
        try {
            $data = $this->getDataProvider()->getCollectorData($token, $collector);

            return [
                'uri' => "symfony-profiler://profile/{$token}/{$collector}",
                'mimeType' => 'text/plain',
                'text' => ResponseEncoder::encodeUntrusted($data),
            ];
        } catch (\Throwable $e) {
            return [
                'uri' => "symfony-profiler://profile/{$token}/{$collector}",
                'mimeType' => 'text/plain',
                'text' => ResponseEncoder::encode(['error' => $e->getMessage()]),
            ];
        }
    }

    private function getDataProvider(): ProfilerDataProvider
    {
        if (null === $this->dataProvider) {
            throw new RuntimeException('Symfony profiler resources are not available in this Mate workspace.');
        }

        return $this->dataProvider;
    }
}
