<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Contracts\View\View;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Factory;
use Psr\Log\LoggerInterface;
use Typefoundry\Letterpress\Cache\RenderCacheInterface;
use Typefoundry\Letterpress\Component\BuiltinComponents;
use Typefoundry\Letterpress\Component\ComponentRegistry;
use Typefoundry\Letterpress\Component\UnknownComponentException;
use Typefoundry\Letterpress\Components\Main\Html;
use Typefoundry\Letterpress\Css\Stylesheets;
use Typefoundry\Letterpress\Email\EmailMetadata;
use Typefoundry\Letterpress\Email\TemplateEmail;
use Typefoundry\Letterpress\Inspection\Lint\EmailWarning;
use Typefoundry\Letterpress\Inspection\Profile\ComponentProfile;
use Typefoundry\Letterpress\Inspection\Profile\RenderProfile;
use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\Rendering\EmailProcessor;
use Typefoundry\Letterpress\Rendering\TagTrace;
use Typefoundry\Letterpress\TemplateSyntax;
use Typefoundry\Letterpress\Theme\Themes;
use Typefoundry\Letterpress\Utm\UtmTagger;

/**
 * Builds the HTML and the text version of an e-mail from a Blade template of <…> components. The template is rendered
 * by a Blade of its own (EmailBladeCompiler, EmailRuntime), the rest is made by EmailProcessor of letterpress, the
 * same for every template engine: the CSS inlined, the text version, minified, checked.
 *
 * Made by EmailRendererBuilder; in Laravel it is a service.
 */
final class EmailRenderer
{
    /** What error_reporting() keeps under the @ operator */
    private const SUPPRESSED = \E_ERROR | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR | \E_RECOVERABLE_ERROR | \E_PARSE;

    /** @var array<string, array{string, TemplateSyntax}> the theme and the template engine of <Html> by template: the next e-mail of it starts in them */
    private array $declared = [];

