<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Profiler\Service;

use Symfony\AI\Mate\Bridge\Symfony\Profiler\Exception\InvalidCollectorException;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Exception\ProfileNotFoundException;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Model\ProfileData;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Model\ProfileIndex;
use Symfony\AI\Mate\Exception\InvalidArgumentException;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * Reads and parses profiler data files.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 *
 * @phpstan-type CollectorDataArray array{
 *     name: string,
 *     data: array<string, mixed>,
 *     summary: array<string, mixed>,
 * }
 *
 * @internal
 */
final class ProfilerDataProvider
{
    public const MAX_LIMIT = 500;

    /**
     * Key-name substrings (case-insensitive) used to redact values in the raw
     * fallback dump of collectors that have no dedicated formatter. Best-effort:
     * a secret stored under a non-sensitive key name is only caught when it is
     * embedded in a URL or in a header-like `Name: value` pair (see
     * scrubStringValue). Bare `AUTH` is excluded to avoid redacting diagnostic
     * keys like `authenticated`/`author`, while the `AUTH_` prefix form catches
     * the `auth_basic`/`auth_bearer`/`auth_ntlm` HttpClient request options.
     *
     * @var array<string>
     */
    private const SENSITIVE_RAW_KEY_PATTERNS = [
        'PASSWORD',
        'PASSWD',
        'PASSPHRASE',
        'PWD',
        'SECRET',
        'TOKEN',
        'JWT',
        'API_KEY',
        'APIKEY',
        'ACCESS_KEY',
        'SIGNING_KEY',
        'ENCRYPTION_KEY',
        'OAUTH',
        'AUTH_',
        'AUTHORIZATION',
        'AUTHENTICATION',
        'CREDENTIAL',
        'PRIVATE',
        'BEARER',
        'CSRF',
        'XSRF',
        'SESSION',
        'SESSID',
        'SIGNATURE',
        'SALT',
        'COOKIE',
        'OTP',
    ];

    /**
     * @var array<string|int, FileProfilerStorage>
     */
    private readonly array $storages;

    /**
     * @param string|array<string, string> $profilerDir
     */
    public function __construct(
        string|array $profilerDir,
        private readonly CollectorRegistry $collectorRegistry,
    ) {
        $this->storages = $this->createStorages($profilerDir);
    }

    /**
     * @return array<ProfileIndex>
     */
    public function readIndex(?int $limit = null): array
    {
        $allProfiles = [];

        foreach ($this->storages as $context => $storage) {
            $profiles = $storage->find(null, null, \PHP_INT_MAX, null);

            foreach ($profiles as $profileData) {
                $allProfiles[] = new ProfileIndex(
                    token: $profileData['token'],
                    ip: $profileData['ip'],
                    method: $profileData['method'],
                    url: $profileData['url'],
                    time: $profileData['time'],
                    statusCode: $profileData['status_code'] ?? null,
                    parentToken: $profileData['parent'] ?? null,
                    context: \is_string($context) ? $context : null,
                    type: $profileData['virtual_type'] ?? null,
                );
            }
        }

        usort($allProfiles, static fn ($a, $b) => $b->getTime() <=> $a->getTime());

        if (null !== $limit) {
            return \array_slice($allProfiles, 0, $limit);
        }

        return $allProfiles;
    }

    public function findProfile(string $token): ?ProfileData
    {
        $this->validateToken($token);

        foreach ($this->storages as $context => $storage) {
            $profile = $storage->read($token);

            if (null !== $profile) {
                return new ProfileData(
                    profile: $profile,
                    context: \is_string($context) ? $context : null,
                );
            }
        }

        return null;
    }

