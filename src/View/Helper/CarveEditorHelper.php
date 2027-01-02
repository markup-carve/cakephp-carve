<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\View\Helper;

use Cake\Core\Configure;
use Cake\View\Helper;
use MarkupCarve\Carve\Option\UrlPolicy;
use function Cake\Core\h;

/**
 * Renders a form field with the visual Carve editor on top of its textarea.
 *
 * @extends \Cake\View\Helper<\Cake\View\View>
 *
 * @property \Cake\View\Helper\FormHelper $Form
 * @property \Cake\View\Helper\HtmlHelper $Html
 * @property \Cake\View\Helper\UrlHelper $Url
 */
class CarveEditorHelper extends Helper
{
    /**
     * - `toolbar`: button names in order, `|` between groups; null for the full toolbar.
     * - `labels`: editor texts by key, for translation.
     * - `mode`: `visual` or `source`, the view the field opens in.
     * - `slashMenu`: whether `/` in an empty paragraph offers blocks.
     * - `count`: whether the field shows its words and characters.
     * - `draft`: true or a name to keep unsaved text in the browser.
     * - `uploadUrl`, `mentionUrl`, `tagUrl`: URLs, as for `UrlHelper::build()`, of the application's own actions.
     * - `assets`: false when the application loads the script and the stylesheet itself.
     *
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'toolbar' => null,
        'labels' => [],
        'mode' => 'visual',
        'slashMenu' => true,
        'count' => false,
        'draft' => false,
        'uploadUrl' => null,
        'mentionUrl' => null,
        'tagUrl' => null,
        'assets' => true,
    ];

    /**
     * @var array<int|string, array<string, mixed>|string>
     */
    protected array $helpers = ['Form', 'Html', 'Url'];

    /**
     * A `FormHelper::control()` textarea with the editor.
     *
     * @param string $fieldName
     * @param array<string, mixed> $options `FormHelper::control()` options; `editor` overrides the helper's configuration for this field.
     */
    public function control(string $fieldName, array $options = []): string
    {
        $editor = $options['editor'] ?? [];
        unset($options['editor']);
        /** @var array<string, mixed> $config */
        $config = (is_array($editor) ? $editor : []) + $this->getConfig();
        if ($config['assets']) {
            $this->assets();
        }

        $json = $this->editorOptions($config, $fieldName);

        return $this->Form->control($fieldName, $options + [
            'type' => 'textarea',
            // `escape => false`, for a label with markup, leaves every attribute as it is.
            'data-carve-editor' => ($options['escape'] ?? true) ? $json : h($json),
        ]);
    }

    /**
     * Adds the stylesheet and the script to the layout's `css` and `script` blocks, once per page.
     */
    public function assets(): void
    {
        $this->Html->css('MarkupCarve/CakeCarve.carve-editor', ['block' => true]);
        $this->Html->script('MarkupCarve/CakeCarve.carve-editor', ['block' => true, 'type' => 'module']);
    }

    /**
     * @param array<string, mixed> $config
     * @param string $fieldName
     */
    private function editorOptions(array $config, string $fieldName): string
    {
        $draft = $config['draft'];
        $options = [
            'toolbar' => $config['toolbar'],
            'labels' => $config['labels'] ?: null,
            'mode' => $config['mode'],
            'urlPolicy' => $this->urlPolicy(),
            'slashMenu' => $config['slashMenu'] ? null : false,
            'count' => $config['count'] ? true : null,
            'draft' => $draft === true ? $this->getView()->getRequest()->getRequestTarget() . '#' . $fieldName : ($draft ?: null),
        ];
        foreach (['uploadUrl', 'mentionUrl', 'tagUrl'] as $name) {
            $url = $config[$name];
            $options[$name] = is_array($url) || is_string($url) ? $this->Url->build($url, ['escape' => false]) : null;
        }

        return json_encode(
            array_filter($options, static fn (mixed $value): bool => $value !== null),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function urlPolicy(): ?array
    {
        $policy = Configure::read('Carve.urlPolicy');
        if ($policy instanceof UrlPolicy) {
            $policy = ['allow' => $policy->allow, 'deny' => $policy->deny];
        }

        return is_array($policy) ? array_filter($policy, 'is_array') ?: null : null;
    }
}
