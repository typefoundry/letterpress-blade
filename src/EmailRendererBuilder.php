<?php

namespace Typefoundry\Letterpress\Blade;

use Composer\InstalledVersions;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\FileEngine;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Typefoundry\Letterpress\Component\BuiltinComponents;
use Typefoundry\Letterpress\Component\ComponentFactoryInterface;
use Typefoundry\Letterpress\Component\ComponentRegistry;
use Typefoundry\Letterpress\Component\ConstructorComponentFactory;
use Typefoundry\Letterpress\Css\CssFrameworkInterface;
use Typefoundry\Letterpress\Css\CssProviderInterface;
use Typefoundry\Letterpress\Css\HtmlMinifier;
use Typefoundry\Letterpress\Css\ResponsiveCssProvider;
use Typefoundry\Letterpress\Css\Stylesheets;
use Typefoundry\Letterpress\Css\StylesheetsCssProvider;
use Typefoundry\Letterpress\Css\ThemeCssProvider;
use Typefoundry\Letterpress\Infrastructure\Cache\RenderCache;
use Typefoundry\Letterpress\Infrastructure\Css\FileCssProvider;
use Typefoundry\Letterpress\Infrastructure\Css\Tailwind\TailwindCssProvider;
use Typefoundry\Letterpress\Rendering\EmailProcessor;
use Typefoundry\Letterpress\Theme\Theme;
use Typefoundry\Letterpress\Theme\ThemeChecker;
use Typefoundry\Letterpress\Theme\Themes;
use Typefoundry\Letterpress\Utm\UtmTagger;

/**
 * Creates EmailRenderer without Laravel:
 *
 *     $renderer = EmailRendererBuilder::create()
 *         ->addTemplatePath(__DIR__.'/views')
 *         ->setCacheDirectory(__DIR__.'/var/cache/email')
 *         ->setTheme(ThemeCss::theme(__DIR__.'/themes/shop.css'))
 *         ->build();
 *
 *     $html = $renderer->render('emails.order', ['order' => $order]);
 */
final class EmailRendererBuilder
{
    /** @var list<string> */
    private array $templatePaths = [];

    private ?FileViewFinder $finder = null;

    private ?Container $container = null;

    /** @var array<string, callable> */
    private array $directives = [];

    /** @var array<string, mixed> */
    private array $shared = [];

    private ?string $cacheDirectory = null;

    private Theme $theme;

    /** @var array<string, Theme> */
    private array $themes = [];

    /** @var list<string> */
    private array $cssFiles = [];

    /** @var list<CssProviderInterface> */
    private array $cssProviders = [];

    /** @var list<class-string> */
    private array $componentClasses = [];

    private ComponentFactoryInterface $componentFactory;

    private string $componentDirectory = 'components';

    /** @var array{css: string, stateCacheFile: ?string}|null */
    private ?array $tailwind = null;

    private bool|HtmlMinifier $minify = true;

    private ?LoggerInterface $logger = null;

    /** @var array{array<string, string>, list<string>} */
    private array $utm = [[], []];

    /** @var array{CacheItemPoolInterface, string, bool, ?int, string}|null */
    private ?array $cache = null;

