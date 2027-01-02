<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\View;

use Generator;

/**
 * Reads the attributes of the start tags in HTML, with the tag boundaries and quotes a browser sees. One pass.
 *
 * @internal
 */
final class HtmlAttributes
{
    /**
     * Elements whose content holds no tags.
     *
     * @var array<string>
     */
    private const TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * @var string
     */
    private const BLANKS = " \t\n\r\f";

    private int $at = 0;

    private function __construct(private readonly string $html)
    {
    }

    /**
     * @return \Generator<int, array{element: string, name: string, value: string, offset: int}> The value as written, and where it starts.
     */
    public static function read(string $html): Generator
    {
        return (new self($html))->tags();
    }

    public static function decode(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return \Generator<int, array{element: string, name: string, value: string, offset: int}>
     */
    private function tags(): Generator
    {
        while (($open = strpos($this->html, '<', $this->at)) !== false) {
            $this->at = $open + 1;
            if (preg_match('~\G(/?)([a-z][^\s/>]*+)~i', $this->html, $match, 0, $this->at) !== 1) {
                $this->skipMarkup();

                continue;
            }
            $this->at += strlen($match[0]);
            $element = strtolower($match[2]);
            $attributes = $this->attributes($element);
            if ($match[1] === '/') {
                continue;
            }
            foreach ($attributes as $attribute) {
                yield $attribute;
            }
            if (in_array($element, self::TEXT_ELEMENTS, true)) {
                $this->skipTo(preg_match('~</' . $element . '(?=[\s/>])~i', $this->html, $end, PREG_OFFSET_CAPTURE, $this->at) === 1 ? $end[0][1] : false);
            }
        }
    }

    /**
     * Skips a comment or a declaration; any other `<` is text.
     */
    private function skipMarkup(): void
    {
        if (preg_match('~\G!--(?:-?>)?~', $this->html, $match, 0, $this->at) === 1) {
            $this->at += strlen($match[0]);
            if (!str_ends_with($match[0], '>')) {
                // The dashes of the opening may be those of the end.
                $this->skipTo(preg_match('~--!?>~', $this->html, $end, PREG_OFFSET_CAPTURE, $this->at) === 1 ? $end[0][1] + strlen($end[0][0]) : false);
            }
        } elseif (preg_match('~\G[!?/]~', $this->html, $match, 0, $this->at) === 1) {
            $this->skipTo(strpos($this->html, '>', $this->at));
        }
    }

    /**
     * The attributes up to the end of the tag, the first of each name; none for a tag that does not end.
     *
     * @return array<string, array{element: string, name: string, value: string, offset: int}>
     */
    private function attributes(string $element): array
    {
        $attributes = [];
        while (true) {
            $this->at += strspn($this->html, self::BLANKS . '/', $this->at);
            if (!isset($this->html[$this->at])) {
                return [];
            }
            if ($this->html[$this->at] === '>') {
                $this->at++;

                return $attributes;
            }
            // An equals sign in front belongs to the name.
            $length = 1 + strcspn($this->html, self::BLANKS . '/>=', $this->at + 1);
            $name = strtolower(substr($this->html, $this->at, $length));
            $this->at += $length;
            [$offset, $value] = $this->value();
            $attributes[$name] ??= ['element' => $element, 'name' => $name, 'value' => $value, 'offset' => $offset];
        }
    }

    /**
     * @return array{int, string}
     */
    private function value(): array
    {
        $equals = $this->at + strspn($this->html, self::BLANKS, $this->at);
        if (($this->html[$equals] ?? '') !== '=') {
            return [$this->at, ''];
        }
        $start = $equals + 1 + strspn($this->html, self::BLANKS, $equals + 1);
        $quote = $this->html[$start] ?? '';
        if ($quote !== '"' && $quote !== "'") {
            $length = strcspn($this->html, self::BLANKS . '>', $start);
            $this->at = $start + $length;

            return [$start, substr($this->html, $start, $length)];
        }
        $start++;
        $end = strpos($this->html, $quote, $start);
        $this->skipTo($end === false ? false : $end + 1);

        return [$start, substr($this->html, $start, ($end === false ? $this->at : $end) - $start)];
    }

    /**
     * What is not closed runs to the end of the text.
     */
    private function skipTo(int|false $offset): void
    {
        $this->at = $offset === false ? strlen($this->html) : $offset;
    }
}
