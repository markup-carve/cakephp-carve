<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use Cake\Core\Configure;
use Cake\Core\Plugin;
use Cake\Http\ServerRequest;
use Cake\Routing\Router;
use Cake\View\View;
use MarkupCarve\CakeCarve\CakeCarvePlugin;
use MarkupCarve\CakeCarve\View\Helper\CarveEditorHelper;
use MarkupCarve\Carve\Option\UrlPolicy;
use PHPUnit\Framework\TestCase;

class CarveEditorHelperTest extends TestCase
{
    private View $view;

    protected function setUp(): void
    {
        parent::setUp();
        Plugin::getCollection()->add(new CakeCarvePlugin(['name' => 'MarkupCarve/CakeCarve']));
        Router::reload();
        Configure::write('App.jsBaseUrl', 'js/');
        Configure::write('App.cssBaseUrl', 'css/');
        $request = (new ServerRequest())
            ->withData('body', "= Hi\n\n<b> & \"text\"\n")
            ->withAttribute('cspScriptNonce', 'abc')
            ->withAttribute('cspStyleNonce', 'def');
        $this->view = new View($request);
        $this->view->loadHelper('Form');
        $this->view->Form->create();
    }

    protected function tearDown(): void
    {
        Plugin::getCollection()->remove('MarkupCarve/CakeCarve');
        Configure::delete('Carve');
        Configure::delete('App.jsBaseUrl');
        Configure::delete('App.cssBaseUrl');
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function options(array $options = [], array $config = []): array
    {
        $html = (new CarveEditorHelper($this->view, $config))->control('body', $options);
        self::assertSame(1, preg_match('/data-carve-editor="([^"]*)"/', $html, $match));
        $decoded = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testControlIsATextareaWithTheSource(): void
    {
        $html = (new CarveEditorHelper($this->view))->control('body', ['label' => 'Article', 'rows' => 20]);
        self::assertStringContainsString('<label for="body">Article</label>', $html);
        self::assertMatchesRegularExpression('/<textarea name="body"[^>]* rows="20"/', $html);
        self::assertStringContainsString("= Hi\n\n&lt;b&gt; &amp; &quot;text&quot;", $html);
    }

    public function testAssetsAreAddedOnce(): void
    {
        $helper = new CarveEditorHelper($this->view);
        $helper->control('body');
        $helper->control('teaser');
        self::assertSame(
            '<script src="/markup_carve/cake_carve/js/carve-editor.js" type="module" nonce="abc"></script>',
            trim($this->view->fetch('script')),
        );
        self::assertSame(
            '<link rel="stylesheet" href="/markup_carve/cake_carve/css/carve-editor.css" nonce="def">',
            trim($this->view->fetch('css')),
        );
        self::assertFileExists(Plugin::path('MarkupCarve/CakeCarve') . 'webroot/js/carve-editor.js');
        self::assertFileExists(Plugin::path('MarkupCarve/CakeCarve') . 'webroot/css/carve-editor.css');
    }

    public function testAssetsCanBeLeftToTheApplication(): void
    {
        (new CarveEditorHelper($this->view, ['assets' => false]))->control('body');
        self::assertSame('', $this->view->fetch('script'));
        self::assertSame('', $this->view->fetch('css'));
    }

    public function testFieldOptionsOverrideTheHelperConfiguration(): void
    {
        $config = ['toolbar' => ['bold', '|', 'link'], 'labels' => ['bold' => 'Größe "fett"']];
        self::assertSame($config + ['mode' => 'visual'], $this->options([], $config));
        self::assertSame(
            ['toolbar' => ['italic'], 'labels' => ['bold' => 'Größe "fett"'], 'mode' => 'source'],
            $this->options(['editor' => ['toolbar' => ['italic'], 'mode' => 'source']], $config),
        );
    }

    public function testUrlPolicyOfTheRendererReachesTheEditor(): void
    {
        Configure::write('Carve.urlPolicy', ['deny' => ['javascript', 'ftp']]);
        self::assertSame(['deny' => ['javascript', 'ftp']], $this->options()['urlPolicy']);
        Configure::write('Carve.urlPolicy', new UrlPolicy(allow: ['https']));
        self::assertSame(['allow' => ['https']], $this->options()['urlPolicy']);
    }

    public function testOptionsStayReadableWhenTheFieldIsNotEscaped(): void
    {
        self::assertSame(['mode' => 'visual'], $this->options(['escape' => false, 'label' => '<b>Body</b>']));
    }

    public function testUrlsOfTheApplicationAreBuilt(): void
    {
        $options = $this->options([], ['uploadUrl' => '/images/upload?kind=a&b=1', 'mentionUrl' => '/users/suggest']);
        self::assertSame('/images/upload?kind=a&b=1', $options['uploadUrl']);
        self::assertSame('/users/suggest', $options['mentionUrl']);
        self::assertArrayNotHasKey('tagUrl', $options);
    }

    public function testDraftIsNamedAfterThePageAndTheField(): void
    {
        self::assertSame('/#body', $this->options([], ['draft' => true])['draft']);
        self::assertSame('article-7', $this->options([], ['draft' => 'article-7'])['draft']);
        self::assertArrayNotHasKey('draft', $this->options());
    }

    public function testSlashMenuAndCount(): void
    {
        self::assertSame(['mode' => 'visual'], $this->options());
        self::assertSame(
            ['mode' => 'visual', 'slashMenu' => false, 'count' => true],
            $this->options([], ['slashMenu' => false, 'count' => true]),
        );
    }
}
