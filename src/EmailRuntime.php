<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Contracts\Support\DeferringDisplayableValue;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\Factory;
use Typefoundry\Letterpress\Component\BuiltinComponents;
use Typefoundry\Letterpress\Component\ComponentAttributes;
use Typefoundry\Letterpress\Component\ComponentFactoryInterface;
use Typefoundry\Letterpress\Component\ComponentRegistry;
use Typefoundry\Letterpress\Component\ConstructorComponentFactory;
use Typefoundry\Letterpress\Component\PropsMounter;
use Typefoundry\Letterpress\Component\PropsPipeline;
use Typefoundry\Letterpress\Component\PropsResolver;
use Typefoundry\Letterpress\Components\Main\Html;
use Typefoundry\Letterpress\Components\Main\Mso;
use Typefoundry\Letterpress\Components\Main\NotMso;
use Typefoundry\Letterpress\Css\CssClassProps;
use Typefoundry\Letterpress\Css\CssProviderInterface;
use Typefoundry\Letterpress\Css\Stylesheets;
use Typefoundry\Letterpress\Infrastructure\Markdown\MarkdownRenderer;
use Typefoundry\Letterpress\Inspection\Lint\WarningCollector;
use Typefoundry\Letterpress\Inspection\Profile\ComponentProfiler;
use Typefoundry\Letterpress\Rendering\RenderContext;
use Typefoundry\Letterpress\Rendering\RendersHtml;
use Typefoundry\Letterpress\Rendering\Stack;
use Typefoundry\Letterpress\Rendering\TagTrace;
use Typefoundry\Letterpress\Syntax\DataEscaper;
use Typefoundry\Letterpress\Syntax\SubstitutionWriter;
use Typefoundry\Letterpress\TemplateSyntax;
use Typefoundry\Letterpress\Theme\Theme;
use Typefoundry\Letterpress\Theme\Themes;

/**
 * $letterpress of the templates, the e-mail being rendered: its theme, the link to unsubscribe, a warning.
 *
 * The compiled templates call the rest of it: component() renders a component, with the layout the components around it
 * set (the width of the content, the color, the gap), e() escapes the data.
 */
final class EmailRuntime
{
    /** The names given to a component of a template, for @props */
    private const GIVEN = '__letterpress_props';

    /** The classes of the components around, the closest last: .list .card of the stylesheets */
    private const CLASSES = 'classes';

    /** @var array<string, mixed> what the components around set for the one being rendered: RenderContext::* */
    private array $layout = [];

    /** The e-mail being rendered, an object with #[AsEmail] */
    private ?object $email = null;

    private ?Html $html = null;

    private TemplateSyntax $syntax = TemplateSyntax::NONE;

    private readonly DataEscaper $escaper;

    private readonly WarningCollector $warnings;

    private readonly ComponentProfiler $profiler;

    private readonly PropsPipeline $pipeline;

    private readonly MarkdownRenderer $markdown;

    private readonly TagTrace $tagTrace;

    private ?\Closure $frameworks = null;

    private ?Stylesheets $stylesheets = null;

    /**
     * @internal
     */
    public function __construct(
        private readonly Factory $views,
        private readonly BladeTemplates $templates,
        private readonly ComponentRegistry $registry,
        private readonly Themes $themes,
        private readonly ComponentFactoryInterface $components = new ConstructorComponentFactory(),
    ) {
        $this->escaper = new DataEscaper();
        $this->warnings = new WarningCollector();
        $this->profiler = new ComponentProfiler();
        $this->pipeline = new PropsPipeline($themes, $this->warnings);
        $this->markdown = new MarkdownRenderer();
        $this->tagTrace = new TagTrace();
    }

    /**
     * The theme of the e-mail: $letterpress->theme()->color('primary').
     */
    public function theme(): Theme
    {
        return $this->themes->current();
    }

    /**
     * The link to unsubscribe of the mail service, in the syntax of the e-mail: :href="$letterpress->unsubscribeUrl()".
     */
    public function unsubscribeUrl(): string
    {
        return $this->escaper->trust(SubstitutionWriter::unsubscribeUrl($this->syntax));
    }

    /**
     * The template engine of the mail service the e-mail is for: TemplateSyntax::NONE without one.
     */
    public function syntax(): TemplateSyntax
    {
        return $this->syntax;
    }

