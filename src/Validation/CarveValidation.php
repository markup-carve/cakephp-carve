<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Validation;

use InvalidArgumentException;
use MarkupCarve\CakeCarve\Carve\LintsWithOptions;
use MarkupCarve\CakeCarve\Carve\RendererFactory;
use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\RuleState;
use ReflectionMethod;
use Throwable;
use function Cake\I18n\__d;

final class CarveValidation
{
    /**
     * @var int
     */
    private const LINT_FINDINGS_SHOWN = 3;

    /**
     * @param mixed $check
     * @param array<string, mixed> $options
     * @param array<string, mixed>|null $context
     */
    public static function valid(mixed $check, array $options = [], ?array $context = null): string|bool
    {
        if ($check === null || $check === '') {
            return true;
        }
        if (!is_string($check)) {
            return __d('carve', 'Carve content must be text.');
        }
        try {
            $renderer = RendererFactory::create();
            $renderOptions = array_intersect_key($options, array_flip(['preset', 'profile', 'rawHtml', 'urlPolicy']));
            $strict = $options['strict'] ?? false;
            if (!is_bool($strict)) {
                throw new InvalidArgumentException('Carve strict must be a boolean.');
            }
            $rendered = $renderer->render($check, $renderOptions);
            foreach ($rendered->warnings() as $warning) {
                if (str_starts_with($warning['rule'] ?? '', 'profile-')) {
                    return __d('carve', 'Carve content contains markup disallowed by its profile.');
                }
            }
            if ($strict && $rendered->warnings() !== []) {
                [$shown, $more] = self::describe($rendered->warnings());

                return $more > 0
                    ? __d('carve', 'Carve content has parse warnings: {0} (and {1} more).', $shown, $more)
                    : __d('carve', 'Carve content has parse warnings: {0}.', $shown);
            }
            $lint = $options['lint'] ?? false;
            if (!is_bool($lint)) {
                throw new InvalidArgumentException('Carve lint must be a boolean.');
            }
            foreach (['lintRules', 'ignoreLintRules'] as $key) {
                if (isset($options[$key]) && (!is_array($options[$key]) || array_filter($options[$key], 'is_string') !== $options[$key])) {
                    throw new InvalidArgumentException('Invalid Carve ' . $key . '.');
                }
            }
            if ($lint) {
                $allowed = $options['lintRules'] ?? null;
                $allowed = is_array($allowed) ? $allowed : null;
                $ignored = $options['ignoreLintRules'] ?? [];
                $ignored = is_array($ignored) ? $ignored : [];
                $findings = [];
                $lintOptions = ['rules' => self::rules($allowed ?? [], $ignored)] + array_intersect_key($options, ['preset' => true]);
                $lintFindings = self::lintsWithOptions($renderer) ? $renderer->lintWith($check, $lintOptions) : $renderer->lint($check);
                foreach ($lintFindings as $finding) {
                    if (
                        ($allowed === null || in_array($finding['rule'], $allowed, true))
                        && !in_array($finding['rule'], $ignored, true)
                    ) {
                        $findings[] = $finding;
                    }
                }
                if ($findings) {
                    [$shown, $more] = self::describe($findings);

                    return $more > 0
                        ? __d('carve', 'Carve content has lint findings: {0} (and {1} more).', $shown, $more)
                        : __d('carve', 'Carve content has lint findings: {0}.', $shown);
                }
            }
            $length = $renderer->textLength($check, $renderOptions);
            if (isset($options['maxLength']) && $length > $options['maxLength']) {
                return __d('carve', 'Carve content is too long.');
            }
            if (isset($options['minLength']) && $length < $options['minLength']) {
                return __d('carve', 'Carve content is too short.');
            }
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return __d('carve', 'Invalid Carve content: {0}', $exception->getMessage());
        }

        return true;
    }

    /**
     * A renderer without `lintWith()`, or one that overrides `lint()` in a subclass below its `lintWith()`,
     * keeps the 0.2.1 behavior: its `lint()` findings, filtered.
     *
     * @phpstan-assert-if-true \MarkupCarve\CakeCarve\Carve\LintsWithOptions $renderer
     */
    private static function lintsWithOptions(object $renderer): bool
    {
        return $renderer instanceof LintsWithOptions
            && !is_subclass_of((new ReflectionMethod($renderer, 'lint'))->getDeclaringClass()->getName(), (new ReflectionMethod($renderer, 'lintWith'))->getDeclaringClass()->getName());
    }

    /**
     * Turns listed rules on and ignored rules off, so a style rule that is off by default can fire.
     * Ids the engine does not know stay plain filters, as before 0.2.3.
     *
     * @param array<mixed> $allowed
     * @param array<mixed> $ignored
     *
     * @return array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    private static function rules(array $allowed, array $ignored): array
    {
        $rules = [];
        foreach ($allowed as $rule) {
            if (is_string($rule) && LintRule::tryFrom($rule) !== null) {
                $rules[$rule] = RuleState::On;
            }
        }
        foreach ($ignored as $rule) {
            if (is_string($rule) && LintRule::tryFrom($rule) !== null) {
                $rules[$rule] = RuleState::Off;
            }
        }

        return $rules;
    }

    /**
     * Lists the first findings as `line:column rule: message` and counts the rest.
     *
     * @param array<array{rule: string|null, message: string, line: int, column: int}> $items
     *
     * @return array{string, int}
     */
    private static function describe(array $items): array
    {
        $lines = array_map(
            static fn (array $item): string => sprintf('%d:%d %s: %s', $item['line'], $item['column'], $item['rule'] ?? 'parse-warning', rtrim($item['message'], '.')),
            array_slice($items, 0, self::LINT_FINDINGS_SHOWN),
        );

        return [implode('; ', $lines), count($items) - self::LINT_FINDINGS_SHOWN];
    }
}
