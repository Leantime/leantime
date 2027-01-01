<?php

namespace Unit\app\Views\Components;

use Codeception\Test\Unit;

/**
 * Keeps core templates on the component layer: no new hand-written button, input, select … where a
 * component exists (see "Raw markup guard" in COMPONENTS.md).
 *
 * The baseline holds what each template still had when the guard was added. Counts may only go down;
 * a template that isn't listed may have none. Markup that has to stay raw says why, right before the tag:
 *
 *     {{-- raw-html: FullCalendar looks for this button --}}
 *     <button class="fc-next-button">
 */
class RawMarkupTest extends Unit
{
    private const BASELINE = __DIR__.'/fixtures/raw-markup-baseline.json';

    /** Raw element => the component that replaces it. */
    private const ELEMENT_COMPONENTS = [
        'button' => 'forms.button',
        'select' => 'forms.select',
        'textarea' => 'forms.textarea',
        'label' => 'forms.field',
    ];

    /** Input type => the component that replaces it. Any other type is a text field. */
    private const INPUT_COMPONENTS = [
        'submit' => 'forms.button',
        'button' => 'forms.button',
        'reset' => 'forms.button',
        'checkbox' => 'forms.checkbox',
        'radio' => 'forms.radio',
    ];

    /** Input types no component covers yet, or that render nothing. */
    private const INPUT_TYPES_WITHOUT_COMPONENT = ['hidden', 'file', 'color', 'range', 'image'];

    /** Class on any element => the component that replaces it. */
    private const CLASS_COMPONENTS = [
        'dropdown-menu' => 'actions.dropdown',
        'maincontentinner' => 'layout.content-box',
        'pageheader' => 'layout.page-header',
        'widgettitle' => 'elements.section-header',
        'progress' => 'feedback.progress',
    ];

    public function test_templates_have_no_new_raw_markup(): void
    {
        $baseline = json_decode((string) file_get_contents(self::BASELINE), true, 512, JSON_THROW_ON_ERROR);
        $templates = self::templates();

        // Without this a broken path would find no templates and pass.
        $this->assertContains('app/Domain/Tickets/Templates/showAll.blade.php', $templates);

        $violations = [];

        foreach ($templates as $template) {
            $found = self::rawMarkup((string) file_get_contents(self::root().'/'.$template));

            foreach ($found as $component => $count) {
                $allowed = $baseline[$template][$component] ?? 0;

                if ($count > $allowed) {
                    $violations[] = "$template: use <x-global::$component> ($count raw, $allowed allowed)";
                }
            }
        }

        $this->assertSame([], $violations, "New raw markup (see \"Raw markup guard\" in COMPONENTS.md):\n".implode("\n", $violations));
    }

    public function test_it_counts_raw_controls_only(): void
    {
        $this->assertSame(
            ['forms.button' => 3, 'forms.checkbox' => 1, 'forms.field' => 1, 'forms.text-input' => 2, 'layout.content-box' => 1],
            self::rawMarkup(<<<'BLADE'
                <div class="maincontentinner wide">
                    <button type="button">A</button> <a class="btn btn-default" href="#">B</a> <a class="btn-group" href="#">no</a>
                    <input type="submit" value="C" /> <input name="d" />
                    <input @if ($row->done) checked @endif type="checkbox" /> <label for="e">E</label>
                    <input title="{{ __("label.due") }}" type="date" id="e" />
                </div>
                BLADE)
        );

        $this->assertSame([], self::rawMarkup(<<<'BLADE'
            <x-global::forms.button class="btn">A</x-global::forms.button>
            <x-global::elements.card class="progress">B</x-global::elements.card>
            <input type="hidden" name="c" /> <input type="file" name="d" />
            <textarea class="tiptapSimple" name="e"></textarea>
            {{-- <button>commented out</button> --}} <!-- <button>commented out</button> -->
            <script>jQuery(box).html('<button>built in JS</button>');</script>
            {{-- raw-html: FullCalendar looks for this button --}}
            <button class="fc-next-button" @disabled($a > $b)>F</button>
            BLADE));

        $this->assertSame(['forms.button' => 1], self::rawMarkup('{{-- raw-html: --}}<button>no reason given</button>'));
    }

    /**
     * @dataProvider trickyMarkup
     *
     * @param  array<string, int>  $expected
     */
    public function test_it_reads_blade_conditions_and_attributes(string $markup, array $expected): void
    {
        $this->assertSame($expected, self::rawMarkup($markup));
    }

    /** @return array<string, array{0: string, 1: array<string, int>}> */
    public static function trickyMarkup(): array
    {
        return [
            'nested call in a condition' => ['<a @if(count($items) > 0) data-ready @endif class="btn">', ['forms.button' => 1]],
            'array key in a condition' => ['<input @disabled($row[\'count\'] > 0) type="checkbox">', ['forms.checkbox' => 1]],
            'bracket in a quoted argument' => ['<input @disabled($a === "it\'s :)" && $b > 0) type="radio">', ['forms.radio' => 1]],
            'exemption that is not right before a control' => [
                '{{-- raw-html: a reason --}}<x-global::forms.button /><button>A</button>{{-- note --}}<select></select>',
                ['forms.button' => 1, 'forms.select' => 1],
            ],
            'class directive' => ['<div @class([\'maincontentinner\', \'wide\' => count($items) > 0])></div>', ['layout.content-box' => 1]],
            'conditional name in a class directive' => ['<a class="link" @class(["btn btn-primary" => $isMain])>A</a>', ['forms.button' => 1]],
            'array key in a class condition' => ['<div @class([\'active\' => $row[\'progress\'] > 0])></div>', []],
            'call in a class condition' => ['<a @class([\'link\' => in_array($kind, [\'btn\'])])>A</a>', []],
            'name in the last class condition' => ['<a @class([\'link\' => str_contains($kind, \'btn\')])>A</a>', []],
            'class name after a condition' => ['<a @class([\'link\' => in_array($kind, [1, 2]), \'btn\'])>A</a>', ['forms.button' => 1]],
            'unquoted class' => ['<a class=btn>A</a>', ['forms.button' => 1]],
            'unquoted type' => ['<input type=hidden name=a>', []],
            'attribute text inside a value' => ['<a title=\'Use class="btn" in an example\'>A</a>', []],
        ];
    }