    /**
     * A warning of a component about its props, with the ones of the checks.
     */
    public function warn(string $message, string $hint = ''): void
    {
        $this->warnings->add($message, $hint);
    }

    /**
     * Shows which tag has made which element, for the preview.
     *
     * @internal
     */
    public function tagTrace(): TagTrace
    {
        return $this->tagTrace;
    }

    /**
     * @param iterable<CssProviderInterface> $cssProviders
     *
     * @internal
     */
    public function useCss(iterable $cssProviders, Stylesheets $stylesheets): void
    {
        $cssProviders = [...$cssProviders];
        $classes = CssClassProps::ofProviders($cssProviders);
        $classes->setStylesheets($stylesheets);
        $this->stylesheets = $stylesheets;
        $this->frameworks = PropsResolver::frameworks($cssProviders);
        $this->pipeline->setCssClassProps($classes);
        $this->pipeline->setFrameworks($this->frameworks);
    }

    /**
     * Renders an e-mail: its HTML before the CSS, its <Html>, the warnings and the times of its components.
     *
     * @param \Closure(): string $render
     *
     * @return array{html: string, document: ?Html, warnings: list<\Typefoundry\Letterpress\Inspection\Lint\EmailWarning>, components: array<string, array{count: int, duration: float}>}
     *
     * @internal
     */
    public function run(\Closure $render, TemplateSyntax $syntax, ?object $email): array
    {
        $outer = [$this->layout, $this->email, $this->html, $this->syntax];
        [$this->layout, $this->email, $this->html, $this->syntax] = [[], $email, null, $syntax];
        $this->warnings->flush();
        $this->profiler->flush();
        $this->escaper->begin($syntax);
        try {
            return ['html' => $render(), 'document' => $this->html, 'warnings' => $this->warnings->flush(), 'components' => $this->profiler->flush()];
        } finally {
            $this->escaper->end();
            [$this->layout, $this->email, $this->html, $this->syntax] = $outer;
        }
    }

    /**
     * @param array<array-key, mixed>                             $props
     * @param array<string, \Closure(array<string, mixed>): void> $slots  print the content and the slots
     * @param array<string, mixed>                                $scope  the variables around the tag
     * @param string|null                                         $place  of the tag: TagTrace::id()
     * @param object|null                                         $object the component itself, made by the application
     *
     * @internal called by the compiled templates
     */
    public function component(string $name, array $props, array $slots = [], array $scope = [], ?string $place = null, ?object $object = null): string
    {
        $this->profiler->enter($name);
        try {
            return $this->render($name, $props, $slots, $scope, $place, $object);
        } finally {
            $this->profiler->leave();
        }
    }

