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
    }
}
