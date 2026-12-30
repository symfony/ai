<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\AI\Mate\Bridge\Symfony\Capability\DotenvTool;
use Symfony\AI\Mate\Bridge\Symfony\Capability\MessengerFailedTool;
use Symfony\AI\Mate\Bridge\Symfony\Capability\ProfilerResourceTemplate;
use Symfony\AI\Mate\Bridge\Symfony\Capability\ProfilerTool;
use Symfony\AI\Mate\Bridge\Symfony\Capability\ServiceTool;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorRegistry;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\ConfigCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\DoctrineCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\ExceptionCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\FormCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\HttpClientCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\LoggerCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\MailerCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\MemoryCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\RequestCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\RouterCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\TimeCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\TranslationCollectorFormatter;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Bridge\Symfony\Service\ContainerProvider;
use Symfony\AI\Mate\Bridge\Symfony\Service\ServiceArgumentResolver;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Form\Extension\DataCollector\FormDataCollector;
use Symfony\Component\HttpClient\DataCollector\HttpClientDataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $configurator) {
    // Parameters
    $configurator->parameters()
        ->set('ai_mate_symfony.cache_dir', '%mate.root_dir%/var/cache');

    $services = $configurator->services();

    // Container introspection services (always available)
    $services->set(ContainerProvider::class);
    $services->set(ServiceArgumentResolver::class);

    $services->set(ServiceTool::class)
        ->args([
            '%ai_mate_symfony.cache_dir%',
            service(ContainerProvider::class),
            service(ServiceArgumentResolver::class),
        ]);

    // Dotenv inspection (optional - only if symfony/dotenv is available)
    if (class_exists(Dotenv::class)) {
        $services->set(DotenvTool::class)
            ->args(['%mate.root_dir%']);
    }

    // Not conditional on symfony/messenger: the scanned Capability directory autowires the class anyway.
    $services->set(MessengerFailedTool::class)
        ->args(['%mate.root_dir%', '%ai_mate_symfony.cache_dir%', service(ContainerProvider::class)]);

    // Profiler services (optional - only if profiler classes are available)
    if (class_exists(Profile::class)) {
        $configurator->parameters()
            ->set('ai_mate_symfony.profiler_dir', '%mate.root_dir%/var/cache/dev/profiler');

        $services->set(CollectorRegistry::class)
            ->args([tagged_iterator('ai_mate.profiler_collector_formatter')]);

        $services->set(ProfilerDataProvider::class)
            ->args([
                '%ai_mate_symfony.profiler_dir%',
                service(CollectorRegistry::class),
            ]);

        // Built-in collector formatters
        $services->set(ConfigCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(RequestCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(RouterCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(ExceptionCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(MailerCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(TranslationCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(DoctrineCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(TimeCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(LoggerCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        $services->set(MemoryCollectorFormatter::class)
            ->tag('ai_mate.profiler_collector_formatter');

        if (class_exists(HttpClientDataCollector::class)) {
            $services->set(HttpClientCollectorFormatter::class)
                ->tag('ai_mate.profiler_collector_formatter');
        }

        if (class_exists(FormDataCollector::class)) {
            $services->set(FormCollectorFormatter::class)
                ->tag('ai_mate.profiler_collector_formatter');
        }

        // Capabilities
        $services->set(ProfilerTool::class)
            ->args([service(ProfilerDataProvider::class)]);

        $services->set(ProfilerResourceTemplate::class)
            ->args([service(ProfilerDataProvider::class)]);
    }
};
