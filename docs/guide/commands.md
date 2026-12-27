# Commands in Carve 0.2

```sh
bin/cake carve render article.crv --output article.html
bin/cake carve format --check article.crv
bin/cake carve format --write article.crv
bin/cake carve lint article.crv
bin/cake carve lint --rule heading-marker-mixed --rule plus-attach=off article.crv
bin/cake carve convert --from html article.html --output article.crv --check-loss
```

`render` writes HTML by default. `--format text`, `markdown`, and `ansi` remain accepted and use the 0.2 writer registry. Until a writer is registered, the command reports that the writer is not available yet. `format` writes canonical 0.2 source and accepts `--align-tables`. `lint` reports the 0.2 rule code and source position. `--rule <id>` turns a lint rule on and `--rule <id>=off` turns it off; repeat it for more rules. It merges with the `rules` config. `convert` imports HTML, Markdown (`--from markdown` or `gfm`) and Djot through Carve. `--from markdown` reads GitHub Flavored Markdown, as the 0.1 command did, so tables, task lists and strikethrough convert; BBCode import is unavailable. Documents go to stdout unchanged, with a final newline if they lack one. `lint` reports a finding once when a file is both listed and included. `--check-loss` refuses an import with an import-loss diagnostic before writing the output file.
