<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\View;

use Cake\Core\Configure;
use Cake\Event\EventManagerInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\View\View;
use MarkupCarve\CakeCarve\Carve\CarveRendererInterface;
use MarkupCarve\CakeCarve\Carve\RendererFactory;
use Stringable;

class CarveView extends View
{
    /**
     * View options of CakePHP's JSON and XML views, which a controller may set for every view class it offers.
     *
     * @var array<string>
     */
    private const FOREIGN_OPTIONS = ['serialize', 'jsonOptions', 'jsonp', 'xmlOptions', 'rootNode'];

    protected string $_ext = '.crv';

    /**
     * @param \Cake\Http\ServerRequest|null $request
     * @param \Cake\Http\Response|null $response
     * @param \Cake\Event\EventManagerInterface|null $eventManager
     * @param array<string, mixed> $viewOptions
     */
    public function __construct(
        ?ServerRequest $request = null,
        ?Response $response = null,
        ?EventManagerInterface $eventManager = null,
        array $viewOptions = [],
    ) {
        $global = Configure::read('Carve');
        parent::__construct($request, $response, $eventManager, $viewOptions + (is_array($global) ? $global : []));
    }

    /**
     * @param string $templateFile
     * @param array<string, mixed> $dataForView
     */
    protected function _evaluate(string $templateFile, array $dataForView): string
    {
        $source = file_get_contents($templateFile);
        if ($source === false) {
            return '';
        }
        $renderer = RendererFactory::create(array_diff_key($this->getConfig(), array_flip(self::FOREIGN_OPTIONS)));
        if ($this->_currentType === static::TYPE_LAYOUT) {
            return $this->layout($renderer, $source, $dataForView);
        }
        $result = $renderer->render(self::interpolate($source, $dataForView));
        $this->set('carve', ['meta' => $result->meta(), 'toc' => $result->toc()]);

        return $result->html();
    }

    /**
     * Renders the layout as one document, with a paragraph of its own standing in for the body.
     *
     * @param \MarkupCarve\CakeCarve\Carve\CarveRendererInterface $renderer
     * @param string $layout
     * @param array<string, mixed> $dataForView
     */
    private function layout(CarveRendererInterface $renderer, string $layout, array $dataForView): string
    {
        $content = $this->fetch('content');
        $try = 0;
        $values = [];
        do {
            // Not random, so a cached layout keeps its key; a view variable that holds the marker gets another one.
            $slot = 'carvecontent' . substr(hash('sha256', $try++ . $layout), 0, 16);
            $source = preg_replace('/(^[ \t]+)?\{\{content\}\}/m', "\n\n\$1" . $slot . "\n\n", $layout, -1, $slots) ?? $layout;
            $source = self::interpolate($source, $dataForView, $values);
        } while (substr_count($source, $slot) > $slots);
        $marker = $slot . '-';
        $idPrefix = $renderer->resolveOptions()['idPrefix'] ?? '';
        $idPrefix = is_string($idPrefix) ? $idPrefix : '';
        $html = LayoutIds::separate($renderer->toHtml($source, ['idPrefix' => $marker . $idPrefix]), $marker, $idPrefix, $content);
        if ($slots === 0) {
            return $html . $content;
        }
        // A profile that flattens a container joins its paragraphs, so the text around the body is split again. The
        // tags and the comment end a paragraph cannot hold keep a `<p>` in raw HTML from matching.
        $inline = '(?:(?!' . $slot . '|-->|<\/?(?:p|div|section|h[1-6]|ul|ol|li|dl|dt|dd|table|t[rdh]|blockquote|figure|pre|script|style)\b).)*+';
        $html = preg_replace_callback('/(<p(?: [^>]*)?>)((?:' . $inline . $slot . ')++' . $inline . ')<\/p>/s', static function (array $match) use ($slot): string {
            $parts = array_map(static fn (string $part): string => trim($part) === '' ? '' : $match[1] . trim($part) . '</p>', explode($slot, $match[2]));

            return implode($slot, $parts);
        }, $html) ?? $html;

        return str_replace($slot, $content, $html);
    }

    /**
     * @param string $source
     * @param array<string, mixed> $dataForView
     * @param array<string, string> $values The values already read, so a second pass gives the same ones.
     */
    private static function interpolate(string $source, array $dataForView, array &$values = []): string
    {
        return preg_replace_callback('/\{\{([A-Za-z_][A-Za-z0-9_.]*)\}\}/', static function (array $match) use ($dataForView, &$values): string {
            if (isset($values[$match[1]])) {
                return $values[$match[1]];
            }
            $value = $dataForView;
            foreach (explode('.', $match[1]) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $match[0];
                }
                $value = $value[$part];
            }

            return $values[$match[1]] = is_scalar($value) || $value instanceof Stringable ? (string)$value : $match[0];
        }, $source) ?? $source;
    }
}
