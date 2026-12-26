<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Support\Cast;
use Unit\TestCase;

/**
 * Build::set(): a closure configures the nested element; every other value is stored as data,
 * even a string or array that names a function or method.
 */
final class BuildTest extends TestCase
{
    public static int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::$calls = 0;
    }

    /**
     * Counts its calls, so a test can tell whether set() ran it.
     */
    public static function countCall(mixed ...$args): void
    {
        self::$calls++;
    }

    public function test_a_closure_configures_the_nested_element(): void
    {
        $object = build(new \stdClass)
            ->set('settings', fn ($nested) => $nested->set('color', 'blue'))
            ->get();

        $this->assertSame('blue', $object->settings->color);
    }

    public function test_a_string_naming_a_function_is_stored_as_text(): void
    {
        $object = build(new \stdClass)
            ->set('title', 'date')
            ->set('label', self::class.'::countCall')
            ->get();

        $this->assertSame('date', $object->title);
        $this->assertSame(self::class.'::countCall', $object->label);
        $this->assertSame(0, self::$calls);
    }

    public function test_an_array_naming_a_method_is_stored_as_an_array(): void
    {
        $object = build(new \stdClass)->set('pair', [self::class, 'countCall'])->get();

        $this->assertSame([self::class, 'countCall'], $object->pair);
        $this->assertSame(0, self::$calls);
    }

    public function test_an_invokable_object_is_stored_as_an_object(): void
    {
        $invokable = new class
        {
            public function __invoke(mixed ...$args): void
            {
                BuildTest::$calls++;
            }
        };

        $object = build(new \stdClass)->set('handler', $invokable)->get();

        $this->assertSame($invokable, $object->handler);
        $this->assertSame(0, self::$calls);
    }

    public function test_cast_keeps_text_that_names_a_function(): void
    {
        $source = ['untyped' => self::class.'::countCall', 'typed' => 'date'];

        $model = (new Cast($source))->castTo(BuildTestModel::class);

        $this->assertSame(self::class.'::countCall', $model->untyped);
        $this->assertSame('date', $model->typed);
        $this->assertSame(0, self::$calls);
    }
}

/**
 * A model like the ones the API casts to: one untyped property, one typed with a default.
 */
class BuildTestModel
{
    public $untyped = null;

    public string $typed = '';
}
