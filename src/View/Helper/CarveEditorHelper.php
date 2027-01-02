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
 */
class CarveEditorHelper extends Helper
{
    /**
     * - `toolbar`: button names in order, `|` between groups; null for the full toolbar.
     * - `labels`: editor texts by key, for translation.
     * - `mode`: `visual` or `source`, the view the field opens in.
     * - `assets`: false when the application loads the script and the stylesheet itself.
     *
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'toolbar' => null,
        'labels' => [],
        'mode' => 'visual',
        'assets' => true,
    ];

    /**
     * @var array<int|string, array<string, mixed>|string>
     */
    protected array $helpers = ['Form', 'Html'];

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

        $json = $this->editorOptions($config);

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
     */
    private function editorOptions(array $config): string
    {
        $options = [
            'toolbar' => $config['toolbar'],
            'labels' => $config['labels'] ?: null,
            'mode' => $config['mode'],
            'urlPolicy' => $this->urlPolicy(),
        ];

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
