<?php

namespace Typefoundry\Letterpress\Blade\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Typefoundry\Letterpress\Blade\EmailRendererBuilder;

/**
 * The same tags give the same e-mail in Blade and in Twig: Fixtures/twig has the e-mails letterpress-twig made of them.
 */
final class ParityTest extends TestCase
{
    use BuildsEmails;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBodies(): iterable
    {
        yield 'text and button' => ['<Heading>Hi</Heading><Text class="note">A <strong>b</strong> <Anchor href="https://example.com">c</Anchor></Text><Button href="https://example.com" bulletproof>Go</Button>'];
        yield 'rows' => ["<Row class=\"gap-4\">\n    <Column class=\"w-1/3\"><Text>1</Text></Column>\n    <Column><Text>2</Text></Column>\n</Row>\n<Row nostack><Column width=\"64\"><Img src=\"https://example.com/a.png\" alt=\"\" width=\"64\" /></Column><Column><Text>3</Text></Column></Row>"];
        yield 'box with a gap' => ["<Section class=\"card\">\n    <Text>1</Text>\n    <Text>2</Text>\n    <Hr />\n</Section>"];
        yield 'background' => ['<Background image="https://example.com/a.png" class="card"><Heading h2>Sale</Heading></Background>'];
        yield 'clients' => ["<NotMso>\n    <Img src=\"https://example.com/a.gif\" alt=\"\" width=\"100\" />\n</NotMso>\n<Mso>\n    <Section class=\"card\"><Text>Outlook</Text></Section>\n</Mso>\n<DarkOnly><Text>dark</Text></DarkOnly><MobileOnly><Text>phone</Text></MobileOnly>"];
        yield 'code' => ["<Code language=\"php\" block>\n    if (\$a) {\n        run();\n    }\n</Code>"];
        yield 'substitution' => ['<Text><Substitution name="Name" default="customer" /></Text>'];
    }

    #[DataProvider('provideBodies')]
    public function testTheHtmlOfTwig(string $body): void
    {
        $source = '<Html syntax="simple"><Head title="T"><Style>.card { padding: 24px; background-color: #f4f4f5; gap: 16px; } .note { color: #52525b; }</Style></Head><Body><Container class="card">'.$body.'</Container></Body></Html>';
        $twig = json_decode((string) file_get_contents(__DIR__.'/Fixtures/twig/'.str_replace(' ', '-', (string) $this->dataName()).'.json'), true, flags: \JSON_THROW_ON_ERROR);
        $blade = self::builder()->enableTailwind()->build()->renderString($source);

        self::assertSame($twig['html'], $blade->html);
        self::assertSame($twig['text'], $blade->text);
        self::assertSame($twig['warnings'], array_map('strval', $blade->warnings));
    }

    public function testTheLogHasTheWarningsOfTheSentEmailOnly(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('error' === $level) {
                    $this->errors[] = (string) $message;
                }
            }
        };
        // First built with no template engine, where $url is a relative URL
        EmailRendererBuilder::create()->setCacheDirectory(sys_get_temp_dir().'/letterpress-blade-tests')->setLogger($logger)->build()
            ->renderString('<Html syntax="velocity"><Head title="T" /><Body><Text><a href="$url">a</a></Text></Body></Html>');

        self::assertSame([], $logger->errors);
    }
}