    /**
     * Every template in core, relative to the project root. Leaves out the global components, which
     * are where this markup belongs, and the plugins, which live in their own repository.
     *
     * @return array<int, string>
     */
    public static function templates(): array
    {
        $templates = [];

        foreach (['app/Domain', 'app/Views'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'/'.$folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen(self::root()) + 1));

                if (str_ends_with($path, '.php')
                    && str_contains($path, '/Templates/')
                    && ! str_starts_with($path, 'app/Views/Templates/components/')) {
                    $templates[] = $path;
                }
            }
        }

        sort($templates);

        return $templates;
    }

    /**
     * Counts the raw markup in a template by the component that should replace it.
     *
     * @return array<string, int>
     */
    public static function rawMarkup(string $source): array
    {
        // An exempted tag is found by this mark, once every other comment is gone.
        $exempt = "\x01";
        $tag = '<([a-z][a-z0-9]*)(?=[\s\/>])(?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>';

        $source = preg_replace([
            '/\{\{--\s*raw-html:\s*(?!--\}\})\S(?:(?!--\}\}).)*+--\}\}/is',
            '/\{\{--.*?--\}\}|<!--.*?-->|<script\b.*?<\/script>|<style\b.*?<\/style>/is',
            '/\{\{.*?\}\}|\{!!.*?!!\}|<\?=.*?\?>/s',
        ], [$exempt, '', ''], $source) ?? throw new \RuntimeException(preg_last_error_msg());

        $source = preg_replace('/'.$exempt.'\s*'.$tag.'/is', '', self::withoutDirectives($source))
            ?? throw new \RuntimeException(preg_last_error_msg());

        if (preg_match_all('/'.$tag.'/is', $source, $matches, PREG_SET_ORDER) === false) {
            throw new \RuntimeException(preg_last_error_msg());
        }

        $counts = [];

        foreach ($matches as [$html, $element]) {
            foreach (self::componentsFor(strtolower($element), $html) as $component) {
                $counts[$component] = ($counts[$component] ?? 0) + 1;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * Drops the arguments of Blade directives, which may hold ">" and quotes: @if (count($a) > 0).
     * The class names in @class([...]) become a plain class attribute.
     */
    private static function withoutDirectives(string $source): string
    {
        $string = '"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'';
        $nestedBrackets = '/([\[(](?:'.$string.'|[^\[\]()"\']|(?1))*+[\])])/s';

        return preg_replace_callback(
            '/@(\w+)\s*(\((?:'.$string.'|[^()"\']|(?2))*+\))/s',
            function (array $directive) use ($string, $nestedBrackets): string {
                if ($directive[1] !== 'class') {
                    return ' ';
                }

                // A name starts an entry of the outer array: 'name' or 'name' => condition. Without
                // nested brackets every comma left separates two entries.
                $entries = preg_replace(['/^\(\s*\[|\]\s*\)$/', $nestedBrackets], '', $directive[2]);
                preg_match_all('/(?:^|,)\s*('.$string.')/s', (string) $entries, $names);

                return ' class="'.implode(' ', array_map(fn (string $name): string => substr($name, 1, -1), $names[1])).'" ';
            },
            $source
        ) ?? throw new \RuntimeException(preg_last_error_msg());
    }

    /**
     * @return array<int, string>
     */
    private static function componentsFor(string $element, string $html): array
    {
        $attributes = self::attributes($html);
        $classes = preg_split('/\s+/', implode(' ', $attributes['class'] ?? [])) ?: [];
        $components = array_values(array_intersect_key(self::CLASS_COMPONENTS, array_flip($classes)));

        if ($element === 'a' && in_array('btn', $classes, true)) {
            $components[] = 'forms.button';
        }

        if ($element === 'img' && str_contains($html, 'profileImage')) {
            $components[] = 'elements.avatar';
        }

        if ($element === 'input') {
            $type = strtolower($attributes['type'][0] ?? '');

            if (! in_array($type, self::INPUT_TYPES_WITHOUT_COMPONENT, true)) {
                $components[] = self::INPUT_COMPONENTS[$type] ?? 'forms.text-input';
            }
        }

        // Rich-text editors are textareas too; they have no component yet.
        $isEditor = $element === 'textarea' && preg_match('/tiptap|wiki-editor/', $html) === 1;

        if (isset(self::ELEMENT_COMPONENTS[$element]) && ! $isEditor) {
            $components[] = self::ELEMENT_COMPONENTS[$element];
        }

        return $components;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }

    /**
     * The attributes of a tag that have a value: "…", '…' or unquoted.
     *
     * @return array<string, array<int, string>>
     */
    private static function attributes(string $html): array
    {
        $attributes = [];

        preg_match_all('/([^\s=<>"\'\/]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+)/s', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $name, $value]) {
            $attributes[strtolower($name)][] = trim($value, '"\'');
        }

        return $attributes;
    }
}
