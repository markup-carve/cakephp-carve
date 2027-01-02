/** Words and characters as a reader counts them. */
export function countText(text) {
  const words = typeof Intl.Segmenter === 'function'
    ? [...new Intl.Segmenter(undefined, { granularity: 'word' }).segment(text)].filter(part => part.isWordLike).length
    : text.split(/\s+/).filter(Boolean).length;
  return { words, characters: [...text.replace(/\n+/g, '')].length };
}