    /**
     * @param array<array-key, mixed>                             $props
     * @param array<string, \Closure(array<string, mixed>): void> $slots
     * @param array<string, mixed>                                $scope
     */
    private function render(string $name, array $props, array $slots, array $scope, ?string $place, ?object $object): string
    {
        // @class([...]), :class="[...]"
        if (\is_array($props['class'] ?? null)) {
            $props['class'] = Arr::toCssClasses($props['class']);
        }
        $metadata = $this->registry->get($name);
        $class = $metadata->class;
        $classProps = null !== $class ? PropsMounter::propsOf($class) : null;
        $ancestors = array_values(array_map('strval', (array) ($this->layout[self::CLASSES] ?? [])));

        $resolved = $this->pipeline->resolve(
            $name,
            $class,
            $props,
            (array) ($this->layout[RenderContext::DEFAULTS] ?? []),
            $ancestors,
            isset($this->layout[RenderContext::COLOR]),
            $classProps,
            $this->email,
        );
        $props = $resolved['props'];
        $layout = [
            ...$this->layout,
            RenderContext::DEFAULTS => $resolved['scoped'],
            self::CLASSES => [...$ancestors, \is_scalar($props['class'] ?? null) ? (string) $props['class'] : ''],
        ];

        if (null === $class) {
            $attributes = array_filter($props, static fn (mixed $value): bool => \is_scalar($value) || $value instanceof \Stringable && !$value instanceof EmailSlot);

            return $this->tagTrace->mark($this->renderTemplate($metadata->template, $props, $this->neutralized($attributes), [self::GIVEN => [$name, $props]], $slots, $scope, $layout), $place);
        }

        $builtin = BuiltinComponents::isBuiltinClass($class);
        if ($builtin) {
            // An object that prints itself (Carbon, a string of Str::of()) is data as its string is
            $props = array_map(static fn (mixed $value): mixed => $value instanceof \Stringable ? (string) $value : $value, $props);
        }
        if (null !== $object) {
            $component = $object;
            PropsMounter::checkRequired($name, $component);
            $attributes = [];
        } else {
            $component = $builtin ? new $class() : PropsMounter::create($name, $class, $props, $this->components);
            $attributes = [...PropsMounter::mount($name, $component, $props), ...$resolved['attributes']];
        }
        $this->pipeline->check($name, $class, array_map('strval', array_keys($attributes)), $props, (array) $classProps);
        $attributes = $this->neutralized($attributes);

        if (!$component instanceof RendersHtml) {
            return $this->tagTrace->mark($this->renderTemplate($metadata->template, get_object_vars($component), $attributes, ['component' => $component], $slots, $scope, $layout), $place);
        }
        if ($component instanceof Html) {
            $this->html = $component;
        }

        $content = $slots[ComponentPreCompiler::DEFAULT_SLOT] ?? null;
        $children = function (array $changes) use ($content, $scope, $layout, $class): string {
            // The components inside this one are not in the stack of the box around, unless it is transparent
            $stack = Stack::keepsStack($class) ? [] : [RenderContext::STACK => null];

            $html = null === $content ? '' : $this->capture(static fn () => $content($scope), [...$layout, ...$stack, ...$changes]);

            // The new lines around the content: beside a conditional comment the minifier keeps them, a gap in Outlook
            return \in_array($class, [Mso::class, NotMso::class], true) ? trim($html) : $html;
        };
        $html = $component->render(new RenderContext(
            $name,
            new ComponentAttributes($attributes),
            $this->themes->current(),
            $this->escaper,
            $this->warnings,
            $layout,
            $children,
            $this->syntax,
            $this->markdown,
            $this->stylesheets,
            $this->frameworks,
        ));

        // The gap of the box around above it
        return Stack::before($class, $layout[RenderContext::STACK] ?? null, $component).$this->tagTrace->mark($html, $place);
    }

    /**
     * A component of a template: its variables are its props, $attributes, $slot and its other slots, not the ones around
     * the tag.
     *
     * @param array<array-key, mixed>                             $props
     * @param array<string, mixed>                                $attributes
     * @param array<string, mixed>                                $variables
     * @param array<string, \Closure(array<string, mixed>): void> $slots
     * @param array<string, mixed>                                $scope
     * @param array<string, mixed>                                $layout
     */
    private function renderTemplate(string $template, array $props, array $attributes, array $variables, array $slots, array $scope, array $layout): string
    {
        $data = [];
        foreach ($props as $prop => $value) {
            $data[Str::camel((string) $prop)] = $value;
        }
        $data += [ComponentPreCompiler::DEFAULT_SLOT => new EmailSlot(null)];
        foreach ($slots as $slot => $content) {
            $data[$slot] = new EmailSlot(fn (): string => $this->capture(static fn () => $content($scope), $this->layout));
        }
        $view = $this->templates->find($template) ?? throw new \InvalidArgumentException(\sprintf('No template "%s"', $template));

        return $this->inLayout($layout, fn (): string => $this->views->make($view, [...$data, 'attributes' => new EmailAttributes($attributes), ...$variables])->render());
    }

