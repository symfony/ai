<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\VertexAi\Gemini;

use Symfony\AI\Platform\Exception\RuntimeException;

/**
 * Assembles function calls whose arguments are streamed with "streamFunctionCallArguments".
 *
 * @phpstan-import-type Part from ResultConverter
 * @phpstan-import-type PartialArg from ResultConverter
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 *
 * @internal
 */
final class FunctionCallAssembler
{
    /**
     * @var array<int, array{functionCall: array{id?: string, name: string, args: mixed[]}, thoughtSignature?: string}>
     */
    private array $pending = [];

    /**
     * Holds back the fragments of a function call until its last one arrived.
     *
     * @param list<Part> $parts
     *
     * @return list<Part>
     */
    public function assemble(int $candidate, array $parts): array
    {
        $assembled = [];

        foreach ($parts as $part) {
            $fragment = $part['functionCall'] ?? null;

            if (null === $fragment || (!isset($this->pending[$candidate]) && !isset($fragment['willContinue']) && !isset($fragment['partialArgs']))) {
                $assembled[] = $part;
                continue;
            }

            if (!isset($this->pending[$candidate])) {
                $part['functionCall']['args'] ??= [];
                unset($part['functionCall']['partialArgs'], $part['functionCall']['willContinue']);
                $this->pending[$candidate] = $part;
            }

            foreach ($fragment['partialArgs'] ?? [] as $partialArg) {
                $this->apply($this->pending[$candidate]['functionCall']['args'], $partialArg);
            }

            if (true === ($fragment['willContinue'] ?? false)) {
                continue;
            }

            $assembled[] = $this->pending[$candidate];
            unset($this->pending[$candidate]);
        }

        return $assembled;
    }

    /**
     * @param mixed[]    $arguments
     * @param PartialArg $partialArg
     */
    private function apply(array &$arguments, array $partialArg): void
    {
        // A trailing "[]" or "{}" carries no value, it closes a list or an object.
        if (!preg_match('/^\$((?:\.[^.\[\]{}]+|\[\d+\])*)(\[\]|\{\})?$/', $partialArg['jsonPath'], $matches)) {
            throw new RuntimeException(\sprintf('Unsupported JSON path "%s" in streamed function call arguments.', $partialArg['jsonPath']));
        }

        $target = &$arguments;
        foreach (preg_split('/[.\[\]]+/', $matches[1], -1, \PREG_SPLIT_NO_EMPTY) as $segment) {
            if (!\is_array($target)) {
                $target = [];
            }
            $target = &$target[$segment];
        }

        if (isset($partialArg['stringValue'])) {
            $target = (\is_string($target) ? $target : '').$partialArg['stringValue'];
        } elseif (isset($partialArg['numberValue'])) {
            $target = $partialArg['numberValue'];
        } elseif (isset($partialArg['boolValue'])) {
            $target = $partialArg['boolValue'];
        } elseif (isset($matches[2])) {
            $target ??= [];
        }
    }
}
