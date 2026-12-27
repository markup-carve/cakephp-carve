<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Command;

use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOutput;

final class RawOutput
{
    /**
     * Writes a document to stdout unchanged: CakePHP would read `<info>` in it as console styling and drop it.
     * A document that ends without a newline gets one.
     */
    public static function write(ConsoleIo $io, string $contents): void
    {
        $io->setOutputAs(ConsoleOutput::RAW);
        $io->out($contents, $contents === '' || str_ends_with($contents, "\n") ? 0 : 1);
    }
}