    /**
     * What a closure of a template prints, in a layout.
     *
     * @param \Closure(): void     $print
     * @param array<string, mixed> $layout
     */
    private function capture(\Closure $print, array $layout): string
    {
        return $this->inLayout($layout, static function () use ($print): string {
            $level = ob_get_level();
            ob_start();
            try {
                $print();

                return (string) ob_get_clean();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $layout
     * @param \Closure(): string   $render
     */
    private function inLayout(array $layout, \Closure $render): string
    {
        $outer = $this->layout;
        $this->layout = $layout;
        try {
            return $render();
        } finally {
            $this->layout = $outer;
        }
    }

    /**
     * The "props" directive, (['label', 'tone' => 'neutral']): the props of the template with their defaults, $attributes without them. A
     * prop without a default is required. "true" and "false" of a true/false prop are bool, no<prop> is false.
     *
     * @param array<array-key, mixed> $declared
     * @param array<string, mixed>    $variables of the template
     *
     * @return array<string, mixed>
     *
     * @internal called by the compiled templates
     */
    public function props(array $declared, array $variables): array
    {
        [$component, $given] = $variables[self::GIVEN] ?? ['', $variables];
        $props = $taken = [];
        foreach ($declared as $name => $default) {
            $required = \is_int($name);
            $name = (string) ($required ? $default : $name);
            $written = array_values(array_filter([$name, Str::kebab($name)], static fn (string $key): bool => \array_key_exists($key, $given)));
            $negation = \is_bool($default) && !$required && [] === $written
                ? array_values(array_filter(['no'.$name, 'no-'.$name], static fn (string $key): bool => true === ($given[$key] ?? null)))
                : [];
            if ($required && [] === $written) {
                throw new \InvalidArgumentException('' !== $component ? \sprintf('E-mail component <%s> requires the "%s" prop', $component, $name) : \sprintf('The e-mail requires "%s"', $name));
            }
            $props[$name] = match (true) {
                [] !== $written => $given[$written[0]],
                [] !== $negation => false,
                default => $default,
            };
            if ([] !== $written && \is_bool($default) && !$required) {
                $props = [...$props, ...$this->pipeline->checker()->booleans($component, [$name => $props[$name]], [$name])];
            }
            $taken = [...$taken, $name, Str::kebab($name), ...$negation];
        }
        $attributes = $variables['attributes'] ?? null;
        if ('' === $component || !$attributes instanceof ComponentAttributeBag) {
            return $props;
        }
        $this->pipeline->checker()->attributes($component, array_values(array_diff(array_map('strval', array_keys($given)), $taken)), array_map('strval', array_keys($props)), false);

        return [...$props, 'attributes' => $attributes->except($taken)];
    }

    /**
     * {{ $value }}: escaped, and the constructions of the mail service in it are no substitutions.
     *
     * @internal called by the compiled templates
     */
    public function e(mixed $value): string
    {
        if ($value instanceof DeferringDisplayableValue) {
            $value = $value->resolveDisplayableValue();
        }
        if ($value instanceof Htmlable) {
            return (string) $value->toHtml();
        }
        // An object with #[AsEmailComponent] made by the application: as its tag
        if (ComponentRegistry::isComponent($value)) {
            return $this->component($this->registry->ofObject($value)->name, get_object_vars($value), object: $value);
        }

        return (string) $this->escaper->escapeHtml(self::plain($value));
    }

    /**
     * A string written in the template: its substitutions stay.
     *
     * @internal called by the compiled templates
     */
    public function trust(string $text): string
    {
        return $this->escaper->trust($text);
    }

    /**
     * href="https://example.com/{{ $id }}?name=[[Name]]": the data neutralized, the text of the template trusted.
     *
     * @internal called by the compiled templates
     */
    public function concat(mixed ...$parts): string
    {
        return $this->escaper->concat(...array_map(self::plain(...), $parts));
    }

    /**
     * <Button {{ $attributes }}>, <Button {{ ...$props }}>: the props of a bag or an array.
     *
     * @return array<string, mixed>
     *
     * @internal called by the compiled templates
     */
    public function spread(mixed $props): array
    {
        $props = match (true) {
            $props instanceof ComponentAttributeBag => $props->getAttributes(),
            $props instanceof \Traversable => iterator_to_array($props),
            default => $props,
        };
        if (!\is_array($props)) {
            throw new \InvalidArgumentException(\sprintf('{{ … }} inside a tag gives the props of an array or of $attributes, %s given; one prop is :name="$value"', get_debug_type($props)));
        }

        return $props;
    }

    /**
     * @param array<array-key, mixed> $attributes
     *
     * @return array<array-key, mixed>
     */
    private function neutralized(array $attributes): array
    {
        return array_map(fn (mixed $value): mixed => \is_string($value) || $value instanceof \Stringable ? $this->escaper->neutralize((string) $value) : $value, $attributes);
    }

    private static function plain(mixed $value): string
    {
        return match (true) {
            $value instanceof \BackedEnum => (string) $value->value,
            true === $value => '1',
            null === $value, false === $value => '',
            \is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException(\sprintf('A value of the type "%s" cannot be printed in an e-mail', get_debug_type($value))),
        };
    }
}
