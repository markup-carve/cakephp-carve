<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Command;

use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOutput;
use Closure;

final class RawOutput
{
    /**
     * Writes a document to stdout unchanged: CakePHP would read `<info>` in it as console styling and drop it.
     * A document that ends without a newline gets one.
     */
    public static function write(ConsoleIo $io, string $contents): void
    {
        // ConsoleIo sets the mode of its output but does not tell it, and a calling command goes on with the same one.
        $mode = Closure::bind(static fn (): int => $io->_out->getOutputAs(), null, ConsoleIo::class)();
        $io->setOutputAs(ConsoleOutput::RAW);
        try {
            $io->out($contents, $contents === '' || str_ends_with($contents, "\n") ? 0 : 1);
        } finally {
            $io->setOutputAs($mode);
        }
    }
}