    /**
     * The newest matching profiles (at most MAX_LIMIT, which also applies when $limit <= 0), and how many match in total.
     *
     * @param array<string, mixed> $criteria
     *
     * @return array{profiles: list<ProfileIndex>, total: int}
     */
    public function searchProfiles(array $criteria, int $limit = 20): array
    {
        $allResults = [];

        $start = isset($criteria['from']) ? strtotime($criteria['from']) : null;
        $end = isset($criteria['to']) ? strtotime($criteria['to']) : null;

        foreach ($this->storages as $context => $storage) {
            // Reading each storage in full keeps "total" exact across profiler directories.
            $profiles = $storage->find(
                $criteria['ip'] ?? null,
                $criteria['url'] ?? null,
                \PHP_INT_MAX,
                $criteria['method'] ?? null,
                false !== $start ? $start : null,
                false !== $end ? $end : null,
                isset($criteria['statusCode']) ? (string) $criteria['statusCode'] : null,
            );

            foreach ($profiles as $profileData) {
                if (isset($criteria['context']) && $criteria['context'] !== $context) {
                    continue;
                }

                $allResults[] = new ProfileIndex(
                    token: $profileData['token'],
                    ip: $profileData['ip'],
                    method: $profileData['method'],
                    url: $profileData['url'],
                    time: $profileData['time'],
                    statusCode: $profileData['status_code'] ?? null,
                    parentToken: $profileData['parent'] ?? null,
                    context: \is_string($context) ? $context : null,
                    type: $profileData['virtual_type'] ?? null,
                );
            }
        }

        usort($allResults, static fn ($a, $b) => $b->getTime() <=> $a->getTime());

        return [
            'profiles' => \array_slice($allResults, 0, $limit > 0 ? min($limit, self::MAX_LIMIT) : self::MAX_LIMIT),
            'total' => \count($allResults),
        ];
    }

    /**
     * @return CollectorDataArray
     */
    public function getCollectorData(string $token, string $collectorName): array
    {
        $profileData = $this->findProfile($token);

        if (null === $profileData) {
            throw new ProfileNotFoundException(\sprintf('Profile not found for token: "%s"', $token));
        }

        $profile = $profileData->getProfile();
        $collectors = $profile->getCollectors();

        // Find collector by short name
        $collectorData = null;
        foreach ($collectors as $collector) {
            if ($collector->getName() === $collectorName) {
                $collectorData = $collector;
                break;
            }
        }

        if (null === $collectorData) {
            throw new InvalidCollectorException(\sprintf('Collector "%s" not found in profile "%s"', $collectorName, $token));
        }

        $formatter = $this->collectorRegistry->get($collectorName);

        if (null === $formatter) {
            // No dedicated formatter: the raw collector internals are dumped
            // verbatim, so apply best-effort key-based redaction to avoid
            // leaking secrets from collectors such as security, form or
            // http_client that nobody has distilled yet.
            return [
                'name' => $collectorName,
                'data' => ['raw' => $this->redactRawData($this->extractRawData($collectorData))],
                'summary' => [],
            ];
        }

        return [
            'name' => $collectorName,
            'data' => $formatter->format($collectorData),
            'summary' => $formatter->getSummary($collectorData),
        ];
    }

    /**
     * @return array<string>
     */
    public function listAvailableCollectors(string $token): array
    {
        $profileData = $this->findProfile($token);

        if (null === $profileData) {
            throw new ProfileNotFoundException(\sprintf('Profile not found for token: "%s"', $token));
        }

        $collectors = $profileData->getProfile()->getCollectors();

        return array_values(\array_map(
            static fn ($collector) => $collector->getName(),
            $collectors
        ));
    }

    public function getLatestProfile(): ?ProfileIndex
    {
        $profiles = $this->readIndex(1);

        return $profiles[0] ?? null;
    }

