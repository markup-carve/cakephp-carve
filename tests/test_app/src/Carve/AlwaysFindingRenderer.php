<?php

declare(strict_types=1);

namespace TestApp\Carve;

use MarkupCarve\CakeCarve\Carve\CarveRenderer;

final class AlwaysFindingRenderer extends CarveRenderer
{
    public function lint(string $source): array
    {
        return [['rule' => 'house-rule', 'message' => 'Always.', 'line' => 1, 'column' => 1]];
    }
}
