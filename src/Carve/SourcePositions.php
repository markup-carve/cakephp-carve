<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

/**
 * Lines and columns of byte offsets in one source, as `Carve::positionOf()` counts them (C2-T-019), without
 * reading the source again for every offset.
 *
 * @internal
 */
final class SourcePositions
{
    /**
     * @var array<int, int>
     */
    private array $lineStarts;

    /**
     * The last answer as line, byte offset and column: the next offset on that line counts on from there.
     *
     * @var array{int, int, int}
     */
    private array $last = [0, 0, 1];

    public function __construct(private readonly string $source)
    {
        // A byte order mark is no column.
        $this->lineStarts = [str_starts_with($source, "\u{FEFF}") ? 3 : 0];
        for ($at = strpos($source, "\n"); $at !== false; $at = strpos($source, "\n", $at + 1)) {
            $this->lineStarts[] = $at + 1;
        }
    }

    /**
     * @return array{int, int}
     */
    public function at(int $offset): array
    {
        $low = 0;
        $high = count($this->lineStarts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->lineStarts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        [$line, $from, $column] = $this->last;
        if ($line !== $low + 1 || $from > $offset) {
            $from = $this->lineStarts[$low];
            $column = 1;
        }
        $column += mb_strlen(substr($this->source, $from, max(0, $offset - $from)), 'UTF-8');
        $this->last = [$low + 1, max($from, $offset), $column];

        return [$low + 1, $column];
    }
}
