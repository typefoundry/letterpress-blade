<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Support\Str;
use Illuminate\View\FileViewFinder;
use Typefoundry\Letterpress\Component\ComponentRegistry;
use Typefoundry\Letterpress\Component\TemplateExistsInterface;

/**
 * The templates of the e-mails among the views: the one of a component, <Order:LineItem> is
 * components/Order/LineItem.blade.php or, as Laravel names them, components/order/line-item.blade.php; whether a
 * template is an e-mail of Letterpress; the stylesheets of <Style href>.
 *
 * @internal
 */
final class BladeTemplates implements TemplateExistsInterface
{
    public const SUFFIX = '.blade.php';

    /** @var array<string, bool> */
    private array $emails = [];

    public function __construct(
        private readonly FileViewFinder $finder,
        private readonly string $componentDirectory = 'components',
    ) {
    }

    public function exists(string $template): bool
    {
        return null !== $this->find($template);
    }

    /**
     * components/Badge.blade.php → the name of its view, "components.Badge" or "components.badge"; null: there is none.
     */
    public function find(string $template): ?string
    {
        $name = str_ends_with($template, self::SUFFIX) ? substr($template, 0, -\strlen(self::SUFFIX)) : $template;
        $kebab = implode('/', array_map(Str::kebab(...), explode('/', $name)));
        foreach ([$name, $kebab] as $candidate) {
            $view = str_replace('/', '.', $candidate);
            try {
                $this->finder->find($view);

                return $view;
            } catch (\InvalidArgumentException) {
            }
        }

        return null;
    }

    /**
     * Whether a file is an e-mail of Letterpress: its first component is <Html>, or one whose template is such, as the
     * <Layout> of the application.
     */
    public function isEmail(string $path): bool
    {
        return $this->emails[$path] ??= str_ends_with($path, self::SUFFIX) && $this->startsWithHtml($path, []);
    }

    /**
     * @param array<string, true> $seen
     */
    private function startsWithHtml(string $path, array $seen): bool
    {
        if (isset($seen[$path]) || !is_file($path)) {
            return false;
        }
        $source = (string) preg_replace('/\{\{--.*?--\}\}|<\?php.*?(?:\?>|\z)|@php\b(?!\s*\().*?@endphp|@verbatim\b.*?@endverbatim/s', '', (string) file_get_contents($path));
        preg_match_all('/<([A-Z]\w*[a-z]\w*(?::[A-Z]\w*)*)(?=[\s\/>])/', $source, $tags);
        foreach ($tags[1] as $name) {
            // <Style> may be written before the e-mail
            if ('Style' === $name) {
                continue;
            }
            $view = $this->find(ComponentRegistry::templateOf($name, $this->componentDirectory, self::SUFFIX));

            return null !== $view ? $this->startsWithHtml($this->finder->find($view), [...$seen, $path => true]) : 'Html' === $name;
        }

        return false;
    }

    /**
     * The CSS of <Style href="emails/css/sale.css">: a file among the views.
     */
    public function stylesheet(string $href): string
    {
        foreach ($this->finder->getPaths() as $directory) {
            if (is_file($directory.'/'.$href)) {
                return (string) file_get_contents($directory.'/'.$href);
            }
        }

        throw new \InvalidArgumentException(\sprintf('No file "%s" in %s', $href, implode(', ', $this->finder->getPaths())));
    }
}
