<?php

namespace Typefoundry\Letterpress\Blade\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Typefoundry\Letterpress\Blade\ComponentPreCompiler;
use Typefoundry\Letterpress\Blade\TemplateSyntaxException;

final class ComponentPreCompilerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function left(): iterable
    {
        yield 'HTML' => ['<table><TR><TD>a</TD></TR></table><x-alert type="a" />'];
        yield 'echo' => ["{{ \$a ? '<Button>' : '' }} {!! '<Button>' !!}"];
        yield 'escaped echo' => ['@{{ Name }} @{!! x !!}'];
        yield 'verbatim' => ['@verbatim <Button> {{ x }} [[ y ]] @endverbatim'];
        yield 'PHP' => ["<?php \$a = '<Button>'; ?> @php \$b = [[1], [2]]; @endphp"];
        yield 'arguments of a directive' => ["@foreach ([[1, '<Button>)'], [2, 'b']] as [\$a, \$b]) x @endforeach"];
        yield 'CSS' => ['<style>@media (max-width: 600px) { .a { color: red } } @font-face { }</style>'];
        yield 'address' => ['ann@example.com (work)'];
        yield 'brackets' => ['[link] [ [a] ] a < b'];
    }

    #[DataProvider('left')]
    public function testWhatIsNotATagIsLeft(string $template): void
    {
        self::assertSame($template, (new ComponentPreCompiler())->compile($template));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'not closed' => ['<Section>', '<Section> is not closed, line 1'];
        yield 'another tag closed' => ["<Section>\n<Text>a</Section>", '</Section> is found where </Text> is expected, line 2'];
        yield 'nothing to close' => ['a</Text>', '</Text> closes nothing, line 1'];
        yield 'tag not closed' => ['<Button href="a"', 'The tag <Button is not closed, line 1'];
        yield 'no quotes' => ['<Img width=20 />', 'The value of "width" must be in quotes: width="text", or :width="$value" for an expression, line 1'];
        yield 'no expression' => ['<Img :width />', ':width requires a PHP expression: :width="$value", line 1'];
        yield 'directive in a tag' => ["<Img\n@if(\$a) width=\"2\" @endif />", '@if inside the tag <Img>'];
        yield 'two classes' => ['<Text class="a" @class(["b"])>x</Text>', '<Text> has two classes'];
        yield 'slot of Blade' => ['<Card><x-slot:footer>a</x-slot></Card>', 'A slot of <Card> is <Slot name="footer">'];
        yield 'slot outside' => ['<Slot name="a">b</Slot>', '<Slot> must be right inside a component'];
        yield 'slot without a name' => ['<Card><Slot>b</Slot></Card>', '<Slot> takes a name'];
        yield 'slot in a condition' => ['<Card>@if($a)<Slot name="b">c</Slot>@endif</Card>', '<Slot name="b"> is inside a @if: put the @if inside the slot'];
        yield 'half of a component in a condition' => ['@if($a)<Section>@endif a</Section>', '<Section> is opened and closed in different directives'];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $template, string $message): void
    {
        $this->expectException(TemplateSyntaxException::class);
        $this->expectExceptionMessage($message);
        (new ComponentPreCompiler())->compile($template);
    }

    public function testTheColumnsOfARowAreCounted(): void
    {
        $compiler = new ComponentPreCompiler();

        self::assertStringContainsString("'columns' => 2, 'widths' => ['class:a', 'class:']", $compiler->compile('<Row><Column class="a">1</Column> {{-- c --}} <Column>@if($x) 2 @endif</Column></Row>'));
        foreach (['@foreach($a as $b)<Column>1</Column>@endforeach', '<Column :class="$c">1</Column>', '<Column {{ $attributes }}>1</Column>', '<Column>1</Column>{{ $slot }}'] as $dynamic) {
            self::assertStringNotContainsString("'columns'", $compiler->compile('<Row>'.$dynamic.'</Row>'), $dynamic);
        }
    }

    public function testTheLinesStay(): void
    {
        $template = "a\n<Section\n    class=\"b\"\n>\n    {{-- c\n    d --}}\n    <Text>e</Text>\n</Section>\nf";

        self::assertSame(substr_count($template, "\n"), substr_count((new ComponentPreCompiler())->compile($template), "\n"));
    }
}
