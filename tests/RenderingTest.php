<?php

namespace Typefoundry\Letterpress\Blade\Tests;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Typefoundry\Letterpress\Blade\TemplateSyntaxException;
use Typefoundry\Letterpress\Blade\Tests\Fixtures\OrderEmail;
use Typefoundry\Letterpress\Blade\Tests\Fixtures\Price;
use Typefoundry\Letterpress\Rendering\TagTrace;
use Typefoundry\Letterpress\TemplateSyntax;
use Typefoundry\Letterpress\Theme\Theme;

final class RenderingTest extends TestCase
{
    use BuildsEmails;

    public function testAnEmailOfAClass(): void
    {
        $email = self::builder()->addComponent(Price::class)->build()->renderHtmlAndText(new OrderEmail('Ann & Co', [['Case', 1500], ['Cable', 250]]));

        self::assertSame([], self::warnings($email));
        self::assertStringContainsString('<title>Order of Ann &amp; Co</title>', $email->html);
        self::assertStringContainsString('Thank you, Ann &amp; Co!', $email->html);
        self::assertMatchesRegularExpression('#<span class="price"[^>]*>15\.00 €</span>#', $email->html);
        // The class of <Style href>, inlined
        self::assertStringContainsString('letter-spacing: 1px', $email->html);
        // The slots of the layout and of the card
        self::assertStringContainsString('10 Main St, Berlin', $email->html);
        self::assertStringContainsString('Delivery on Friday', $email->html);
        self::assertStringContainsString('Case', $email->text);
        self::assertStringContainsString('https://example.com/orders', $email->text);
        self::assertStringNotContainsString('letterpress', $email->html);
    }