    private function __construct()
    {
        $this->theme = new Theme();
        $this->componentFactory = new ConstructorComponentFactory();
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * A directory of views: emails.order is emails/order.blade.php in it.
     */
    public function addTemplatePath(string $path): self
    {
        $this->templatePaths[] = $path;

        return $this;
    }

    /**
     * The views of an application, with their namespaces, instead of addTemplatePath().
     */
    public function setViewFinder(FileViewFinder $finder): self
    {
        $this->finder = $finder;

        return $this;
    }

    /**
     * For @inject and the <x-…> components of Blade in the e-mails.
     */
    public function setContainer(Container $container): self
    {
        $this->container = $container;

        return $this;
    }

    /**
     * @param callable(string): string $handler returns PHP, as Blade::directive()
     */
    public function addDirective(string $name, callable $handler): self
    {
        $this->directives[$name] = $handler;

        return $this;
    }

    /**
     * A variable of all the templates, the ones of the components too.
     */
    public function share(string $name, mixed $value): self
    {
        $this->shared[$name] = $value;

        return $this;
    }

    /**
     * Required: Blade compiles a template into a file of PHP. Only the application may write into it.
     */
    public function setCacheDirectory(string $directory): self
    {
        $this->cacheDirectory = rtrim($directory, '/');

        return $this;
    }

    public function setTheme(Theme $theme): self
    {
        $this->theme = $theme;

        return $this;
    }

    /**
     * One more theme, for the e-mails with <Html theme="name">; the one of setTheme() is "default".
     */
    public function addTheme(string $name, Theme $theme): self
    {
        $this->themes[$name] = $theme;

        return $this;
    }

    /**
     * A stylesheet of all the e-mails, or a directory of them.
     */
    public function addCssFile(string $file): self
    {
        $this->cssFiles[] = $file;

        return $this;
    }

    public function addCssProvider(CssProviderInterface $cssProvider): self
    {
        $this->cssProviders[] = $cssProvider;

        return $this;
    }

    /**
     * Tailwind utility classes, the theme is their @theme.
     *
     * @param string $css more of its configuration: @utility...
     */
    public function enableTailwind(string $css = '', ?string $stateCacheFile = null): self
    {
        $this->tailwind = ['css' => $css, 'stateCacheFile' => $stateCacheFile];

        return $this;
    }

    /**
     * @param class-string $class with #[AsEmailComponent]
     */
    public function addComponent(string $class): self
    {
        $this->componentClasses[] = $class;

        return $this;
    }

    public function setComponentFactory(ComponentFactoryInterface $factory): self
    {
        $this->componentFactory = $factory;

        return $this;
    }

    /**
     * The components without a class, among the views: <Card> is {directory}/Card.blade.php or card.blade.php.
     */
    public function setComponentDirectory(string $directory): self
    {
        $this->componentDirectory = trim($directory, '/');

        return $this;
    }

    public function setMinify(bool|HtmlMinifier $minify): self
    {
        $this->minify = $minify;

        return $this;
    }

    /**
     * Gets the warnings of every e-mail.
     */
    public function setLogger(?LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * @param array<string, string> $parameters ['utm_source' => 'newsletter', 'utm_campaign' => '{email}']
     * @param list<string>          $domains    the links tagged; empty: all
     */
    public function setUtm(array $parameters, array $domains = []): self
    {
        $this->utm = [$parameters, $domains];

        return $this;
    }

    /**
     * What is built after Blade, in a PSR-6 pool: the e-mails by the output of Blade, the CSS of Tailwind by the classes.
     *
     * @param string $html    RenderCache::HTML_*
     * @param string $version of your CSS providers: change it when their CSS changes
     */
    public function setCache(CacheItemPoolInterface $pool, string $html = RenderCache::HTML_SUBSTITUTIONS, bool $css = true, ?int $lifetime = 86400, string $version = ''): self
    {
        $this->cache = [$pool, $html, $css, $lifetime, $version];

        return $this;
    }

    public function build(): EmailRenderer
    {
        $directory = $this->cacheDirectory ?? throw new \LogicException('setCacheDirectory() is required: Blade compiles the templates into files of PHP');
        $files = new Filesystem();
        $files->ensureDirectoryExists($directory);

        $finder = $this->finder ?? new FileViewFinder($files, $this->templatePaths);
        $templates = new BladeTemplates($finder, $this->componentDirectory);
        $registry = new ComponentRegistry(
            [],
            $this->componentDirectory,
            array_fill_keys(BuiltinComponents::names(), ''),
            $templates,
            BuiltinComponents::classes(),
            BladeTemplates::SUFFIX,
        );
        foreach ($this->componentClasses as $class) {
            $registry->addClass($class);
        }
        $themes = new Themes([Themes::DEFAULT => $this->theme, ...$this->themes], Themes::DEFAULT);
        self::checkThemes([Themes::DEFAULT => $this->theme, ...$this->themes], $registry, $finder, $this->componentDirectory);

        $views = $this->views($files, $finder, $directory);
        $runtime = new EmailRuntime($views, $templates, $registry, $themes, $this->componentFactory);
        foreach ([...$this->shared, 'letterpress' => $runtime, '__letterpress' => $runtime] as $name => $value) {
            $views->share($name, $value);
        }

        $cache = $this->renderCache($themes);
        $stylesheets = new Stylesheets($templates->stylesheet(...));
        $cssProviders = $this->cssProviders($themes, $stylesheets, $cache);
        $runtime->useCss($cssProviders, $stylesheets);

        return new EmailRenderer(
            $views,
            $runtime,
            $registry,
            $themes,
            $stylesheets,
            new EmailProcessor($cssProviders, minifier: true === $this->minify ? new HtmlMinifier() : ($this->minify ?: null)),
            new UtmTagger(...$this->utm),
            $directory,
            $cache,
            $this->logger,
        );
    }

    private function views(Filesystem $files, FileViewFinder $finder, string $directory): Factory
    {
        $compiler = new EmailBladeCompiler($files, $directory);
        $compiler->addDirectives($this->directives);
        $engines = new EngineResolver();
        $engines->register('blade', static fn (): CompilerEngine => new CompilerEngine($compiler, $files));
        $engines->register('php', static fn (): PhpEngine => new PhpEngine($files));
        $engines->register('file', static fn (): FileEngine => new FileEngine($files));
        $container = $this->container ?? new Container();
        $views = new Factory($engines, $finder, new Dispatcher($container));
        $views->setContainer($container);

        return $views;
    }

    /**
     * In this order: the defaults of the components, the theme, the stylesheets of all the e-mails, the ones of one
     * e-mail, Tailwind, whose classes win over them, the others.
     *
     * @return list<CssProviderInterface>
     */
    private function cssProviders(Themes $themes, Stylesheets $stylesheets, ?RenderCache $cache): array
    {
        $providers = [
            new FileCssProvider([BuiltinComponents::stylesheet()]),
            new ThemeCssProvider($themes),
            new ResponsiveCssProvider($themes),
        ];
        if ([] !== $this->cssFiles) {
            $providers[] = new FileCssProvider($this->cssFiles, $themes);
        }
        $more = null !== $this->tailwind
            ? [new TailwindCssProvider($this->tailwind['css'], $this->tailwind['stateCacheFile'], theme: $themes, cache: $cache), ...$this->cssProviders]
            : $this->cssProviders;
        foreach ($more as $index => $provider) {
            if ($provider instanceof CssFrameworkInterface) {
                array_splice($more, $index, 0, [new StylesheetsCssProvider($stylesheets, $themes)]);

                return [...$providers, ...$more];
            }
        }

        return [...$providers, ...$more, new StylesheetsCssProvider($stylesheets, $themes)];
    }

    private function renderCache(Themes $themes): ?RenderCache
    {
        if (null === $this->cache) {
            return null;
        }
        [$pool, $html, $css, $lifetime, $version] = $this->cache;
        $files = array_map(static fn (string $file): string => $file.':'.(is_file($file) ? (string) hash_file('xxh128', $file) : ''), FileCssProvider::files($this->cssFiles));
        $packages = array_map(
            static fn (string $package): ?string => InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) ?? InstalledVersions::getVersion($package) : null,
            ['typefoundry/letterpress', 'typefoundry/letterpress-blade'],
        );

        return new RenderCache($pool, hash('xxh128', serialize([$version, $themes, $files, $this->tailwind, $this->minify, $this->utm, $packages])), $html, $css, $lifetime);
    }

    /**
     * The mistakes of the themes are said when the renderer is built: a color that is not hex, a component or a prop that
     * does not exist.
     *
     * @param array<string, Theme> $themes
     */
    private static function checkThemes(array $themes, ComponentRegistry $registry, FileViewFinder $finder, string $componentDirectory): void
    {
        $known = array_map(static fn ($component): ?string => $component->class, $registry->all()) + BuiltinComponents::classes();
        foreach ($finder->getPaths() as $path) {
            $directory = rtrim($path, '/').'/'.$componentDirectory;
            if (!is_dir($directory)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), BladeTemplates::SUFFIX)) {
                    $name = substr($file->getPathname(), \strlen($directory) + 1, -\strlen(BladeTemplates::SUFFIX));
                    $known[implode(':', array_map(\Illuminate\Support\Str::studly(...), explode('/', $name)))] ??= null;
                }
            }
        }

        $errors = [];
        foreach ($themes as $name => $theme) {
            foreach ([
                ...ThemeChecker::optionErrors($theme->colors, $theme->darkColors),
                ...ThemeChecker::componentErrors($theme->components, $theme->variants, $known, $theme->colors),
            ] as $error) {
                $errors[] = \sprintf('theme "%s", %s', $name, $error);
            }
        }
        if ([] !== $errors) {
            throw new \InvalidArgumentException("The e-mail themes:\n- ".implode("\n- ", $errors));
        }
    }
}
