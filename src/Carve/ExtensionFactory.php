<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use BackedEnum;
use InvalidArgumentException;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;

/**
 * Creates configured Carve extensions.
 *
 * @phpstan-import-type OptionValue from \MarkupCarve\Carve\Extension\Name
 */
class ExtensionFactory
{
    /**
     * @return list<string>
     */
    public static function types(): array
    {
        $types = array_merge(Name::values(), ['heading_level_shift', 'heading_levels']);
        sort($types);

        return $types;
    }

    /**
     * @param \MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider|\MarkupCarve\Carve\Extension\Name|array<mixed, mixed>|string $config
     *
     * @throws \InvalidArgumentException
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    public function create(ExtensionDefinition|ExtensionProvider|Name|array|string $config): array
    {
        if ($config instanceof ExtensionDefinition || $config instanceof ExtensionProvider) {
            return [$config];
        }
        if ($config instanceof Name) {
            $config = $config->value;
        }
        if (is_string($config)) {
            $config = ['type' => $config];
        }
        $type = $config['type'] ?? null;
        if ($type instanceof Name) {
            $type = $type->value;
        }
        if ($type === 'heading_levels' || $type === 'heading_level_shift') {
            foreach (array_keys($config) as $key) {
                if ($key !== 'type' && $key !== 'offset') {
                    throw new InvalidArgumentException(sprintf('Unknown Carve extension option "%s".', (string)$key));
                }
            }
            $offset = $config['offset'] ?? 1;
            if (!is_int($offset) || $offset < 0 || $offset > 5) {
                throw new InvalidArgumentException('Heading level offset must be an integer from 0 to 5.');
            }

            return [];
        }
        $name = is_string($type) ? Name::tryFrom($type) : null;
        if ($name === null) {
            throw new InvalidArgumentException(sprintf(
                'Carve 0.2 extension "%s" is not available yet.',
                is_string($type) ? $type : get_debug_type($type),
            ));
        }
        unset($config['type']);

        $options = [];
        foreach ($config as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Invalid Carve extension option name.');
            }
            $options[$key] = self::optionValue($value, $key);
        }

        return [$name->create($options)];
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @return OptionValue|null
     */
    private static function optionValue(mixed $value, string $key): array|string|float|int|bool|null
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if (is_array($value)) {
            $values = [];
            foreach ($value as $key => $item) {
                $values[$key] = self::optionValue($item, (string)$key);
            }

            return $values;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new InvalidArgumentException(sprintf('Invalid Carve extension option "%s" value.', $key));
    }
}
