<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use MarkupCarve\CakeCarve\Carve\RendererFactory;
use MarkupCarve\Carve\Option\LintRule;
use Throwable;

class LintCommand extends Command
{
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser->addArgument('files', ['separator' => ',', 'required' => true])
            ->addOption('include-root', ['help' => 'Root directory for include linting'])
            ->addOption('rule', ['help' => 'Turn a lint rule on (`id` or `id=on`) or off (`id=off`); repeatable', 'multiple' => true]);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $failed = false;
        try {
            $paths = FilePaths::expand($args->getArrayArgument('files') ?? []);
        } catch (Throwable $exception) {
            $io->err($exception->getMessage());

            return static::CODE_ERROR;
        }
        $rules = [];
        foreach ($args->getArrayOption('rule') ?? [] as $setting) {
            [$rule, $state] = explode('=', (string)$setting, 2) + [1 => 'on'];
            if (LintRule::tryFrom($rule) === null || !in_array($state, ['on', 'off'], true)) {
                $io->err('Invalid --rule ' . $setting . ': expected a lint rule id, optionally with =on or =off.');

                return static::CODE_ERROR;
            }
            $rules[$rule] = $state;
        }
        $root = $args->getOption('include-root');
        if (is_string($root)) {
            $root = realpath($root) ?: $root;
        }
        $reported = [];
        foreach ($paths as $path) {
            try {
                $options = is_string($root) ? ['includeRoot' => $root] : [];
                if ($rules !== []) {
                    $options['rules'] = $rules;
                }
                $renderer = RendererFactory::create();
                $includeRoot = self::includeRoot($renderer->resolveOptions($options));
                foreach ($renderer->lintFile($path, $options) as $finding) {
                    // A file that is linted itself and included by another one reports its findings once.
                    $file = $finding['file'] ?? $path;
                    $key = serialize([
                        self::identity($file, $includeRoot),
                        $finding['line'],
                        $finding['column'],
                        $finding['rule'],
                        $finding['message'],
                    ]);
                    if (isset($reported[$key])) {
                        continue;
                    }
                    $reported[$key] = true;
                    $io->err(sprintf('%s:%d:%d: %s: %s', $file, $finding['line'], $finding['column'], $finding['rule'], $finding['message']));
                    $failed = true;
                }
            } catch (Throwable $exception) {
                $io->err($exception->getMessage());
                $failed = true;
            }
        }

        return $failed ? static::CODE_ERROR : static::CODE_SUCCESS;
    }

    /**
     * The root that include ids are relative to, or null where a custom resolver names its texts itself.
     *
     * @param array<string, mixed> $options
     */
    private static function includeRoot(array $options): ?string
    {
        $root = $options['includeRoot'] ?? null;

        return is_string($root) && ($options['includeResolver'] ?? $options['includes'] ?? null) === null ? $root : null;
    }

    private static function identity(string $file, ?string $includeRoot): string
    {
        if (str_starts_with($file, '/')) {
            return realpath($file) ?: $file;
        }

        return $includeRoot === null ? $file : (realpath($includeRoot . '/' . $file) ?: $file);
    }
}
