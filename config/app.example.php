<?php

declare(strict_types=1);

return [
    'Carve' => [
        'rendererClass' => \MarkupCarve\CakeCarve\Carve\CarveRenderer::class,
        'rawHtml' => false, // Explicit raw HTML stays escaped unless this is true.
        'urlPolicy' => ['deny' => ['javascript', 'vbscript', 'data', 'file']],
        'profile' => \MarkupCarve\Carve\Option\RenderProfile::Full, // Or 'full'.
        'mode' => \MarkupCarve\Carve\Option\RenderMode::Interactive, // Or 'interactive'.
        'sections' => true,
        'smartTypography' => true,
        'sourceLines' => false,
        'strictLosses' => false,
        'roundtrip' => false,
        'rules' => [], // Lint rule id => 'on' or 'off', e.g. ['heading-marker-mixed' => 'on'].
        'platforms' => [], // ['github'] runs the platform-* lint rules.
        'symbols' => [],
        'labels' => [],
        'includeRoot' => null, // Absolute root for renderFile() and lintFile().
        'includeResolver' => null, // Carve IncludeResolver or callable.
        'extensions' => [], // Carve ExtensionDefinition or ExtensionProvider.
        'renderers' => [], // Extension name => 'standard', a closure, a NodeRenderer or a StandardRenderer.
        'writers' => [], // Carve OutputWriter instances; one with the target 'text' replaces the text output.
        'presets' => [
            'default' => [],
            'comment' => ['profile' => \MarkupCarve\Carve\Option\RenderProfile::Comment],
            'trusted' => ['rawHtml' => true],
        ],
        'cache' => false,
        'debug' => null,
    ],
];