    public function testTheDataIsEscapedAndIsNoSubstitution(): void
    {
        $data = ['name' => '<b>{{Admin}}</b>', 'url' => 'https://example.com/?a=1&b="2"'];
        $email = self::email('<Text title="{{ $name }}">{{ $name }} [[Name]] @{{City}}</Text><Button href="{{ $url }}&c=[[Code]]">Go</Button>', $data, TemplateSyntax::SIMPLE);

        self::assertStringContainsString('{{Name}} {{City}}', $email->html);
        self::assertStringContainsString('c={{Code}}', $email->html);
        self::assertStringNotContainsString('{{Admin}}', $email->html);
        self::assertStringNotContainsString('<b>', $email->html);
        self::assertStringContainsString('&#123;&#123;Admin', $email->html);
        self::assertStringNotContainsString('b="2"', $email->html);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function values(): iterable
    {
        yield 'string' => ['a < b', 'a &lt; b'];
        yield 'stringable' => [Str::of('a < b'), 'a &lt; b'];
        yield 'HTML' => [new HtmlString('<i>a</i>'), '<i>a</i>'];
        yield 'enum' => [TemplateSyntax::SIMPLE, 'simple'];
        yield 'number' => [12.5, '12.5'];
        yield 'null' => [null, '[]'];
    }

    #[DataProvider('values')]
    public function testEcho(mixed $value, string $expected): void
    {
        self::assertStringContainsString($expected, self::email('<Text>[{{ $value }}]</Text>', ['value' => $value])->html);
    }

    public function testAStringableOfAPropIsEscaped(): void
    {
        $html = self::email('<Img src="https://example.com/a.png" :alt="$alt" :title="$alt" />', ['alt' => Str::of('"><script>')])->html;

        self::assertStringNotContainsString('<script>', $html);
    }

    public function testVariablesAroundATag(): void
    {
        $html = self::email(<<<'BLADE'
            @php $total = 0; @endphp
            @foreach ($items as $item)
                @php $total += $item; @endphp
                <Section><Text>{{ $loop->iteration }}/{{ $loop->count }}: {{ $item }}, {{ $total }}</Text></Section>
            @endforeach
            <Text>Total {{ $total }}</Text>
            BLADE, ['items' => [5, 7]])->html;

        self::assertStringContainsString('1/2: 5, 5', $html);
        self::assertStringContainsString('2/2: 7, 12', $html);
        self::assertStringContainsString('Total 12', $html);
    }

    public function testTheColumnsOfALoopShareTheRow(): void
    {
        $written = self::email('<Row><Column><Text>1</Text></Column><Column><Text>2</Text></Column><Column><Text>3</Text></Column></Row>');
        $loop = self::email('<Row>@foreach ([1, 2, 3] as $i)<Column><Text>{{ $i }}</Text></Column>@endforeach</Row>');

        self::assertSame($written->html, $loop->html);
    }

    public function testTheWordsAroundATagAreNotJoined(): void
    {
        self::assertStringContainsString('See the site now, John', self::squeeze(self::email("<Text>See\n<Anchor href=\"https://example.com\">the site</Anchor>\nnow,\n{{ 'John' }}\n</Text>")->html));
        self::assertStringContainsString('Hi {{Name}} there', self::squeeze(self::email("<Text>Hi\n[[Name]]\nthere</Text>", [], TemplateSyntax::SIMPLE)->html));
    }

    public function testPropsOfAComponentOfATemplate(): void
    {
        $badge = static fn (string $attributes): string => self::email('<Text><Badge '.$attributes.' /></Text>')->html;

        self::assertStringContainsString('<span class="badge badge-neutral">New</span>', $badge('label="New"'));
        self::assertStringContainsString('<span class="badge badge-ok big" id="b">New</span>', $badge('label="New" tone="ok" class="big" id="b"'));
        self::assertStringContainsString('<span class="badge badge-neutral">NEW</span>', $badge('label="New" :upper-case="true"'));
        self::assertStringContainsString('<span class="badge badge-neutral">New</span>', $badge('label="New" upper-case="false"'));
        self::assertStringContainsString('<span class="badge badge-neutral a c">New</span>', $badge('label="New" @class(["a", "b" => false, "c"])'));

        $this->expectExceptionMessage('E-mail component <Badge> requires the "label" prop');
        $badge('tone="ok"');
    }

    public function testAttributesArePassedOn(): void
    {
        $html = self::email('<Action href="https://example.com/{{ $id }}" class="wide">Go</Action><Button {{ ...$props }}>Two</Button>', ['id' => 5, 'props' => ['href' => 'https://example.com/two']])->html;

        self::assertMatchesRegularExpression('#href="https://example\.com/5"#', $html);
        self::assertMatchesRegularExpression('#class="[^"]*action wide#', $html);
        self::assertMatchesRegularExpression('#href="https://example\.com/two"#', $html);
    }

    public function testTheContentOfAComponentTakesTheLayoutOfItsPlace(): void
    {
        // <Order:LineItem> is order/line-item.blade.php, its slot is in a column of a half of the row
        $html = self::email('<Order:LineItem><Img src="https://example.com/a.png" alt="" /></Order:LineItem>')->html;
        $written = self::email('<Row><Column><Img src="https://example.com/a.png" alt="" /></Column><Column><Text>Item</Text></Column></Row>')->html;

        self::assertSame($written, $html);
    }

    public function testTheTraceOfTheTagsIsForThePreviewOnly(): void
    {
        $source = '<Html><Body><Container>@foreach (["Ann", "Tim"] as $name)<Text>{{ $name }}</Text>@endforeach<Order:LineItem>a</Order:LineItem></Container></Body></Html>';
        $renderer = self::builder()->build();

        $traced = $renderer->getTagTrace()->during(static fn (): string => $renderer->renderString($source)->html);
        self::assertSame(2, preg_match_all('/<p data-lp-tag="'.TagTrace::id($source, (int) strpos($source, '<Text>')).'"[^>]*>(?:Ann|Tim)</', $traced));
        self::assertStringContainsString('data-lp-tag="'.TagTrace::id($source, (int) strpos($source, '<Order:LineItem>')).' ', $traced);
        $plain = $renderer->renderString($source)->html;
        self::assertSame($plain, preg_replace('/ data-lp-tag="[^"]*"/', '', $traced));
        self::assertStringNotContainsString('data-lp-tag', $plain);
    }

    public function testTheThemeAndTheTemplateEngineOfTheDocument(): void
    {
        $renderer = self::builder()->addTheme('promo', new Theme(colors: ['primary' => '#ea580c']))->build();
        $source = '<Html theme="promo" syntax="mailchimp"><Body><Container><Button href="https://example.com">{{ $letterpress->theme()->color("primary") }}</Button>'
            .'<Text><Substitution name="name" /> <Anchor :href="$letterpress->unsubscribeUrl()">Unsubscribe</Anchor></Text></Container></Body></Html>';

        foreach ([1, 2] as $time) {
            $email = $renderer->renderString($source);
            self::assertSame(TemplateSyntax::MAILCHIMP, $email->syntax);
            self::assertStringContainsString('#ea580c</a>', $email->html);
            self::assertStringContainsString('*|name|*', $email->html);
            self::assertStringContainsString('href="*|UNSUB|*"', $email->html);
            self::assertSame('promo', $email->profile?->theme);
        }
    }

    public function testMistakesOfTheData(): void
    {
        foreach ([
            '<Text>{{ $nobody }}</Text>' => 'Undefined variable $nobody',
            '<Text>{{ $item["x"] }}</Text>' => 'Undefined array key "x"',
            '<Text>{{ Name }}</Text>' => 'is [[ Name ]]',
            '<Text>{{ $item }}</Text>' => 'type "array" cannot be printed',
        ] as $body => $message) {
            $level = ob_get_level();
            try {
                self::email($body, ['item' => []]);
                self::fail($body);
            } catch (\Exception $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
            self::assertSame($level, ob_get_level());
        }
        self::assertStringContainsString('none', self::email('<Text>{{ $nobody ?? "none" }}</Text>')->html);
    }

    public function testAnUnknownComponent(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Buton');
        self::email('<Buton href="a">b</Buton>');
    }

    public function testAnUnknownPropIsAWarning(): void
    {
        self::assertStringContainsString('has no prop "colour"', implode("\n", self::warnings(self::email('<Button href="https://example.com" colour="red">a</Button>'))));
    }

    public function testALayoutIsAComponent(): void
    {
        $this->expectException(TemplateSyntaxException::class);
        $this->expectExceptionMessage('write the layout as a component');
        self::email("@extends('layout')");
    }

    public function testTheCacheKeepsTheBuiltEmail(): void
    {
        $renderer = self::builder()->setCache($pool = new ArrayAdapter())->build();
        $build = static fn (): string => $renderer->renderString('<Html syntax="simple"><Body><Container><Text>[[Name]]</Text></Container></Body></Html>')->html;

        $first = $build();
        self::assertNotEmpty($pool->getValues());
        self::assertSame($first, $build());
    }

    public function testTheCacheDirectoryIsRequired(): void
    {
        $this->expectExceptionMessage('setCacheDirectory() is required');
        \Typefoundry\Letterpress\Blade\EmailRendererBuilder::create()->build();
    }

    private static function squeeze(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }
}
