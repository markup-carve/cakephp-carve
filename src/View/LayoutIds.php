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
     * Takes the marker off and renames what the body has too: a fragment id, or the name of a group of inputs.
     *
     * @param string $html The layout, rendered with the marker and the configured prefix as id prefix.
     * @param string $marker
     * @param string $idPrefix The configured prefix.
     * @param string $body
     */
    public static function separate(string $html, string $marker, string $idPrefix, string $body): string
    {
        $layoutTags = self::tags($html);
        $bodyTags = self::tags($body);

        $groups = self::values($layoutTags, 'name', true);
        $renamed = self::renamed($groups, self::values($bodyTags, 'name', true), $marker);
        $html = preg_replace_callback(
            '/(<input\b[^<>]*?\sname=")' . $marker . '([^"]*)/i',
            static fn (array $match): string => $match[1] . ($renamed[$match[2]] ?? $match[2]),
            $html,
        ) ?? $html;

        $layoutIds = self::values($layoutTags, 'id') + self::values($layoutTags, 'name', false);
        $bodyIds = self::values($bodyTags, 'id') + self::values($bodyTags, 'name', false);
        $renamed = self::renamed($layoutIds, $bodyIds, $marker);

        return preg_replace_callback(
            '/(#?)' . $marker . '([^"\s]*)/',
            static function (array $match) use ($renamed, $layoutIds, $bodyIds, $marker, $idPrefix): string {
                [, $hash, $id] = $match;
                $key = $hash !== '' && !isset($layoutIds[$marker . $id]) ? rawurldecode($id) : $id;
                if (isset($renamed[$key])) {
                    return $hash . $renamed[$key];
                }
                // An id read from the contents of the body has the configured prefix already.
                $rest = substr($id, strlen($idPrefix));
                $isBodyId = !isset($layoutIds[$marker . $key]) && !isset($bodyIds[$key]) && isset($bodyIds[rawurldecode($rest)]);

                return $hash . ($hash !== '' && $isBodyId ? $rest : $id);
            },
            $html,
        ) ?? $html;
    }

    /**
     * The new names of the marked values that the body has too.
     *
     * @param array<array-key, true> $layout
     * @param array<array-key, true> $body
     * @param string $marker
     *
     * @return array<array-key, string>
     */
    private static function renamed(array $layout, array $body, string $marker): array
    {
        $repeated = [];
        $used = $body;
        foreach (array_keys($layout) as $value) {
            $value = (string)$value;
            $own = str_starts_with($value, $marker) ? substr($value, strlen($marker)) : null;
            $used[$own ?? $value] = true;
            if ($own !== null && isset($body[$own])) {
                $repeated[] = $own;
            }
        }
        $try = 1;
        do {
            $prefix = 'layout-' . ($try === 1 ? '' : $try . '-');
            $names = array_map(static fn (string $value): string => $prefix . $value, $repeated);
            $try++;
        } while (array_intersect_key(array_flip($names), $used) !== []);

        return array_combine($repeated, $names);
    }

    private static function tags(string $html): string
    {
        preg_match_all('/<[a-z][^<>]*+>/i', $html, $tags);

        return implode('', $tags[0]);
    }

    /**
     * @param string $tags
     * @param string $attribute
     * @param bool|null $inputs Whether to read only inputs, or everything else; null reads every tag.
     *
     * @return array<array-key, true>
     */
    private static function values(string $tags, string $attribute, ?bool $inputs = null): array
    {
        $element = match ($inputs) {
            null => '<',
            true => '<(?=input\b)',
            false => '<(?!input\b)',
        };
        preg_match_all('/' . $element . '[^<>]*?\s' . $attribute . '\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]++))/i', $tags, $matches);

        return array_fill_keys($matches[1], true);
    }
}
