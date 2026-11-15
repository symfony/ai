<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Event;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\ProviderInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Event dispatched before platform invocation to allow modification of input data.
 *
 * @author Ramy Hakam <pencilsoft1@gmail.com>
 */
final class InvocationEvent extends Event
{
    /**
     * @var array<string, mixed>
     */
    private readonly array $invocationOptions;

    /**
     * @param array<string, mixed>|string|object $input
     * @param array<string, mixed>               $options
     */
    public function __construct(
        private Model $model,
        private array|string|object $input,
        private array $options = [],
        private readonly ?ProviderInterface $provider = null,
    ) {
        $this->invocationOptions = $options;
        $this->options = PlatformOptions::merge($model->getOptions(), $options);
    }

    public function getProvider(): ?ProviderInterface
    {
        return $this->provider;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    /**
     * The options of the new model replace the ones of the previous model, unless set on invocation or by a listener.
     */
    public function setModel(Model $model): void
    {
        if ($model === $this->model) {
            return;
        }

        $previousOptions = $this->model->getOptions();
        $newOptions = $model->getOptions();
        $key = PlatformOptions::PROVIDER_OPTIONS;

        $providerOptions = self::replaceModelOptions(
            $this->options[$key] ?? [],
            $previousOptions[$key] ?? [],
            $newOptions[$key] ?? [],
            $this->invocationOptions[$key] ?? [],
        );
        unset($this->options[$key], $previousOptions[$key], $newOptions[$key]);

        $this->options = self::replaceModelOptions($this->options, $previousOptions, $newOptions, $this->invocationOptions);
        if ([] !== $providerOptions) {
            $this->options[$key] = $providerOptions;
        }
        $this->model = $model;
    }

    /**
     * @return array<string, mixed>|string|object
     */
    public function getInput(): array|string|object
    {
        return $this->input;
    }

    /**
     * @param array<string, mixed>|string|object $input
     */
    public function setInput(array|string|object $input): void
    {
        $this->input = $input;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $previousOptions
     * @param array<string, mixed> $newOptions
     * @param array<string, mixed> $invocationOptions
     *
     * @return array<string, mixed>
     */
    private static function replaceModelOptions(array $options, array $previousOptions, array $newOptions, array $invocationOptions): array
    {
        $removedByListeners = array_diff_key($previousOptions, $options);

        foreach (array_diff_key($previousOptions, $invocationOptions) as $name => $value) {
            if (\array_key_exists($name, $options) && $value === $options[$name]) {
                unset($options[$name]);
            }
        }

        return array_merge(array_diff_key($newOptions, $removedByListeners), $options);
    }
}