    /**
     * @param string $compiledPath of the compiled templates
     *
     * @internal use EmailRendererBuilder
     */
    public function __construct(
        private readonly Factory $views,
        private readonly EmailRuntime $runtime,
        private readonly ComponentRegistry $registry,
        private readonly Themes $themes,
        private readonly Stylesheets $stylesheets,
        private readonly EmailProcessor $processor,
        private readonly UtmTagger $utm,
        private readonly string $compiledPath,
        private readonly ?RenderCacheInterface $cache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Shows which tag has made which element, for the preview.
     */
    public function getTagTrace(): TagTrace
    {
        return $this->runtime->tagTrace();
    }

    public function getThemes(): Themes
    {
        return $this->themes;
    }

    /**
     * The HTML of an e-mail:
     *
     *     $renderer->render(new OrderEmail($order));                 // a class with #[AsEmail(template: 'emails.order')]
     *     $renderer->render('emails.order', ['order' => $order]);    // a view and its data
     *
     * The public properties of the object are the variables of the template, the object itself is $email.
     *
     * @param array<string, mixed> $data   for an object, added to its properties
     * @param TemplateSyntax|null  $syntax the template engine of the mail service: over the one of <Html syntax="...">
     * @param string|null          $theme  over the one of <Html theme="...">
     */
    public function render(object|string $email, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null): string
    {
        return $this->build($email, $data, $syntax, $theme, false)->html;
    }

    /**
     * The text version. Arguments of render().
     *
     * @param array<string, mixed> $data
     */
    public function renderText(object|string $email, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null): string
    {
        return $this->build($email, $data, $syntax, $theme, true)->text;
    }

    /**
     * The HTML, the text version and the warnings, the template rendered once. Arguments of render().
     *
     * @param array<string, mixed> $data
     */
    public function renderHtmlAndText(object|string $email, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null): RenderedEmail
    {
        return $this->build($email, $data, $syntax, $theme, true);
    }

    /**
     * What the mail clients would show wrong. Arguments of render().
     *
     * @param array<string, mixed> $data
     *
     * @return list<EmailWarning>
     */
    public function validate(object|string $email, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null): array
    {
        return $this->build($email, $data, $syntax, $theme, false)->warnings;
    }

    /**
     * An e-mail from the source of a template: a test, a snippet.
     *
     * @param array<string, mixed> $data
     */
    public function renderString(string $source, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null): RenderedEmail
    {
        $file = $this->compiledPath.'/'.hash('xxh128', $source).BladeTemplates::SUFFIX;
        if (!is_file($file)) {
            // Whole or not at all for another process
            $temporary = $file.'.'.bin2hex(random_bytes(4));
            file_put_contents($temporary, $source);
            rename($temporary, $file);
        }

        return $this->renderFile($file, $data, $syntax, $theme);
    }

    /**
     * An e-mail of a file. Arguments of render().
     *
     * @param array<string, mixed> $data
     * @param string|null          $subject the <title>, when <Head> gives no other one
     */
    public function renderFile(string $file, array $data = [], ?TemplateSyntax $syntax = null, ?string $theme = null, ?string $subject = null): RenderedEmail
    {
        $email = null === $subject ? null : new class($subject) {
            public function __construct(private readonly string $subject)
            {
            }

            public function getSubject(): string
            {
                return $this->subject;
            }
        };

        return $this->buildAsDeclared($file, fn (): View => $this->views->file($file, $data), $email, $syntax, $theme, true, basename($file, BladeTemplates::SUFFIX));
    }

    /**
     * Compiles a template without rendering it: a mistake in a tag, in the PHP of {{ }} or in the name of a component is
     * thrown.
     *
     * @throws TemplateSyntaxException|UnknownComponentException|\ParseError
     */
    public function check(string $file): void
    {
        $engine = $this->views->getEngineResolver()->resolve('blade');
        if (!$engine instanceof CompilerEngine) {
            throw new \LogicException('The Blade of the e-mails has no compiler');
        }
        $compiler = $engine->getCompiler();
        $compiler->compile($file);
        $php = (string) file_get_contents($compiler->getCompiledPath($file));
        // Parsed, not run
        \PhpToken::tokenize($php, \TOKEN_PARSE);
        preg_match_all('/\$__letterpress->component\(\'([^\']+)\'/', $php, $names);
        foreach (array_unique($names[1]) as $name) {
            $this->registry->get($name);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function build(object|string $email, array $data, ?TemplateSyntax $syntax, ?string $theme, bool $withText): RenderedEmail
    {
        if (\is_string($email)) {
            $name = substr((string) strrchr('.'.str_replace('/', '.', $email), '.'), 1);

            return $this->buildAsDeclared($email, fn (): View => $this->views->make($email, $data), null, $syntax, $theme, $withText, $name);
        }
        $template = EmailMetadata::of($email)->template;
        $data = [...$email instanceof TemplateEmail ? $email->data : get_object_vars($email), 'email' => $email, ...$data];

        return $this->buildAsDeclared($template, fn (): View => $this->views->make($template, $data), $email, $syntax, $theme, $withText, $email::class);
    }

    /**
     * The theme and the template engine of <Html theme="..." syntax="..."> are known once the template is rendered: an
     * e-mail rendered in others is built again in its own, the next ones of the template start in them.
     *
     * @param \Closure(): View $view
     * @param string           $utmEmail the e-mail for {email} of the UTM parameters
     */
    private function buildAsDeclared(string $template, \Closure $view, ?object $email, ?TemplateSyntax $syntax, ?string $theme, bool $withText, string $utmEmail): RenderedEmail
    {
        $build = fn (string $theme, TemplateSyntax $syntax): array => $this->themes->with(
            $theme,
            fn (): array => $this->buildInTheme($template, $view, $email, $syntax, $theme, $withText, $utmEmail),
        );

        $start = [$theme ?? $this->declared[$template][0] ?? $this->themes->getDefaultName(), $syntax ?? $this->declared[$template][1] ?? TemplateSyntax::NONE];
        [$rendered, $html] = $build(...$start);
        $this->declared[$template] = [
            null !== $html && '' !== $html->theme ? $html->theme : $this->themes->getDefaultName(),
            null !== $html && '' !== $html->syntax ? self::syntaxOf($html->syntax) : TemplateSyntax::NONE,
        ];
        $own = [$theme ?? $this->declared[$template][0], $syntax ?? $this->declared[$template][1]];

        if ($own !== $start) {
            [$rendered] = $build(...$own);
        }
        // Of the e-mail that is sent only, not of the first build in another template engine
        foreach ($rendered->warnings as $warning) {
            $this->logger?->log(
                match ($warning->level) {
                    EmailWarning::ERROR => 'error',
                    EmailWarning::WARNING => 'warning',
                    default => 'debug',
                },
                \sprintf('E-mail "%s": %s', $template, $warning),
                ['warning' => $warning],
            );
        }

        return $rendered;
    }

    private static function syntaxOf(string $syntax): TemplateSyntax
    {
        return TemplateSyntax::tryFrom($syntax) ?? throw new \InvalidArgumentException(\sprintf('<Html syntax="%s">: no such template engine; the ones: %s.', $syntax, implode(', ', array_map(static fn (TemplateSyntax $case): string => $case->value, TemplateSyntax::cases()))));
    }

    /**
     * @param \Closure(): View $view
     *
     * @return array{RenderedEmail, ?Html}
     */
    private function buildInTheme(string $template, \Closure $view, ?object $email, TemplateSyntax $syntax, string $theme, bool $withText, string $utmEmail): array
    {
        $this->stylesheets->reset();
        // The stylesheet of the theme (.sheet of its CSS): of all its e-mails, first
        if ('' !== $this->themes->current()->stylesheet) {
            $this->stylesheets->addCss('@theme', $this->themes->current()->stylesheet);
        }

        $start = hrtime(true);
        try {
            $run = $this->runtime->run(fn (): string => $this->strictly(static fn (): string => $view()->render()), $syntax, $email);
        } catch (\Throwable $exception) {
            throw self::explain($exception);
        }
        $steps = [RenderProfile::STEP_BLADE => (hrtime(true) - $start) / 1e6];
        // Before the text version is made from it: the links of both get the UTM parameters
        $html = $this->utm->tag($run['html'], $run['document']->utm ?? [], $utmEmail);

        if (null !== $this->cache && $this->cache->cachesHtml($syntax)) {
            $start = hrtime(true);
            // The output of Blade is the key: other data or another template is another e-mail
            [$builtHtml, $text, $warnings] = $this->cache->get(
                RenderCacheInterface::KIND_HTML,
                [$html, $syntax->value, $withText, $theme, $this->processor->minifies(), $this->stylesheets->version()],
                function () use ($html, $syntax, $withText, &$steps): array {
                    $built = $this->processor->process($html, $syntax, $withText, [], $steps);

                    return [$built->html, $built->text, $built->warnings];
                },
                $hit,
            );
            if ($hit) {
                $steps[RenderProfile::STEP_CACHE] = (hrtime(true) - $start) / 1e6;
            }
            $warnings = [...$run['warnings'], ...$warnings];
        } else {
            $built = $this->processor->process($html, $syntax, $withText, $run['warnings'], $steps);
            [$builtHtml, $text, $warnings] = [$built->html, $built->text, $built->warnings];
        }

        return [
            new RenderedEmail($builtHtml, $text, $syntax, $warnings, new RenderProfile($template, $steps, $this->profiles($run['components']), $theme)),
            $run['document'],
        ];
    }

    /**
     * A variable or a key the template does not have is an error, as in Laravel: the e-mail is not sent with a hole.
     *
     * @param \Closure(): string $render
     */
    private function strictly(\Closure $render): string
    {
        $previous = set_error_handler(function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            // Not under @, which leaves the fatal levels only. The level itself is not asked: PHPUnit takes the warnings out of it
            if (0 !== (error_reporting() & ~self::SUPPRESSED) && str_starts_with($message, 'Undefined ') && str_starts_with($file, $this->compiledPath)) {
                throw new \ErrorException($message, 0, $level, $file, $line);
            }

            return null !== $previous && false !== $previous($level, $message, $file, $line);
        });
        try {
            return $render();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * {{ Name }} is a constant of PHP: a substitution of the mail service has another syntax in the template.
     */
    private static function explain(\Throwable $exception): \Throwable
    {
        return 1 === preg_match('/Undefined constant "(\w+)"/', $exception->getMessage(), $match)
            ? new \RuntimeException(\sprintf('%s. A variable is {{ $%2$s }}; a substitution of the mail service, filled when the e-mail is sent, is [[ %2$s ]] or <Substitution name="%2$s" />.', $exception->getMessage(), $match[1]), 0, $exception)
            : $exception;
    }

    /**
     * @param array<string, array{count: int, duration: float}> $times
     *
     * @return list<ComponentProfile>
     */
    private function profiles(array $times): array
    {
        $profiles = [];
        foreach ($times as $name => $time) {
            $component = $this->registry->get($name);
            $profiles[] = new ComponentProfile($name, $component->template, $component->class, BuiltinComponents::isBuiltinClass($component->class), $time['count'], $time['duration']);
        }

        return $profiles;
    }
}
