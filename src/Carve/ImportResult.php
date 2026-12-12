<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Import\ImportResult as EngineImportResult;

final class ImportResult
{
    /**
     * @param string $value
     * @param string $sourceFormat
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Import\ImportResult $engineResult
     */
    public function __construct(
        public readonly string $value,
        public readonly string $sourceFormat,
        public readonly array $diagnostics,
        public readonly EngineImportResult $engineResult,
    ) {
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(): array
    {
        return array_values(array_filter(
            $this->diagnostics,
            static fn (Diagnostic $item): bool => $item->channel === Channel::RenderLoss
                || ($item->channel === Channel::ImportAssessment && in_array($item->fidelity, [Fidelity::Degraded, Fidelity::Dropped], true)),
        ));
    }
}
