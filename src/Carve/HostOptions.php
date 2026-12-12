<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SocialResolver;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * Validates CakePHP's existing configuration map once at the typed engine boundary.
 */
final readonly class HostOptions
{
    /**
     * @param array<string, mixed> $values CakePHP application configuration is dynamically typed.
     */
    public function __construct(private array $values)
    {
    }

    public function render(): Options
    {
        return new Options(
            profile: RenderProfile::from($this->string('profile', 'full')),
            mode: RenderMode::from($this->string('mode', 'interactive')),
            rawHtml: $this->boolean('rawHtml', false),
            smartTypography: $this->boolean('smartTypography', true),
            sourceLines: $this->boolean('sourceLines', false),
            sections: $this->boolean('sections', true),
            strictLosses: $this->boolean('strictLosses', false),
            roundtrip: $this->boolean('roundtrip', false),
            headingIds: HeadingIds::from($this->string('headingIds', 'keep-case')),
            headingShift: $this->integer('headingShift', 0),
            softBreak: SoftBreak::from($this->string('softBreak', 'newline')),
            symbols: $this->symbols(),
            extensions: $this->extensions(),
            includes: $this->includes(),
            renderers: $this->renderers(),
            urlPolicy: $this->urlPolicy(),
            labels: $this->labels(),
            social: $this->social(),
        );
    }

    public function parse(): Options
    {
        return new Options(
            extensions: $this->extensions(),
            includes: $this->includes(),
            headingIds: HeadingIds::from($this->string('headingIds', 'keep-case')),
        );
    }

    public function writer(string $target): Options
    {
        return new Options(
            smartTypography: $this->boolean('smartTypography', true),
            strictLosses: $this->boolean('strictLosses', false),
            urlPolicy: $this->urlPolicy(),
            headingShift: $target === 'markdown' ? $this->integer('headingShift', 0) : OptionDefault::Unset,
        );
    }

    public function format(bool $alignTables): Options
    {
        return new Options(
            alignTables: $alignTables,
            extensions: $this->extensions(),
        );
    }

    private function string(string $key, string $default): string
    {
        $value = $this->values[$key] ?? $default;
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Carve %s must be a string.', $key));
        }

        return $value;
    }

    private function boolean(string $key, bool $default): bool
    {
        $value = $this->values[$key] ?? $default;
        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('Carve %s must be a boolean.', $key));
        }

        return $value;
    }

    private function integer(string $key, int $default): int
    {
        $value = $this->values[$key] ?? $default;
        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('Carve %s must be an integer.', $key));
        }

        return $value;
    }

    /**
     * The configured symbol replacements.
     *
     * @throws \InvalidArgumentException
     *
     * @return array<string, string>
     */
    private function symbols(): array
    {
        $value = $this->values['symbols'] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException('Carve symbols must be a map.');
        }
        $symbols = [];
        foreach ($value as $key => $symbol) {
            if (!is_string($key) || !is_string($symbol)) {
                throw new InvalidArgumentException('Carve symbols must map strings to strings.');
            }
            $symbols[$key] = $symbol;
        }

        return $symbols;
    }

    /**
     * Extension definitions and bundles selected by the host.
     *
     * @throws \InvalidArgumentException
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    private function extensions(): array
    {
        $value = $this->values['extensions'] ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Carve extensions must be a list.');
        }
        $extensions = [];
        foreach ($value as $extension) {
            if (!$extension instanceof ExtensionDefinition && !$extension instanceof ExtensionProvider) {
                throw new InvalidArgumentException('Carve extensions must be definitions or providers.');
            }
            $extensions[] = $extension;
        }

        return $extensions;
    }

    private function includes(): ?Includes
    {
        $value = $this->values['includes'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('Carve includes must be a map.');
        }
        $resolver = $value['resolver'] ?? null;
        if (!$resolver instanceof IncludeResolver && !$resolver instanceof Closure && is_callable($resolver)) {
            $resolver = Closure::fromCallable($resolver);
        }
        if (!$resolver instanceof IncludeResolver && !$resolver instanceof Closure) {
            throw new InvalidArgumentException('Carve includes need a typed resolver.');
        }
        if ($resolver instanceof Closure) {
            $parameters = (new ReflectionFunction($resolver))->getParameters();
            $type = $parameters[0]->getType() ?? null;
            if (!$type instanceof ReflectionNamedType || $type->getName() !== IncludeRequest::class) {
                $legacy = $resolver;
                $resolver = static function (IncludeRequest $request) use ($legacy): IncludeResponse {
                    $result = $legacy([

                        'path' => $request->path,
                        'budget' => $request->budget,
                        'section' => $request->section,
                        'from' => $request->from,
                    ]);
                    if (!is_array($result)) {
                        throw new InvalidArgumentException('Carve include resolver must return a response map.');
                    }
                    $text = $result['text'] ?? null;
                    $id = $result['id'] ?? null;
                    if (($text !== null && !is_string($text)) || ($id !== null && !is_string($id))) {
                        throw new InvalidArgumentException('Carve include resolver text and id must be strings.');
                    }

                    return new IncludeResponse($text, $id);
                };
            }
        }
        $file = $value['file'] ?? null;
        $depth = $value['depth'] ?? null;
        $bytes = $value['bytes'] ?? null;
        $maxDiagnostics = $value['maxDiagnostics'] ?? null;
        if (
            ($file !== null && !is_string($file)) || ($depth !== null && !is_int($depth))
            || ($bytes !== null && !is_int($bytes)) || ($maxDiagnostics !== null && !is_int($maxDiagnostics))
        ) {
            throw new InvalidArgumentException('Carve include limits and file must have their typed values.');
        }

        return new Includes($resolver, $file, $depth, $bytes, $maxDiagnostics);
    }

    private function renderers(): Renderers
    {
        $value = $this->values['renderers'] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException('Carve renderers must be a map.');
        }
        $renderers = [];
        foreach ($value as $name => $renderer) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('Carve renderer names must be strings.');
            }
            if ($renderer === 'standard') {
                $renderer = new StandardRenderer();
            }
            if ($renderer instanceof Closure) {
                $legacy = $renderer;
                $renderer = new TrustedRawRenderer(static function ($node, $host) use ($legacy): OutputNode {
                    $output = $legacy($node, $host);

                    return $output instanceof OutputNode ? $output : new Raw((string)$output);
                });
            }
            if (!$renderer instanceof StandardRenderer && !$renderer instanceof NodeRenderer) {
                throw new InvalidArgumentException('Carve renderers need typed renderer registrations.');
            }
            $renderers[$name] = $renderer;
        }

        return new Renderers($renderers);
    }

    private function urlPolicy(): UrlPolicy
    {
        return new UrlPolicy($this->schemes('allow'), $this->schemes('deny'));
    }

    /**
     * The configured URL schemes for one policy side.
     *
     * @throws \InvalidArgumentException
     *
     * @return list<string>|null
     */
    private function schemes(string $key): ?array
    {
        $policy = $this->values['urlPolicy'] ?? [];
        if (!is_array($policy)) {
            throw new InvalidArgumentException('Carve URL policy must be a map.');
        }
        $values = $policy[$key] ?? null;
        if ($values === null) {
            return null;
        }
        if (!is_array($values)) {
            throw new InvalidArgumentException('Carve URL schemes must be a list.');
        }
        $schemes = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Carve URL schemes must be strings.');
            }
            $schemes[] = $value;
        }

        return $schemes;
    }

    private function labels(): Labels
    {
        $value = $this->values['labels'] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException('Carve labels must be a map.');
        }
        $labels = [];
        $extensions = [];
        foreach ($value as $key => $text) {
            if (!is_string($key) || !is_string($text)) {
                throw new InvalidArgumentException('Carve labels must map strings to strings.');
            }
            if (str_contains($key, '.')) {
                $extensions[$key] = $text;
            } else {
                $labels[$key] = $text;
            }
        }

        return new Labels(...$labels, extensions: $extensions);
    }

    private function social(): ?Social
    {
        $value = $this->values['social'] ?? null;
        if ($value === null || $value === []) {
            return null;
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('Carve social settings must be a map.');
        }
        $mentionUrl = $value['mentionUrl'] ?? null;
        $tagUrl = $value['tagUrl'] ?? null;
        $mention = $value['resolveMention'] ?? null;
        $tag = $value['resolveTag'] ?? null;
        if (
            ($mentionUrl !== null && !is_string($mentionUrl)) || ($tagUrl !== null && !is_string($tagUrl))
            || ($mention !== null && !$mention instanceof SocialResolver && !$mention instanceof Closure)
            || ($tag !== null && !$tag instanceof SocialResolver && !$tag instanceof Closure)
        ) {
            throw new InvalidArgumentException('Carve social settings need typed URLs and resolvers.');
        }
        $context = $value['context'] ?? null;
        if ($context !== null && !$context instanceof JsonValue) {
            $context = new JsonValue(json_encode($context, JSON_THROW_ON_ERROR));
        }

        return new Social($mentionUrl, $tagUrl, $mention, $tag, $context);
    }
}
