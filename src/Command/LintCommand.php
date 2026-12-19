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
            ->addOption('include-root', ['help' => 'Absolute root for include linting'])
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
        foreach ($paths as $path) {
            try {
                $root = $args->getOption('include-root');
                $options = is_string($root) ? ['includeRoot' => $root] : [];
                if ($rules !== []) {
                    $options['rules'] = $rules;
                }
                foreach (RendererFactory::create()->lintFile($path, $options) as $finding) {
                    $io->err(sprintf('%s:%d:%d: %s: %s', $finding['file'] ?? $path, $finding['line'], $finding['column'], $finding['rule'], $finding['message']));
                    $failed = true;
                }
            } catch (Throwable $exception) {
                $io->err($exception->getMessage());
                $failed = true;
            }
        }

        return $failed ? static::CODE_ERROR : static::CODE_SUCCESS;
    }
}
