<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

/**
 * A renderer that lints a string with call options, as `lintFile()` does for a file.
 * Separate from `CarveRendererInterface` so existing custom renderers stay compatible.
 */
interface LintsWithOptions
{
    /**
     * @param string $source
     * @param array<string, mixed> $options Call options such as `preset`, `rules` and `platforms`.
     *
     * @return array<array{rule: string, message: string, line: int, column: int}>
     */
    public function lintWith(string $source, array $options = []): array;
}
