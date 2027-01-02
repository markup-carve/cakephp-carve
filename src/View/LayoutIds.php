<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\View;

/**
 * Keeps the ids of a layout apart from those of the body it shows. The layout is rendered with a marker as id prefix,
 * so that its ids and the links to them can be told from text and raw HTML.
 *
 * @internal
 */
final class LayoutIds
{
    /**
     * @param array<array-key, true> $own The ids Carve gave the layout.
     * @param array<array-key, true> $raw The ids in raw HTML of the layout.
     * @param array<array-key, true> $body
     * @param string $idPrefix The configured prefix.
     * @param string $rename What an id that the body has too gets in front.
     */
    private function __construct(
        private readonly array $own,
        private readonly array $raw,
        private readonly array $body,
        private readonly string $idPrefix,
        private readonly string $rename,
    ) {
    }

    /**
     * Takes the marker off and renames what the body has too: a fragment id, or the name of a group of inputs.
     *
     * @param string $html The layout, rendered with the marker and the configured prefix as id prefix.
     * @param string $marker
     * @param string $idPrefix The configured prefix.
     * @param string $body
     */
    public static function separate(string $html, string $marker, string $idPrefix, string $body): string
    {
        [$bodyIds, $bodyGroups] = self::names($body);
        $marked = [];
        [$rawIds, $rawGroups, $ownIds, $ownGroups] = self::names($html, $marker, $marked);
        $ids = new self($ownIds, $rawIds, $bodyIds, $idPrefix, self::freePrefix(array_intersect_key($ownIds, $bodyIds), $ownIds + $rawIds + $bodyIds));
        $groups = new self($ownGroups, $rawGroups, $bodyGroups, $idPrefix, self::freePrefix(array_intersect_key($ownGroups, $bodyGroups), $ownGroups + $rawGroups + $bodyGroups));

        $result = '';
        $at = 0;
        foreach ($marked as $attribute) {
            $value = $attribute['value'];
            $names = self::isGroup($attribute) ? $groups : $ids;
            $pattern = '/(^#)?' . $marker . (in_array($attribute['name'], ['id', 'name', 'href'], true) ? '(.*)/s' : '([^ \t\n\r\f]*)/');
            $new = preg_replace_callback($pattern, static fn (array $match): string => $match[1]
                . ($match[1] === '' ? $names->reference($match[2]) : $names->fragment($match[2])), $value) ?? $value;
            $result .= substr($html, $at, $attribute['offset'] - $at) . $new;
            $at = $attribute['offset'] + strlen($value);
        }

        // A host renderer can write the prefix outside of an attribute.
        return str_replace($marker, '', $result . substr($html, $at));
    }

    private function reference(string $value): string
    {
        $id = HtmlAttributes::decode($value);

        return (isset($this->own[$id]) && isset($this->body[$id]) ? $this->rename : '') . $value;
    }

    /**
     * The target of a link. As in a browser, an id that is equal to the fragment comes before one that is equal to it
     * once it is decoded.
     */
    private function fragment(string $value): string
    {
        $literal = HtmlAttributes::decode($value);
        foreach ([self::serialized($literal), rawurldecode($literal)] as $id) {
            if (isset($this->own[$id])) {
                return (isset($this->body[$id]) ? $this->rename : '') . $value;
            }
            if (isset($this->raw[$id]) || isset($this->body[$id])) {
                return $value;
            }
        }
        // An id read from the contents of the body has the configured prefix already.
        $rest = substr($literal, strlen($this->idPrefix));

        return isset($this->body[self::serialized($rest)]) || isset($this->body[rawurldecode($rest)]) ? substr($value, strlen($this->idPrefix)) : $value;
    }

    /**
     * The fragment as a browser writes it into the URL before it looks for an id.
     */
    private static function serialized(string $fragment): string
    {
        return (string)preg_replace_callback('/[^!#-;=?-_a-~]/', static fn (array $match): string => rawurlencode($match[0]), $fragment);
    }

    /**
     * The fragment ids and the names of input groups, first those without the marker, then those with it.
     *
     * @param string $html
     * @param string|null $marker
     * @param array<array{element: string, name: string, value: string, offset: int}> $marked Gets the attributes that hold the marker.
     *
     * @return array{array<array-key, true>, array<array-key, true>, array<array-key, true>, array<array-key, true>}
     */
    private static function names(string $html, ?string $marker = null, array &$marked = []): array
    {
        $names = [[], [], [], []];
        foreach (HtmlAttributes::read($html) as $attribute) {
            $value = $attribute['value'];
            if ($marker !== null && str_contains($value, $marker)) {
                $marked[] = $attribute;
            }
            $isGroup = self::isGroup($attribute);
            if (!$isGroup && $attribute['name'] !== 'id' && ($attribute['name'] !== 'name' || $attribute['element'] !== 'a')) {
                continue;
            }
            $own = $marker !== null && str_starts_with($value, $marker);
            $name = HtmlAttributes::decode($own ? substr($value, strlen($marker)) : $value);
            // An empty one names nothing.
            if ($name !== '') {
                $names[($own ? 2 : 0) + ($isGroup ? 1 : 0)][$name] = true;
            }
        }

        return $names;
    }

    /**
     * @param array{element: string, name: string, value: string, offset: int} $attribute
     */
    private static function isGroup(array $attribute): bool
    {
        return $attribute['name'] === 'name' && $attribute['element'] === 'input';
    }

    /**
     * A prefix that makes no id in use out of a repeated one, or out of an encoded link to it.
     *
     * @param array<array-key, true> $repeated
     * @param array<array-key, true> $used
     */
    private static function freePrefix(array $repeated, array $used): string
    {
        $taken = [];
        foreach (array_keys($used) as $id) {
            if (preg_match('/^layout-((?:([2-9]|[1-9]\d+)-)?(.*))/s', (string)$id, $match) !== 1) {
                continue;
            }
            foreach ([1 => $match[1], (int)$match[2] => $match[3]] as $number => $rest) {
                if (isset($repeated[$rest]) || isset($repeated[rawurldecode($rest)])) {
                    $taken[$number] = true;
                }
            }
        }
        $number = 1;
        while (isset($taken[$number])) {
            $number++;
        }

        return 'layout-' . ($number === 1 ? '' : $number . '-');
    }
}
