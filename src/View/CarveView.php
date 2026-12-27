<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\View;

use Cake\Core\Configure;
use Cake\Event\EventManagerInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\View\View;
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
        $isLayout = $this->_currentType === static::TYPE_LAYOUT;
        // Derived from the layout, which cannot hold its own hash, so a cached layout keeps its key.
        $slot = 'carvecontent' . substr(hash('sha256', $source), 0, 16);
        $slots = 0;
        if ($isLayout) {
            // The body stands in as a paragraph of its own, so the layout is read as one document.
            $source = preg_replace('/(^[ \t]+)?\{\{content\}\}/m', "\n\n\$1" . $slot . "\n\n", $source, -1, $slots) ?? $source;
        }
        $source = preg_replace_callback('/\{\{([A-Za-z_][A-Za-z0-9_.]*)\}\}/', static function (array $match) use ($dataForView): string {
            $value = $dataForView;
            foreach (explode('.', $match[1]) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $match[0];
                }
                $value = $value[$part];
            }

            return is_scalar($value) || $value instanceof Stringable ? (string)$value : $match[0];
        }, $source) ?? $source;
        if ($isLayout) {
            $html = $renderer->toHtml($source);
            $content = $this->fetch('content');
            if ($slots === 0) {
                return $html . $content;
            }
            // A profile that flattens a container joins its paragraphs, so the text around the body is split again.
            $html = preg_replace_callback('/(<p(?: [^>]*)?>)(.*?)<\/p>/s', static function (array $match) use ($slot): string {
                if (!str_contains($match[2], $slot)) {
                    return $match[0];
                }
                $parts = array_map(static fn (string $part): string => trim($part) === '' ? '' : $match[1] . trim($part) . '</p>', explode($slot, $match[2]));

                return implode($slot, $parts);
            }, $html) ?? $html;

            return str_replace($slot, $content, $html);
        }
        $result = $renderer->render($source);
        $this->set('carve', ['meta' => $result->meta(), 'toc' => $result->toc()]);

        return $result->html();
    }
}
