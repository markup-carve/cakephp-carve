<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use Cake\Command\Command;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOutput;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use MarkupCarve\CakeCarve\Command\ConvertCommand;
use MarkupCarve\CakeCarve\Command\FormatCommand;
use MarkupCarve\CakeCarve\Command\RenderCommand;
use MarkupCarve\CakeCarve\Test\Fixtures\CarveTestApplication;

class CarveCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configApplication(CarveTestApplication::class, [ROOT . '/config']);
        $this->root = sys_get_temp_dir() . '/cake-carve-commands-' . bin2hex(random_bytes(5));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function testRenderFormatLintAndImport(): void
    {
        $source = $this->root . '/input.crv';
        file_put_contents($source, "= Heading\n");
        $this->exec('carve render ' . $source);
        $this->assertExitCode(0);
        $this->assertOutputContains('<h1>Heading</h1>');

        $this->exec('carve format --check ' . $source);
        $this->assertExitCode(0);

        file_put_contents($source, "{#a}\nx\n\n{#a}\ny\n");
        $this->exec('carve lint ' . $source);
        $this->assertExitCode(1);
        $this->assertErrorContains('duplicate-id');

        file_put_contents($source, "# A\n\n== B\n");
        $this->exec('carve lint ' . $source);
        $this->assertExitCode(0);
        $this->exec('carve lint --rule heading-marker-mixed ' . $source);
        $this->assertExitCode(1);
        $this->assertErrorContains(':1:1: heading-marker-mixed');
        $this->exec('carve lint --rule heading-marker-mixed --rule heading-marker-mixed=off ' . $source);
        $this->assertExitCode(0);
        $this->exec('carve lint --rule not-a-rule ' . $this->root);
        $this->assertExitCode(1);
        $this->assertErrorContains('Invalid --rule not-a-rule');
        $this->exec('carve lint --rule heading-marker-mixed=maybe ' . $source);
        $this->assertExitCode(1);

        $html = $this->root . '/input.html';
        file_put_contents($html, '<p>Hi <em>there</em></p>');
        $this->exec('carve convert --from html ' . $html);
        $this->assertExitCode(0);
        $this->assertOutputContains('Hi /there/');

        $markdown = $this->root . '/input.md';
        file_put_contents($markdown, "| a | b |\n|---|--:|\n| 1 | 2 |\n\n~~gone~~\n");
        $this->exec('carve convert --from markdown ' . $markdown);
        $this->assertExitCode(0);
        $this->assertOutputContains("|= a |={>} b |\n| 1 | 2 |");
        $this->assertOutputContains('{-gone-}');
        $this->exec('carve convert --from gfm ' . $markdown);
        $this->assertExitCode(0);
        $this->assertOutputContains('|= a |={>} b |');

        $djot = $this->root . '/input.dj';
        file_put_contents($djot, '_hi_');
        $this->exec('carve convert --from djot ' . $djot);
        $this->assertExitCode(0);
        $this->assertOutputContains('/hi/');

        $this->exec('carve convert --from bbcode ' . $djot);
        $this->assertExitCode(1);
        $this->assertErrorContains('Unknown Carve import format: bbcode');
    }

    public function testMarkdownWriterAndImportLoss(): void
    {
        $source = $this->root . '/input.crv';
        file_put_contents($source, 'Hello');
        $this->exec('carve render --format markdown ' . $source);
        $this->assertExitCode(0);
        $this->assertOutputContains('Hello');

        $html = $this->root . '/loss.html';
        file_put_contents($html, '<script>x</script>');
        $this->exec('carve convert --from html --check-loss ' . $html);
        $this->assertExitCode(1);
        $this->assertErrorContains('dropped');
    }

    /**
     * The integration trait's output keeps the unstyled message, so this writes through CakePHP's own output.
     *
     * @param \Cake\Command\Command $command
     * @param array<string> $arguments
     */
    private function stdout(Command $command, array $arguments): string
    {
        $file = $this->root . '/stdout';
        $command->run($arguments, new ConsoleIo(new ConsoleOutput($file), new ConsoleOutput($this->root . '/stderr')));

        return (string)file_get_contents($file);
    }

    public function testDocumentsReachStdoutUnchanged(): void
    {
        $source = $this->root . '/input.crv';
        $document = "```xml\n<info>Hello</info>\n```\n";
        file_put_contents($source, $document);
        self::assertSame($document, $this->stdout(new FormatCommand(), [$source]));
        self::assertSame("<info>Hello</info>\n", $this->stdout(new RenderCommand(), ['--format', 'text', $source]));
        self::assertSame($document, $this->stdout(new RenderCommand(), ['--format', 'markdown', $source]));
        file_put_contents($source, 'a');
        self::assertSame("<p>a</p>\n", $this->stdout(new RenderCommand(), [$source]));
        $html = $this->root . '/input.html';
        file_put_contents($html, '<pre><code>&lt;info&gt;Hello&lt;/info&gt;</code></pre>');
        self::assertSame("```\n<info>Hello</info>\n```\n", $this->stdout(new ConvertCommand(), ['--from', 'html', $html]));
    }

    public function testRawOutputKeepsTheCallersMode(): void
    {
        $output = new ConsoleOutput($this->root . '/stdout');
        $output->setOutputAs(ConsoleOutput::PLAIN);
        $source = $this->root . '/input.crv';
        file_put_contents($source, 'a');
        (new RenderCommand())->run([$source], new ConsoleIo($output, $output));
        self::assertSame(ConsoleOutput::PLAIN, $output->getOutputAs());
    }

    public function testLintUsesTheConfiguredIncludeRootForFileIdentity(): void
    {
        file_put_contents($this->root . '/main.crv', "{{ part.crv }}\n");
        file_put_contents($this->root . '/part.crv', "**Hello**\n");
        Configure::write('Carve.includeRoot', $this->root);
        try {
            $this->exec('carve lint ' . $this->root);
            self::assertCount(1, $this->_err?->messages() ?? []);
        } finally {
            Configure::delete('Carve');
        }
    }

    public function testLintReadsARelativeIncludeRootFromTheWorkingDirectory(): void
    {
        file_put_contents($this->root . '/main.crv', "{{ part.crv }}\n");
        file_put_contents($this->root . '/part.crv', "**Hello**\n");
        $directory = (string)getcwd();
        chdir(dirname($this->root));
        try {
            $this->exec('carve lint --include-root ' . basename($this->root) . ' ' . $this->root . '/main.crv');
            $this->assertErrorContains('part.crv:1:1: markdown-strong-double-star');
        } finally {
            chdir($directory);
        }
    }

    public function testLintKeepsEqualFindingsOfDifferentFiles(): void
    {
        file_put_contents($this->root . '/main.crv', "{{ x }}\n");
        Configure::write('Carve.includeResolver', static fn (array $request): array => ['id' => 'other.crv', 'text' => "**Hello**\n"]);
        $other = $this->root . '/other.crv';
        file_put_contents($other, "**Hello**\n");
        try {
            $this->exec('carve lint --include-root ' . $this->root . ' ' . $this->root);
            self::assertCount(2, $this->_err?->messages() ?? []);
        } finally {
            Configure::delete('Carve');
        }
    }

    public function testConvertRejectsADirectory(): void
    {
        $this->exec('carve convert --from html ' . $this->root);
        $this->assertExitCode(1);
        $this->assertOutputEmpty();
        $this->assertErrorContains('Cannot read input file: ' . $this->root);
    }

    public function testLintReportsAnIncludedFileOnce(): void
    {
        file_put_contents($this->root . '/main.crv', "= Parent\n\n{{ part.crv }}\n");
        file_put_contents($this->root . '/part.crv', "**Hello**\n\n**Hello**\n");
        $this->exec('carve lint --include-root ' . $this->root . ' ' . $this->root);
        $this->assertExitCode(1);
        $errors = $this->_err?->messages() ?? [];
        self::assertCount(2, $errors);
        self::assertStringContainsString('part.crv:1:1: markdown-strong-double-star', $errors[0]);
        self::assertStringContainsString('part.crv:3:1: markdown-strong-double-star', $errors[1]);
    }
}
