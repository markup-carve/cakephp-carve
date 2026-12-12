<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use MarkupCarve\CakeCarve\Carve\CarveRenderer;
use PHPUnit\Framework\TestCase;

final class Engine021Test extends TestCase
{
    public function testTheTypedEngineRendersTheNewArrowContract(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame(
            "<p>a &lt;=&gt; b</p>\n<p>⟶ ⟵ ⟷ ⟹ ⟸ ⟺</p>",
            $renderer->toHtml("a <=> b\n\n---> <--- <---> ===> <=== <===>\n"),
        );
    }

    public function testTypedExtensionAndHeadingMetadata(): void
    {
        $renderer = new CarveRenderer(['extensions' => ['heading_numbers']]);
        self::assertSame('1 Hello', $renderer->render("# Hello\n")->toc()[0]['text']);

        $symbols = new CarveRenderer(['symbols' => ['smile' => '☺']]);
        self::assertSame('Hello – ☺', $symbols->render("# Hello -- :smile:\n")->toc()[0]['text']);
    }

    public function testTextLengthKeepsCodeAndSeparators(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame(7, $renderer->textLength("foo\n\nbar"));
        self::assertSame(4, $renderer->textLength("```\ncode\n```\n"));
        self::assertSame('Logo', $renderer->render("# ![Logo](logo.png)\n")->toc()[0]['text']);
    }

    public function testExplicitHeadingIdAndExtensionFormatting(): void
    {
        $renderer = new CarveRenderer(['extensions' => ['heading_numbers']]);
        self::assertSame('mine', $renderer->render("{#mine}\n# Hello\n")->toc()[0]['id']);
        self::assertSame("= Hello\n", $renderer->format("# Hello\n"));
    }

    public function testInlineExtensionTextIsProjectedOnce(): void
    {
        $renderer = new CarveRenderer(['extensions' => ['spoiler']]);
        self::assertSame('A secret B', $renderer->render("# A :spoiler[secret] B\n")->toc()[0]['text']);
        self::assertSame(10, $renderer->textLength("A :spoiler[secret] B\n"));
    }

    public function testCallSymbolOverridesReachToc(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame('Hello ☺', $renderer->render("# Hello :smile:\n", [
            'symbols' => ['smile' => '☺'],
        ])->toc()[0]['text']);
    }
}
