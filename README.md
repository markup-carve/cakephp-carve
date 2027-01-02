# CakePHP Carve

[![CI](https://github.com/markup-carve/cakephp-carve/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/markup-carve/cakephp-carve/actions/workflows/ci.yml?query=branch%3Amain)
[![Coverage](https://img.shields.io/codecov/c/github/markup-carve/cakephp-carve/main.svg)](https://app.codecov.io/github/markup-carve/cakephp-carve/tree/main)
[![PHPStan level](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](https://phpstan.org/)
[![Latest Stable Version](https://poser.pugx.org/markup-carve/cakephp-carve/v/stable.svg)](https://packagist.org/packages/markup-carve/cakephp-carve)
[![Minimum PHP Version](https://img.shields.io/badge/php-%3E%3D%208.2-8892BF.svg)](https://php.net/)
[![License](https://poser.pugx.org/markup-carve/cakephp-carve/license.svg)](LICENSE)
[![Total Downloads](https://poser.pugx.org/markup-carve/cakephp-carve/d/total.svg)](https://packagist.org/packages/markup-carve/cakephp-carve)

CakePHP Carve is a [Carve](https://markup-carve.github.io/carve/) plugin for CakePHP applications that need rendering, views, validation, persistence, and commands. See the [CakePHP Carve documentation](https://markup-carve.github.io/cakephp-carve/).

## Install

```sh
composer require markup-carve/cakephp-carve:^0.2
```

Requires PHP 8.2 or later, CakePHP 5.2 or later, and `markup-carve/carve-php` 0.2. Composer installs the required packages. Load the plugin and helper as shown in the [installation guide](https://markup-carve.github.io/cakephp-carve/guide/installation).

## Usage

```php
use MarkupCarve\CakeCarve\Carve\CarveRenderer;

$carve = new CarveRenderer();
$html = $carve->toHtml('# Hello');
$result = $carve->render('# Hello');
$headings = $result->toc();
$formatted = $carve->format("a  \nb\n");
$findings = $carve->lint("{#a}\nx\n\n{#a}\ny\n");
$styleFindings = (new CarveRenderer(['rules' => ['heading-marker-mixed' => 'on']]))->lint("# A\n\n== B\n");
$imported = $carve->import('<p>Hello</p>', 'html');
```

A form field with the visual editor, in a template:

```php
<?= $this->CarveEditor->control('body') ?>
```

## Documentation

- [CakePHP Carve documentation](https://markup-carve.github.io/cakephp-carve/)
- [Carve documentation](https://markup-carve.github.io/carve/)
- [Rendering and options](https://markup-carve.github.io/cakephp-carve/guide/rendering-and-options)
- [Views and helper](https://markup-carve.github.io/cakephp-carve/guide/views-and-helper)
- [Visual editor](https://markup-carve.github.io/cakephp-carve/guide/visual-editor)
- [Extensions](https://markup-carve.github.io/cakephp-carve/guide/extensions)
- [Commands](https://markup-carve.github.io/cakephp-carve/guide/commands)
- [Configuration](https://markup-carve.github.io/cakephp-carve/guide/configuration)
- [Live demo](https://sandbox.dereuromark.de/sandbox/cake-carve-examples)
