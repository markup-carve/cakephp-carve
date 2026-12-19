<?php

declare(strict_types=1);

namespace TestApp\Carve;

use MarkupCarve\CakeCarve\Carve\CarveRenderer;

final class ForwardingLintRenderer extends CarveRenderer
{
    public function lintWith(string $source, array $options = []): array
    {
        return parent::lintWith($source, $options);
    }
}
