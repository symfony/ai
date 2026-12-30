<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter;

use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorFormatterInterface;
use Symfony\Component\Form\Extension\DataCollector\FormDataCollector;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * @author Sandip Vanodiya <sandip.vanodiya.spaceo@gmail.com>
 *
 * @internal
 *
 * @implements CollectorFormatterInterface<FormDataCollector>
 */
final class FormCollectorFormatter implements CollectorFormatterInterface
{
    private const MAX_FORMS = 50;
    private const MAX_ERRORS = 50;

    public function getName(): string
    {
        return 'form';
    }

    /**
     * @return array{form_count: int, error_count: int, forms: list<array{name: string, type: string, submitted: bool, valid: bool|null}>, forms_truncated: bool, errors: list<array{field: string, message: string, violation_path: string|null}>, errors_truncated: bool}
     */
    public function format(DataCollectorInterface $collector): array
    {
        \assert($collector instanceof FormDataCollector);

        $data = $collector->getData();
        $forms = [];
        $errors = [];

        foreach ($data['forms'] as $name => $form) {
            $formErrors = $this->collectErrors($data['forms_by_hash'], $this->flatten((string) $name, $form));
            $submitted = isset($form['errors']);

            $forms[] = [
                'name' => (string) $name,
                'type' => (string) $form['type_class'],
                'submitted' => $submitted,
                'valid' => $submitted ? $form['view_vars']['valid'] ?? ([] === $formErrors) : null,
            ];
            $errors = [...$errors, ...$formErrors];
        }

        // Submitted first, so truncation drops the forms that were only displayed
        usort($forms, static fn (array $a, array $b): int => $b['submitted'] <=> $a['submitted']);

        return [
            'form_count' => \count($forms),
            'error_count' => \count($errors),
            'forms' => \array_slice($forms, 0, self::MAX_FORMS),
            'forms_truncated' => \count($forms) > self::MAX_FORMS,
            'errors' => \array_slice($errors, 0, self::MAX_ERRORS),
            'errors_truncated' => \count($errors) > self::MAX_ERRORS,
        ];
    }

    /**
     * @return array{form_count: int, error_count: int}
     */
    public function getSummary(DataCollectorInterface $collector): array
    {
        $data = $this->format($collector);

        return ['form_count' => $data['form_count'], 'error_count' => $data['error_count']];
    }

    /**
     * @return array<array-key, Data> The form and all its fields by full name
     */
    private function flatten(string $name, Data $form): array
    {
        $fields = [$name => $form];
        foreach ($form['children'] as $childName => $child) {
            $fields += $this->flatten('' === $name ? (string) $childName : $name.'['.$childName.']', $child);
        }

        return $fields;
    }

    /**
     * @param array<array-key, Data> $fields
     *
     * @return list<array{field: string, message: string, violation_path: string|null}>
     */
    private function collectErrors(Data $formsByHash, array $fields): array
    {
        $names = [];
        foreach ($fields as $name => $field) {
            $names[$field['id'] ?? ''] = (string) $name;
        }

        $errors = [];
        foreach ($fields as $name => $field) {
            // Only the view has the message templates and the errors that a controller added after the submission
            foreach ($field['view_vars']['errors']['errors'] ?? $field['errors'] ?? [] as $i => $error) {
                // The error of a hidden field is stored on its parent, only the submission knows the origin
                $submitted = $field['errors'][$i] ?? null;
                $origin = isset($submitted) && $submitted['message'] === $error['message'] ? $formsByHash[$submitted['origin']] : $field;
                $violation = $error['cause'] ?? $error['trace'][0] ?? null;

                $errors[] = [
                    'field' => $origin['id'] === $field['id'] ? (string) $name : $names[$origin['id']] ?? (string) $name,
                    'message' => $this->formatMessage($error),
                    'violation_path' => isset($violation['path']) ? (string) $violation['path'] : null,
                ];
            }
        }

        return $errors;
    }

    /**
     * The template has placeholders for submitted and stored values, but its text can be hand-written and contain some.
     */
    private function formatMessage(Data $error): string
    {
        $message = (string) ($error['messageTemplate'] ?? $error['message']);

        // A quoted value can contain quotes itself, so mask from the first quote to the last one
        return preg_replace(['/".*"/su', '/(?<!\S)\S*\p{N}\S*/u'], '***', $message) ?? '***';
    }
}
