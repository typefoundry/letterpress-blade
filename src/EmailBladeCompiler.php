<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * The Blade of the e-mails, a compiler of its own: the tags of the components (ComponentPreCompiler), {{ }} escaped
 * for the mail service too (EmailRuntime::e()), @props of a component. The Blade of an application is left as it is.
 *
 * @internal
 */
final class EmailBladeCompiler extends BladeCompiler
{
    /** Changes with the PHP this package writes: the templates compiled by another version are not taken */
    private const VERSION = '1';

    private readonly ComponentPreCompiler $components;

    /**
     * @param string $cachePath of the compiled templates
     */
    public function __construct(Filesystem $files, string $cachePath)
    {
        parent::__construct($files, $cachePath);
        $this->components = new ComponentPreCompiler();
        $this->setEchoFormat('$__letterpress->e(%s)');
        $this->directive('props', static fn (string $props): string => "<?php extract(\$__letterpress->props($props, get_defined_vars())); ?>");
        // A section is rendered before its layout: its components would not know the width and the theme around them
        $this->directive('extends', static fn (): string => throw new TemplateSyntaxException('@extends is not for an e-mail: write the layout as a component with {{ $slot }}, <Layout>…</Layout>'));
    }

    /**
     * The directives of an application; the ones of the e-mails stay.
     *
     * @param array<string, callable> $directives
     */
    public function addDirectives(array $directives): void
    {
        $this->customDirectives += $directives;
    }

    public function compileString($value): string
    {
        try {
            return parent::compileString($this->components->compile((string) $value));
        } catch (TemplateSyntaxException $exception) {
            $path = (string) $this->getPath();

            throw '' === $path || str_contains($exception->getMessage(), $path) ? $exception : new TemplateSyntaxException($exception->getMessage().' of '.$path, 0, $exception);
        }
    }

    /**
     * Not the file of the same template compiled by the application.
     */
    public function getCompiledPath($path): string
    {
        return $this->cachePath.'/'.hash('xxh128', 'letterpress'.self::VERSION.$path).'.php';
    }
}
