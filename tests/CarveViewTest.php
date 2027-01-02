<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Closure;
use MarkupCarve\CakeCarve\View\CarveView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stringable;

class CarveViewTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cake-carve-view-' . bin2hex(random_bytes(5)) . '/';
        mkdir($this->root . 'layout', 0777, true);
        Configure::write('App.paths.templates', [$this->root]);
    }

    protected function tearDown(): void
    {
        unlink($this->root . 'page.crv');
        unlink($this->root . 'layout/site.crv');
        rmdir($this->root . 'layout');
        rmdir($this->root);
        Configure::delete('App.paths');
        parent::tearDown();
    }

    /**
     * @param string $layout
     * @param string $body
     * @param array<string, mixed> $options
     * @param \Stringable|string $name
     */
    private function view(string $layout, string $body = "Body.\n", array $options = [], Stringable|string $name = 'Ada'): string
    {
        file_put_contents($this->root . 'page.crv', $body);
        file_put_contents($this->root . 'layout/site.crv', $layout);
        $view = new CarveView(new ServerRequest(), null, null, $options + ['templatePath' => '', 'template' => 'page', 'layout' => 'site']);
        $view->set('name', $name);

        return $view->render();
    }

    public function testLayoutIsOneDocument(): void
    {
        self::assertSame(
            "<p><a href=\"/home\">Home</a></p>\n<p>Body.</p>",
            $this->view("[Home][h]\n\n{{content}}\n\n[h]: /home\n"),
        );
        $html = $this->view("Top[^a]\n\n{{content}}\n\n[^a]: Footer note.\n");
        self::assertStringContainsString('role="doc-noteref"', $html);
        self::assertGreaterThan(strpos($html, 'Body.'), strpos($html, 'Footer note.'));
    }

    public function testBodyStaysABlockOfItsOwn(): void
    {
        self::assertSame("<p>Hi Ada</p>\n<p>Body.</p>\n<p>end</p>", $this->view("Hi {{name}} {{content}} end\n"));
        self::assertSame("<p>a</p>\n<p>Body.</p>\n<p>Body.</p>", $this->view("a\n{{content}}\n{{content}}\n"));
        self::assertSame('<p>a</p><p>Body.</p>', $this->view("a\n"));
        self::assertSame("<div class=\"main\">\n  <p>Body.</p>\n</div>", $this->view("::: main\n{{content}}\n:::\n"));
    }

    public function testBodyIsNotReadAsLayoutSource(): void
    {
        self::assertSame("<p>a</p>\n<p>\$1 {{content}} {{other}} \\0</p>", $this->view("a\n\n{{content}}\n", "\$1 {{content}} {{other}} \\\\0\n"));
    }

    public function testBodyStaysABlockWhenTheProfileFlattensItsContainer(): void
    {
        self::assertSame('<p>Top</p><p>Body.</p><p>End</p>', $this->view("::: main\nTop\n{{content}}\nEnd\n:::\n", "Body.\n", ['preset' => 'comment']));
    }

    public function testMarkerInAViewVariableIsNotTheBody(): void
    {
        $layout = "Hi {{name}}\n\n{{content}}\n";
        $marker = 'carvecontent' . substr(hash('sha256', '0' . $layout), 0, 16);
        self::assertSame('<p>Hi ' . $marker . "</p>\n<p>Body.</p>", $this->view($layout, name: $marker));
    }

    public function testRawHtmlAroundTheBodyIsKept(): void
    {
        $layout = "```=html\n<!-- <p> -->\n```\n\n{{content}}\n";
        self::assertSame("<!-- <p> -->\n<p>Body.</p>", $this->view($layout, options: ['rawHtml' => true]));
    }

    public function testLongParagraphBeforeTheBody(): void
    {
        $long = str_repeat('a', 40000);
        self::assertSame('<p>' . $long . "</p>\n<p>Body.</p>", $this->view($long . "\n\n{{content}}\n"));
        self::assertSame(
            '<p>' . $long . '</p><p>Body.</p><p>End</p>',
            $this->view("::: main\n" . $long . "\n{{content}}\nEnd\n:::\n", options: ['profile' => 'comment']),
        );
    }

    public function testViewVariableIsReadOnce(): void
    {
        $layout = "{{name}}\n\n{{content}}\n";
        $marker = 'carvecontent' . substr(hash('sha256', '0' . $layout), 0, 16);
        $name = new class ($marker) implements Stringable {
            public function __construct(private string $value)
            {
            }

            public function __toString(): string
            {
                $value = $this->value;
                $this->value = 'second';

                return $value;
            }
        };
        self::assertSame('<p>' . $marker . "</p>\n<p>Body.</p>", $this->view($layout, name: $name));
    }

    public function testCachedLayoutIsReused(): void
    {
        Cache::setConfig('carve_layout', ['className' => 'Array']);
        try {
            $pool = Cache::pool('carve_layout');
            self::assertInstanceOf(ArrayEngine::class, $pool);
            $entries = Closure::bind(static fn (): int => count($pool->data), null, ArrayEngine::class);
            $options = ['cache' => ['config' => 'carve_layout']];
            $first = $this->view("a\n\n{{content}}\n", options: $options);
            self::assertSame(2, $entries());
            self::assertSame($first, $this->view("a\n\n{{content}}\n", options: $options));
            self::assertSame(2, $entries());
        } finally {
            Cache::drop('carve_layout');
        }
    }

    public function testPresetAndForeignViewOptions(): void
    {
        self::assertSame(
            "<p># A</p>\n<p># B</p>",
            $this->view("= A\n\n{{content}}\n", "= B\n", ['preset' => 'comment', 'serialize' => ['x']]),
        );
    }

    public function testLayoutIdsDoNotRepeatTheIdsOfTheBody(): void
    {
        $html = $this->view("Trip[^b]\n\n{{content}}\n\n[^b]: June.\n", "Walk[^a]\n\n[^a]: Pier.\n");

        preg_match_all('/\sid="([^"]*)"/', $html, $ids);
        self::assertSame(['layout-fnref1', 'fnref1', 'fn1', 'layout-fn1'], $ids[1]);
        preg_match_all('/\shref="#([^"]*)"/', $html, $links);
        self::assertSame(['layout-fn1', 'fn1', 'fnref1', 'layout-fnref1'], $links[1]);
    }

    public function testOnlyRepeatedLayoutIdsChange(): void
    {
        $html = $this->view(
            "{#top}\n= Top\n\n[a](#top) </#Über> [b](#Trip) [c](#Walk) </#Trip>\n\n{{content}}\n\n= Trip\n\n= Über\n\n{#layout-Trip}\nx\n",
            "= Trip\n\n== Walk\n\n[d](#Trip)\n\n== Über\n",
        );

        preg_match_all('/\sid="([^"]*)"/', $html, $ids);
        self::assertSame(['top', 'Trip', 'Walk', 'Über', 'layout-2-Trip', 'layout-2-Über', 'layout-Trip'], $ids[1]);
        preg_match_all('/\shref="#([^"]*)"/', $html, $links);
        self::assertSame(['top', 'layout-2-Über', 'layout-2-Trip', 'Walk', 'layout-2-Trip', 'Trip'], $links[1]);
    }

    public function testLayoutKeepsTheConfiguredIdPrefix(): void
    {
        $html = $this->view("= Trip\n\n{{content}}\n", "= Trip\n", ['idPrefix' => 'p-']);

        preg_match_all('/\sid="([^"]*)"/', $html, $ids);
        self::assertSame(['layout-p-Trip', 'p-Trip'], $ids[1]);
    }

    public function testLayoutTabsAreAGroupOfTheirOwn(): void
    {
        $tabs = ":::: tabs\n::: tab \"A\"\na\n:::\n::: tab \"B\"\nb\n:::\n::::\n";
        $html = $this->view($tabs . "\n{{content}}\n", $tabs, ['extensions' => ['tabs']]);

        preg_match_all('/<input\b[^>]*\sname="([^"]*)"/', $html, $names);
        self::assertCount(4, $names[1]);
        self::assertCount(2, array_unique($names[1]));
        preg_match_all('/\sid="([^"]*)"/', $html, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1]);
        self::assertStringNotContainsString('carvecontent', $html);
    }

    /**
     * @param string $layout
     * @param string $body
     * @param array<string, mixed> $options
     * @param array<string> $ids
     * @param array<string> $targets
     */
    #[DataProvider('layoutIds')]
    public function testLayoutIdsAndLinks(string $layout, string $body, array $options, array $ids, array $targets): void
    {
        $html = $this->view($layout, $body, $options);

        preg_match_all('/<[^<>]*\sid=["\']?([^"\'\s>]*)/', $html, $matches);
        self::assertSame($ids, $matches[1]);
        preg_match_all('/\shref="#([^"]*)"/', $html, $matches);
        self::assertSame($targets, $matches[1]);
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, array<string>, array<string>}>
     */
    public static function layoutIds(): array
    {
        $raw = static fn (string $html): string => '`' . $html . "`{=html}\n";

        return [
            'raw id in the layout' => [
                $raw('<i id="layout-Trip"></i>') . "\n{{content}}\n\n= Trip\n", "= Trip\n", ['rawHtml' => true],
                ['layout-Trip', 'Trip', 'layout-2-Trip'], [],
            ],
            'raw ids in the body' => [
                "{{content}}\n\n= Trip\n\n= Walk\n", $raw("<i id='Trip'></i><i id=Walk></i>"), ['rawHtml' => true],
                ['Trip', 'Walk', 'layout-Trip', 'layout-Walk'], [],
            ],
            'contents of a body with a prefix' => [
                "[go](#{{carve.toc.0.id}}) [own](#Trip)\n\n{{content}}\n\n= Trip\n", "= Walk\n", ['idPrefix' => 'p-'],
                ['p-Walk', 'p-Trip'], ['p-Walk', 'p-Trip'],
            ],
            'encoded link' => [
                "[go](#%C3%9Cber)\n\n{{content}}\n\n= Über\n", "= Über\n", [],
                ['Über', 'layout-Über'], ['layout-%C3%9Cber'],
            ],
            'numeric id' => [
                "[go](#5)\n\n{{content}}\n\n{#5}\nx\n", "{#5}\ny\n", [],
                ['5', 'layout-5'], ['layout-5'],
            ],
        ];
    }

    public function testInputGroupOfTheBodyIsNoId(): void
    {
        $html = $this->view("{{content}}\n\n= tabs-1\n", ":::: tabs\n::: tab \"A\"\na\n:::\n::::\n", ['extensions' => ['tabs']]);

        self::assertStringContainsString('name="tabs-1"', $html);
        self::assertStringContainsString('<section id="tabs-1">', $html);
    }

    /**
     * @param string $layout
     * @param string $body
     * @param string $expected
     * @param string $idPrefix
     */
    #[DataProvider('unusualLayoutIds')]
    public function testUnusualLayoutIds(string $layout, string $body, string $expected, string $idPrefix = ''): void
    {
        self::assertSame($expected, $this->view($layout, $body, ['rawHtml' => true, 'sections' => false, 'idPrefix' => $idPrefix]));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function unusualLayoutIds(): array
    {
        $raw = static fn (string $html): string => '`' . $html . "`{=html}\n";
        $layout = "[go](#Trip)\n\n{{content}}\n\n= Trip\n";
        $renamed = static fn (string $html): string => "<p><a href=\"#layout-Trip\">go</a></p>\n<p>" . $html . "</p>\n<h1 id=\"layout-Trip\">Trip</h1>";
        $kept = static fn (string $html): string => "<p><a href=\"#Trip\">go</a></p>\n<p>" . $html . "</p>\n<h1 id=\"Trip\">Trip</h1>";

        $quoted = '<i title="set id=else > now" id="Trip"></i>';
        $upper = "<I data-id=x ID = 'Trip'></I>";
        $twice = '<i id=One id=Trip></i>';
        $controls = '<select name=Trip></select><textarea name="Trip"><i id="Trip"></textarea>';
        $anchor = '<a name=Trip></a>';
        $comment = '<!-- <i id="Trip"> -->';
        $script = '<script>"<i id=\'Trip\'>"</script>';
        $ampersand = "<i id='A&#38;B'></i>";
        $svg = '<svg><title/><style/><desc><i id="Trip"></i></desc></svg>';
        $cdata = '<svg><![CDATA[<i id="Trip">]]></svg>';
        $mixed = '<i id="Ü%62er"></i><i id="Über"></i>';
        $encoded = '<i id="%54rip"></i><i id="Trip"></i>';

        return [
            'attribute text in a quoted value' => [$layout, $raw($quoted), $renamed($quoted)],
            'upper case and blanks' => [$layout, $raw($upper), $renamed($upper)],
            'second id of a tag' => [$layout, $raw($twice), $kept($twice)],
            'control names' => [$layout, $raw($controls), $kept($controls)],
            'named anchor' => [$layout, $raw($anchor), $renamed($anchor)],
            'comment' => [$layout, $raw($comment), $kept($comment)],
            'script' => [$layout, $raw($script), $kept($script)],
            'closed elements in a drawing' => [$layout, $raw($svg), $renamed($svg)],
            'text in a drawing' => [$layout, $raw($cdata), $kept($cdata)],
            'unrelated id with the layout prefix' => [
                $layout, "= Trip\n\n{#layout-Other}\nx\n",
                "<p><a href=\"#layout-Trip\">go</a></p>\n<h1 id=\"Trip\">Trip</h1>\n<p id=\"layout-Other\">x</p>\n<h1 id=\"layout-Trip\">Trip</h1>",
            ],
            'repeated id that starts with a number' => [
                "{{content}}\n\n{#1-Trip}\nx\n", $raw('<i id="1-Trip"></i><i id="layout-1-Trip"></i>'),
                "<p><i id=\"1-Trip\"></i><i id=\"layout-1-Trip\"></i></p>\n<p id=\"layout-2-1-Trip\">x</p>",
            ],
            'encoded id with the layout prefix' => [
                "[go](#%54rip)\n\n{{content}}\n\n= Trip\n", $raw('<i id="Trip"></i><i id="layout-%54rip"></i>'),
                "<p><a href=\"#layout-2-%54rip\">go</a></p>\n<p><i id=\"Trip\"></i><i id=\"layout-%54rip\"></i></p>\n<h1 id=\"layout-2-Trip\">Trip</h1>",
            ],
            'partly encoded link' => [
                "[go](#Ü%62er)\n\n{{content}}\n\n= Über\n", $raw($mixed),
                "<p><a href=\"#layout-Ü%62er\">go</a></p>\n<p>" . $mixed . "</p>\n<h1 id=\"layout-Über\">Über</h1>",
            ],
            'attribute text in the layout' => [
                "[x](url \"set id=else\"){#Trip} [go](#Trip)\n\n{{content}}\n", "= Trip\n",
                "<p><a href=\"url\" title=\"set id=else\" id=\"layout-Trip\">x</a> <a href=\"#layout-Trip\">go</a></p>\n<h1 id=\"Trip\">Trip</h1>",
            ],
            'ampersand' => [
                "{id=\"A&B\"}\n[go](#A%26B) [go](#A&B)\n\n{{content}}\n", $raw($ampersand),
                '<p id="layout-A&amp;B"><a href="#layout-A%26B">go</a> <a href="#layout-A&amp;B">go</a></p>' . "\n<p>" . $ampersand . '</p>',
            ],
            'link to an id of the body that looks encoded' => [
                "[go](#%54rip)\n\n{{content}}\n\n= Trip\n", $raw($encoded),
                "<p><a href=\"#%54rip\">go</a></p>\n<p>" . $encoded . "</p>\n<h1 id=\"layout-Trip\">Trip</h1>",
            ],
            'link to a raw id of the layout that looks encoded' => [
                "`<i id=\"%54rip\"></i>`{=html} [go](#%54rip)\n\n{{content}}\n\n= Trip\n", "= Trip\n",
                "<p><i id=\"%54rip\"></i> <a href=\"#%54rip\">go</a></p>\n<h1 id=\"Trip\">Trip</h1>\n<h1 id=\"layout-Trip\">Trip</h1>",
            ],
            'raw id of the layout with the prefix' => [
                "`<i id=\"p-Trip\"></i>`{=html} [go](#Trip)\n\n{{content}}\n", $raw('<i id="Trip"></i>'),
                "<p><i id=\"p-Trip\"></i> <a href=\"#p-Trip\">go</a></p>\n<p><i id=\"Trip\"></i></p>",
                'p-',
            ],
        ];
    }
}
