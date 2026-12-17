<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Tests\Capability;

use HelgeSverre\Toon\Toon;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Bridge\Symfony\Capability\ProfilerResourceTemplate;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorRegistry;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\AI\Mate\Exception\InvalidArgumentException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ProfilerResourceTemplateTest extends TestCase
{
    private ProfilerResourceTemplate $template;
    private string $fixtureDir;

    protected function setUp(): void
    {
        $this->fixtureDir = __DIR__.'/../Fixtures/profiler';
        $registry = new CollectorRegistry([]);
        $provider = new ProfilerDataProvider($this->fixtureDir, $registry);

        $this->template = new ProfilerResourceTemplate($provider);
    }

    public function testGetProfileResourceReturnsValidStructure()
    {
        $resource = $this->template->getProfileResource('abc123');

        $this->assertArrayHasKey('uri', $resource);
        $this->assertArrayHasKey('mimeType', $resource);
        $this->assertArrayHasKey('text', $resource);
        $this->assertSame('symfony-profiler://profile/abc123', $resource['uri']);
        $this->assertSame('text/plain', $resource['mimeType']);
    }

    public function testGetProfileResourceIncludesMetadata()
    {
        $resource = $this->template->getProfileResource('abc123');

        $data = $this->decodeUntrusted($resource['text']);

        $this->assertArrayHasKey('token', $data);
        $this->assertArrayHasKey('method', $data);
        $this->assertArrayHasKey('url', $data);
        $this->assertArrayHasKey('status_code', $data);
        $this->assertArrayHasKey('collectors', $data);

        $this->assertSame('abc123', $data['token']);
    }

    public function testGetProfileResourceIncludesCollectorUris()
    {
        $resource = $this->template->getProfileResource('abc123');

        $data = $this->decodeUntrusted($resource['text']);

        $this->assertArrayHasKey('collectors', $data);
        $this->assertIsArray($data['collectors']);
        $this->assertNotEmpty($data['collectors']);

        // Check collector structure
        foreach ($data['collectors'] as $collector) {
            $this->assertArrayHasKey('name', $collector);
            $this->assertArrayHasKey('uri', $collector);
            $this->assertStringStartsWith('symfony-profiler://profile/abc123/', $collector['uri']);
        }
    }

    public function testGetProfileResourceGivesTheUrlWithoutItsQueryString()
    {
        $dir = sys_get_temp_dir().'/mate-profiler-resource-'.bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);

        try {
            $profile = new Profile('withquery');
            $profile->setIp('127.0.0.1');
            $profile->setMethod('GET');
            $profile->setUrl('http://localhost/login/check?user=jane&hash=link-secret');
            $profile->setStatusCode(302);
            $profile->setTime(time());
            $this->assertTrue((new FileProfilerStorage('file:'.$dir))->write($profile));
            clearstatcache();

            $template = new ProfilerResourceTemplate(new ProfilerDataProvider($dir, new CollectorRegistry([])));
            $data = $this->decodeUntrusted($template->getProfileResource('withquery')['text']);

            $this->assertSame('http://localhost/login/check?***REDACTED***', $data['url']);
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    public function testGetProfileResourceForNonExistentProfileReturnsError()
    {
        $resource = $this->template->getProfileResource('nonexistent');

        $data = Toon::decode($resource['text']);
        $this->assertIsArray($data);

        $this->assertArrayHasKey('error', $data);
        $this->assertSame('Profile not found', $data['error']);
    }

    public function testGetProfileResourceRejectsInvalidToken()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The profiler token "../../23/c1/abc123" is invalid');

        $this->template->getProfileResource('../../23/c1/abc123');
    }

    public function testGetCollectorResourceReturnsValidStructure()
    {
        $resource = $this->template->getCollectorResource('abc123', 'request');

        $this->assertArrayHasKey('uri', $resource);
        $this->assertArrayHasKey('mimeType', $resource);
        $this->assertArrayHasKey('text', $resource);
        $this->assertSame('symfony-profiler://profile/abc123/request', $resource['uri']);
    }

    public function testGetCollectorResourceReturnsToonContent()
    {
        $resource = $this->template->getCollectorResource('abc123', 'request');

        $data = $this->decodeUntrusted($resource['text']);

        $this->assertArrayHasKey('name', $data);
        $this->assertSame('request', $data['name']);
    }

    public function testResourcesReturnNonEmptyText()
    {
        $resources = [
            $this->template->getProfileResource('abc123'),
            $this->template->getCollectorResource('abc123', 'request'),
        ];

        foreach ($resources as $resource) {
            $this->assertNotEmpty($resource['text']);
            $this->assertIsString($resource['text']);
        }
    }

    public function testResourcesHandleErrorsGracefully()
    {
        $resource = $this->template->getCollectorResource('nonexistent', 'request');

        $this->assertArrayHasKey('text', $resource);
        $data = Toon::decode($resource['text']);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('error', $data);
    }

    public function testGetCollectorResourceRejectsInvalidToken()
    {
        $resource = $this->template->getCollectorResource('../../23/c1/abc123', 'request');

        $data = Toon::decode($resource['text']);
        $this->assertIsArray($data);
        $this->assertStringStartsWith('The profiler token "../../23/c1/abc123" is invalid', $data['error']);
    }

    public function testResourcesReturnAvailabilityErrorWhenProfilerSupportIsUnavailable()
    {
        $template = new ProfilerResourceTemplate();

        $resource = $template->getCollectorResource('abc123', 'request');

        $this->assertSame('symfony-profiler://profile/abc123/request', $resource['uri']);
        $data = Toon::decode($resource['text']);
        $this->assertIsArray($data);
        $this->assertSame('Symfony profiler resources are not available in this Mate workspace.', $data['error']);
    }

    /**
     * Decodes the text of a resource that carries application data, asserts the
     * untrusted-data envelope is present, and returns the payload.
     *
     * @return array<string, mixed>
     */
    private function decodeUntrusted(string $text): array
    {
        $decoded = Toon::decode($text);

        $this->assertIsArray($decoded);
        $this->assertSame(ResponseEncoder::UNTRUSTED_NOTICE, $decoded['_security_notice']);

        return $decoded['untrusted_data'];
    }
}
