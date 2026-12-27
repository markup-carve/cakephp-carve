<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use Closure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;

/**
 * The text behind each include id of one run, so a finding in it gets its line and column there. The id is the
 * resolver's own name for the text and need not be a path.
 *
 * @internal
 */
final class IncludeTexts
{
    /**
     * @var array<array-key, string>
     */
    private array $texts = [];

    public function text(string $id): string
    {
        return $this->texts[$id] ?? '';
    }

    /**
     * @param \MarkupCarve\Carve\Include\IncludeResolver|\Closure $resolver
     */
    public function recording(IncludeResolver|Closure $resolver): Closure
    {
        return function (IncludeRequest $request) use ($resolver): mixed {
            $response = $resolver instanceof IncludeResolver ? $resolver->resolve($request) : $resolver($request);
            if ($response instanceof IncludeResponse && $response->id !== null && $response->text !== null) {
                $this->texts[$response->id] = $response->text;
            }

            return $response;
        };
    }
}