    /**
     * FileProfilerStorage turns the token into a file path, and older http-kernel versions do not check it.
     */
    private function validateToken(string $token): void
    {
        if (1 !== preg_match('/^[a-zA-Z0-9_-]++$/D', $token)) {
            throw new InvalidArgumentException(\sprintf('The profiler token "%s" is invalid: only letters, digits, dashes and underscores are allowed.', $token));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRawData(DataCollectorInterface $collector): array
    {
        if (!$collector instanceof DataCollector) {
            return [];
        }

        $class = new \ReflectionClass(DataCollector::class);
        $property = $class->getProperty('data');
        $data = $property->getValue($collector);

        if ($data instanceof Data) {
            $raw = $data->getValue(true);

            return \is_array($raw) ? $raw : [];
        }

        if (\is_array($data)) {
            return $this->convertDataObjects($data);
        }

        return [];
    }

    /**
     * Recursively redact values whose key matches a sensitive pattern, and scrub
     * secrets embedded in string values (e.g. the request URL the http_client
     * collector stores under a non-sensitive `url` key, or the `curlCommand` it
     * builds from every request header).
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function redactRawData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && $this->isSensitiveRawKey($key)) {
                $data[$key] = '***REDACTED***';
                continue;
            }

            if (\is_array($value)) {
                $data[$key] = $this->redactRawData($value);
            } elseif (\is_string($value)) {
                $data[$key] = $this->scrubStringValue($value);
            }
        }

        return $data;
    }

    /**
     * Scrub secrets embedded anywhere in a string value, in three passes: the
     * value of every header-like `Name: value` pair whose name is sensitive,
     * every absolute URL the string contains, and the query string of every
     * bare request target. The http_client collector stores a ready-to-run
     * `curlCommand` plus the raw curl transcript under `info.debug`, both of
     * which carry the credentials of the whole exchange - request headers, the
     * request line, a `Location:` redirect target, `Set-Cookie:` - without a key
     * name or a value shape that gives them away. Everything else is kept so the
     * exchange stays readable.
     */
    private function scrubStringValue(string $value): string
    {
        $value = preg_replace_callback(
            '~(?P<name>[A-Za-z][A-Za-z0-9_-]*)(?P<separator>:[ \t]*)[^\r\n\']+~',
            function (array $match): string {
                if (!$this->isSensitiveRawKey($match['name'])) {
                    return $match[0];
                }

                return $match['name'].$match['separator'].'***REDACTED***';
            },
            $value,
        ) ?? $value;

        $value = preg_replace_callback(
            '~[a-z][a-z0-9+.\-]*://[^\s\'"]+~i',
            fn (array $match): string => $this->scrubUrlValue($match[0]),
            $value,
        ) ?? $value;

        // A request line such as `> GET /v1/me?access_token=... HTTP/1.1` carries
        // its credentials in a bare target that no scheme introduces. Only a
        // token that both starts a word and starts with a slash qualifies, so
        // prose that merely ends in a question mark is left alone, and the path
        // itself is kept next to the method and the protocol version.
        return preg_replace('~(?<![^\s\'"])(/[^\s\'"?]*)\?[^\s\'"]*~', '$1?***REDACTED***', $value) ?? $value;
    }

    /**
     * Drop userinfo and redact the query string / fragment of a URL value, where
     * credentials and tokens commonly live, keeping scheme, host and path.
     */
    private function scrubUrlValue(string $value): string
    {
        // Drop the whole userinfo segment (both `user:pass@` and a bare
        // `token@` credential-as-username form).
        $value = preg_replace('~(://)[^/@\s]*@~', '$1', $value) ?? $value;
        $value = preg_replace('~\?[^#\s]*~', '?***REDACTED***', $value) ?? $value;
        $value = preg_replace('~#[^\s]*~', '', $value) ?? $value;

        return $value;
    }

    private function isSensitiveRawKey(string $key): bool
    {
        // Normalise hyphens to underscores so `api-key` / `x-api-key` match the
        // underscore-style patterns too.
        $upperKey = str_replace('-', '_', strtoupper($key));
        foreach (self::SENSITIVE_RAW_KEY_PATTERNS as $pattern) {
            if (str_contains($upperKey, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function convertDataObjects(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof Data) {
                $data[$key] = $value->getValue(true);
            } elseif (\is_array($value)) {
                $data[$key] = $this->convertDataObjects($value);
            }
        }

        return $data;
    }

    /**
     * @param string|array<string, string> $profilerDir
     *
     * @return array<string|int, FileProfilerStorage>
     */
    private function createStorages(string|array $profilerDir): array
    {
        if (\is_string($profilerDir)) {
            return [0 => new FileProfilerStorage('file:'.$profilerDir)];
        }

        $storages = [];
        foreach ($profilerDir as $context => $dir) {
            $storages[$context] = new FileProfilerStorage('file:'.$dir);
        }

        return $storages;
    }
}
