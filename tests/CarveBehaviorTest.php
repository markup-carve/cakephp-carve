<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use ArrayObject;
use Cake\Event\Event;
use Cake\ORM\Entity;
use Cake\ORM\Table;
use MarkupCarve\CakeCarve\Model\Behavior\CarveBehavior;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CarveBehaviorTest extends TestCase
{
    #[DataProvider('sources')]
    public function testGeneratedFieldsFollowTheStoredSource(mixed $source, ?string $html, ?string $text): void
    {
        $table = new Table(['alias' => 'Posts', 'table' => 'posts']);
        $behavior = new CarveBehavior($table, ['fields' => ['body' => ['target' => 'body_html', 'text' => 'body_text']]]);
        $entity = new Entity(['body' => $source, 'body_html' => 'Old', 'body_text' => 'Old']);
        $behavior->beforeSave(new Event('Model.beforeSave', $table), $entity, new ArrayObject());
        self::assertSame([$html, $text], [$entity->get('body_html'), $entity->get('body_text')]);
    }

    /**
     * @return array<string, array{mixed, string|null, string|null}>
     */
    public static function sources(): array
    {
        return [
            'text' => ['*a*', '<p><strong>a</strong></p>', "a\n"],
            'integer' => [123, '<p>123</p>', "123\n"],
            'zero' => [0, '<p>0</p>', "0\n"],
            'true' => [true, '<p>1</p>', "1\n"],
            'false' => [false, '', ''],
            'null' => [null, null, null],
        ];
    }
}
