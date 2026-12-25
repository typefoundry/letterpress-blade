<?php

namespace Typefoundry\Letterpress\Blade;

use Illuminate\Support\Str;
use Typefoundry\Letterpress\Rendering\TagTrace;

/**
 * Rewrites the tags of the components of an e-mail into PHP, before Blade compiles the rest of the template:
 *
 * - <Button href="text" :width="$expr" bulletproof>...</Button> and <Hr /> → a call of EmailRuntime::component(), the
 *   content is a closure the component renders where it needs it. Its variables are copies of the ones around the tag;
 * - <Slot name="footer">...</Slot> right inside a component → the variable $footer of the template of the component;
 * - <Row>: the number of its <Column> and their classes go to its "columns" and "widths", as in the Twig adapter. With
 *   a directive, an echo or an expression among them, the Row counts them when it is rendered;
 * - [[Name]] and [% if x %] → {{Name}} and {% if x %} of the built e-mail, as text; @{{Name}} of Blade does the same.
 *
 * Attribute values: "text" is a string of the template (trusted), {{ $x }} inside it is data; :name="$expr" is a PHP
 * expression, :$name is short for :name="$name"; a name without a value is true; {{ $attributes }} and {{ ...$props }}
 * give the props of a bag or an array; @class([...]) is the class.
 *
 * A tag is a component when its name starts with a capital and has a small letter: <Button>, <Ui:Alert>. Comments, {{ }},
 * the arguments of the directives, @php, @verbatim and <?php ?> are left to Blade as they are.
 *
 * @internal
 */
final class ComponentPreCompiler
{
    private const SLOT = 'Slot';
    private const ROW = 'Row';
    private const COLUMN = 'Column';

    /** The variable of the content of a component in its template */
    public const DEFAULT_SLOT = 'slot';

    /** With a small letter: <TABLE> of old HTML is no component */
    private const NAME = '(?=[\w:]*[a-z])[A-Z]\w*(?::[A-Z]\w*)*(?=[\s\/>])';

    /** The directives with an @end… of their own that may leave out what is inside */
    private const CONTROL = ['if', 'unless', 'isset', 'empty', 'foreach', 'for', 'while', 'forelse', 'switch', 'can', 'cannot', 'canany', 'env', 'error'];

    /** The ones that take no arguments */
    private const CONTROL_ALONE = ['auth', 'guest', 'production', 'once'];

    private string $input = '';

    private int $position = 0;

    /**
     * The open tags, the innermost last; the first one is the template itself.
     *
     * @var non-empty-list<array{name: string, slot: ?string, output: string, slots: array<string, string>, attributes: list<array{?string, string, ?string}>, control: int, widths: list<?string>, dynamic: bool, newLines: int, place: string}>
     */
    private array $stack = [self::TEMPLATE];

    private const TEMPLATE = ['name' => '', 'slot' => null, 'output' => '', 'slots' => [], 'attributes' => [], 'control' => 0, 'widths' => [], 'dynamic' => false, 'newLines' => 0, 'place' => ''];

    /** @var list<string> the directives open at the position */
    private array $control = [];

    /**
     * @throws TemplateSyntaxException
     */
    public function compile(string $template): string
    {
        $this->input = str_replace(["\r\n", "\r"], "\n", $template);
        $this->position = 0;
        $this->stack = [self::TEMPLATE];
        $this->control = [];

        $length = \strlen($this->input);
        while ($this->position < $length) {
            // The text up to the next character that may start something
            $text = strcspn($this->input, '<{@[', $this->position);
            if ($text > 0) {
                $this->write($this->take($text));
                continue;
            }
            $this->write($this->next());
        }

        $open = $this->top();
        if ('' !== $open['name']) {
            throw $this->error(\sprintf('<%s> is not closed', $open['name']));
        }

        return $open['output'];
    }

    private function next(): string
    {
        if (null !== $this->match('/\{\{--.*?(?:--\}\}|\z)/sA', $comment)) {
            // Its lines stay, for the lines of the errors
            return str_repeat("\n", substr_count($comment[0], "\n"));
        }
        if (null !== $this->match('/@verbatim\b.*?@endverbatim\b/sA', $block)) {
            return $block[0];
        }
        if (null !== $this->match('/<\?(?:php\b|=).*?(?:\?>|\z)|@php\b(?!\s*\().*?@endphp\b/sA', $block)) {
            return $this->dynamic($block[0]);
        }
        // @{{ Name }}, @{!! x !!}, @@if: written as they are, without the first @
        if (null !== $this->match('/@(?:\{\{.*?\}\}|\{!!.*?!!\}|@\w+)/sA', $escaped)) {
            return $escaped[0];
        }
        if (null !== $this->match('/\{\{.*?\}\}|\{!!.*?!!\}/sA', $echo)) {
            return $this->dynamic($echo[0]);
        }
        if ('@' === $this->input[$this->position]) {
            return $this->directive();
        }
        if (null !== ($substitution = $this->substitution())) {
            // PHP eats the line break right after its closing tag
            return '<?php echo '.self::literal($substitution).("\n" === ($this->input[$this->position] ?? '') ? ', "\n"' : '').'; ?>';
        }
        if ('<' === $this->input[$this->position]) {
            if (null !== $this->match('/<\/('.self::NAME.')\s*>/A', $tag)) {
                return $this->close($tag[1]);
            }
            if (1 === preg_match('/<('.self::NAME.')/A', $this->input, $tag, 0, $this->position)) {
                $start = $this->position;
                $this->position += \strlen($tag[0]);

                return $this->open($tag[1], $start);
            }
            if ('' !== $this->top()['name'] && 1 === preg_match('/<x-slot\b/A', $this->input, $tag, 0, $this->position)) {
                throw $this->error(\sprintf('A slot of <%s> is <Slot name="footer">, not <x-slot>', $this->top()['name']));
            }
        }

        return $this->take(1);
    }

    /**
     * @param int $tag where it starts
     */
    private function open(string $name, int $tag): string
    {
        $start = $this->position;
        $attributes = $this->attributes($name);
        $newLines = substr_count(substr($this->input, $start, $this->position - $start), "\n");
        $selfClosing = null !== $this->match('/\/>/A');
        if (!$selfClosing) {
            ++$this->position;
        }

        if (self::SLOT === $name) {
            return $this->openSlot($attributes, $selfClosing);
        }

        $parent = \count($this->stack) - 1;
        if (self::COLUMN === $name && self::ROW === $this->stack[$parent]['name']) {
            $this->stack[$parent]['widths'][] = self::staticClass($attributes);
        }
        $frame = [...self::TEMPLATE, 'name' => $name, 'attributes' => $attributes, 'control' => \count($this->control), 'newLines' => $newLines, 'place' => TagTrace::id($this->input, $tag)];
        if ($selfClosing) {
            return $this->call($frame);
        }
        $this->stack[] = $frame;

        return '';
    }

    /**
     * @param list<array{?string, string, ?string}> $attributes
     */
    private function openSlot(array $attributes, bool $selfClosing): string
    {
        $component = $this->top();
        if ('' === $component['name'] || null !== $component['slot']) {
            throw $this->error('<Slot> must be right inside a component');
        }
        $name = 1 === \count($attributes) && 'name' === $attributes[0][0] ? $attributes[0][2] : null;
        if (null === $name || 1 !== preg_match('/^[a-zA-Z][\w-]*$/', $name) || self::DEFAULT_SLOT === $name) {
            throw $this->error('<Slot> takes a name, the variable of the template of the component: <Slot name="footer">');
        }
        if ($selfClosing) {
            throw $this->error(\sprintf('<Slot name="%s"> has no content: leave it out', $name));
        }
        if (\count($this->control) !== $component['control']) {
            throw $this->error(\sprintf('<Slot name="%1$s"> is inside a @%2$s: put the @%2$s inside the slot', $name, $this->control[\count($this->control) - 1]));
        }
        $this->stack[] = [...self::TEMPLATE, 'name' => self::SLOT, 'slot' => Str::camel($name), 'control' => \count($this->control)];

        return '';
    }

    private function close(string $name): string
    {
        $frame = $this->top();
        if ($frame['name'] !== $name) {
            throw $this->error('' === $frame['name'] ? \sprintf('</%s> closes nothing', $name) : \sprintf('</%s> is found where </%s> is expected', $name, $frame['name']));
        }
        if (\count($this->control) !== $frame['control']) {
            throw $this->error(\sprintf('<%s> is opened and closed in different directives: both are inside one @if, or both outside', $name));
        }
        array_pop($this->stack);

        if (null !== $frame['slot']) {
            $this->stack[\count($this->stack) - 1]['slots'][$frame['slot']] = $frame['output'];

            return '';
        }
        if (self::ROW === $name && [] !== $frame['widths'] && !$frame['dynamic'] && !\in_array(null, $frame['widths'], true) && !self::has($frame['attributes'], null, 'columns')) {
            $frame['attributes'][] = ['columns', (string) \count($frame['widths']), null];
            if (!self::has($frame['attributes'], 'widths')) {
                $frame['attributes'][] = ['widths', '['.implode(', ', array_map(static fn (?string $class): string => self::literal('class:'.$class), $frame['widths'])).']', null];
            }
        }

        return $this->call($frame);
    }

    /**
     * @param array{name: string, output: string, slots: array<string, string>, attributes: list<array{?string, string, ?string}>, newLines: int, place: string, ...} $frame
     */
    private function call(array $frame): string
    {
        $slots = '' !== trim($frame['output']) ? [self::DEFAULT_SLOT => $frame['output']] : [];
        $closures = [];
        foreach ([...$slots, ...$frame['slots']] as $name => $content) {
            $closures[] = self::literal($name).' => static function (array $__scope): void { extract($__scope); unset($__scope); ?>'.$content.'<?php }';
        }
        $props = array_map(
            static fn (array $attribute): string => null === $attribute[0] ? '...$__letterpress->spread('.$attribute[1].')' : self::literal($attribute[0]).' => '.$attribute[1],
            $frame['attributes'],
        );

        return '<?php echo $__letterpress->component('.self::literal($frame['name']).', ['.implode(', ', $props).']'.str_repeat("\n", $frame['newLines'])
            .', ['.implode(', ', $closures).'], '.([] !== $closures ? 'get_defined_vars()' : '[]').', '.self::literal($frame['place']).')'
            .("\n" === ($this->input[$this->position] ?? '') ? ', "\n"' : '').'; ?>';
    }

    /**
     * The attributes up to the end of the tag.
     *
     * @return list<array{?string, string, ?string}> name, null for the props of an array; PHP expression; the text of a static value
     */
    private function attributes(string $tag): array
    {
        $attributes = [];
        while (true) {
            $this->match('/(?:\s+|\{\{--.*?--\}\})+/sA');
            if ($this->position >= \strlen($this->input)) {
                throw $this->error(\sprintf('The tag <%s is not closed', $tag));
            }
            if (1 === preg_match('/\/?>/A', $this->input, $end, 0, $this->position)) {
                return $attributes;
            }
            $attribute = $this->attribute($tag);
            if ('class' === $attribute[0] && self::has($attributes, 'class')) {
                throw $this->error(\sprintf('<%s> has two classes: put all of them into one @class([...])', $tag));
            }
            $attributes[] = $attribute;
        }
    }

    /**
     * @return array{?string, string, ?string}
     */
    private function attribute(string $tag): array
    {
        // {{ $attributes->merge([...]) }}, {{ ...$props }}
        if (null !== $this->match('/\{\{\s*(?:\.\.\.)?(.+?)\s*\}\}/sA', $spread)) {
            return [null, $spread[1], null];
        }
        if (null !== $this->match('/@class\s*(?=\()/A')) {
            return ['class', $this->arguments() ?? throw $this->error('@class( is not closed'), null];
        }
        if (null !== $this->match('/@(\w+)/A', $directive)) {
            throw $this->error(\sprintf('@%1$s inside the tag <%2$s>: a prop takes an expression, :name="$condition ? \'a\' : \'b\'"', $directive[1], $tag));
        }
        if (null !== $this->match('/:\$(\w+)(?=[\s\/>])/A', $short)) {
            return [$short[1], '$'.$short[1], null];
        }
        if (null === $this->match('/[^\s=>"\'\/{]+/A', $match)) {
            throw $this->error(\sprintf('Unexpected "%s" inside the tag <%s>', $this->input[$this->position], $tag));
        }
        $name = $match[0];
        $expression = str_starts_with($name, ':') && !str_starts_with($name, '::');
        $prop = $expression ? substr($name, 1) : $name;

        if (null === $this->match('/\s*=\s*/A')) {
            if ($expression) {
                throw $this->error(\sprintf('%s requires a PHP expression: %1$s="$value"', $name));
            }

            return [$name, 'true', null];
        }
        // A quote inside {{ }} does not end the value
        if (null === $this->match('/"((?:\{\{.*?\}\}|\{!!.*?!!\}|[^"])*)"|\'((?:\{\{.*?\}\}|\{!!.*?!!\}|[^\'])*)\'/sA', $quoted)) {
            throw $this->error(\sprintf('The value of "%s" must be in quotes: %s="text", or :%s="$value" for an expression', $name, $prop, $prop));
        }
        $value = $quoted[2] ?? $quoted[1];
        if ($expression) {
            if ('' === trim($value)) {
                throw $this->error(\sprintf('%s requires a PHP expression: %1$s="$value"', $name));
            }

            return [$prop, '('.$value.')', null];
        }

        return $this->text($prop, $value);
    }

    /**
     * A static value with {{ $x }} and [[Name]] inside.
     *
     * @return array{string, string, ?string}
     */
    private function text(string $name, string $value): array
    {
        $outer = [$this->input, $this->position];
        $this->input = $value;
        $this->position = 0;
        $parts = [];
        $text = '';
        while ($this->position < \strlen($value)) {
            if (null !== $this->match('/@(\{\{.*?\}\})/sA', $escaped)) {
                $text .= $escaped[1];
            } elseif (null !== $this->match('/\{\{--.*?--\}\}/sA')) {
                continue;
            } elseif (null !== $this->match('/\{\{(.*?)\}\}|\{!!(.*?)!!\}/sA', $echo)) {
                if ('' !== $text) {
                    $parts[] = self::trusted($text);
                }
                $text = '';
                $parts[] = '('.trim($echo[2] ?? $echo[1]).')';
            } else {
                $text .= $this->substitution() ?? $this->take(1);
            }
        }
        [$this->input, $this->position] = $outer;

        if ([] === $parts) {
            return [$name, self::trusted($text), $text];
        }
        if ('' !== $text) {
            $parts[] = self::trusted($text);
        }

        return [$name, '$__letterpress->concat('.implode(', ', $parts).')', null];
    }

    /**
     * [[Name]] → {{Name}}, [[A|[[B]]]] too; [% if x %] → {% if x %}. Null when there is none here.
     */
    private function substitution(): ?string
    {
        if (null !== $this->match('/\[%(.*?)%\]/sA', $block)) {
            return '{%'.$block[1].'%}';
        }
        if (null !== $this->match('/\[\[(?:[^\[\]]|(?R))*\]\]/A', $variable)) {
            return strtr($variable[0], ['[[' => '{{', ']]' => '}}']);
        }

        return null;
    }

    /**
     * A directive with its arguments, their tags are no components. Not the @ of an address.
     */
    private function directive(): string
    {
        if ($this->position > 0 && 1 === preg_match('/\w/', $this->input[$this->position - 1])
            || null === $this->match('/@(\w+)/A', $directive)) {
            return $this->take(1);
        }
        $name = $directive[1];
        $code = $directive[0];
        $spaces = strspn($this->input, " \t", $this->position);
        $arguments = null;
        if ('(' === ($this->input[$this->position + $spaces] ?? '')) {
            $start = $this->position;
            $this->position += $spaces;
            $arguments = $this->arguments();
            $this->position = null === $arguments ? $start : $this->position;
            $code .= null === $arguments ? '' : ' '.$arguments;
        }

        if (null !== $arguments && \in_array($name, self::CONTROL, true) || \in_array($name, self::CONTROL_ALONE, true)) {
            $this->control[] = $name;
        } elseif (str_starts_with($name, 'end') && substr($name, 3) === ($this->control[\count($this->control) - 1] ?? null)) {
            array_pop($this->control);
        }

        return $this->dynamic($code);
    }

    /**
     * (...) at the position, by the brackets outside of the strings; null when they are not closed.
     */
    private function arguments(): ?string
    {
        $start = $this->position;
        $depth = 0;
        $length = \strlen($this->input);
        for ($i = $start; $i < $length; ++$i) {
            $char = $this->input[$i];
            if ('"' === $char || "'" === $char) {
                for (++$i; $i < $length && $this->input[$i] !== $char; ++$i) {
                    $i += '\\' === $this->input[$i] ? 1 : 0;
                }
            } elseif ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && 0 === --$depth) {
                $this->position = $i + 1;

                return substr($this->input, $start, $this->position - $start);
            }
        }

        return null;
    }

    /**
     * What is right inside a Row besides its columns: it counts them when it is rendered.
     */
    private function dynamic(string $code): string
    {
        $this->stack[\count($this->stack) - 1]['dynamic'] = true;

        return $code;
    }

    private function write(string $code): void
    {
        $this->stack[\count($this->stack) - 1]['output'] .= $code;
    }

    /**
     * @return array{name: string, slot: ?string, output: string, slots: array<string, string>, attributes: list<array{?string, string, ?string}>, control: int, widths: list<?string>, dynamic: bool, newLines: int, place: string}
     */
    private function top(): array
    {
        return $this->stack[\count($this->stack) - 1];
    }

    private function take(int $length): string
    {
        $text = substr($this->input, $this->position, $length);
        $this->position += $length;

        return $text;
    }

    /**
     * Moves after the pattern when it is at the position.
     *
     * @param array<string>|null $match
     *
     * @param-out array<string> $match
     */
    private function match(string $pattern, ?array &$match = null): ?true
    {
        if (1 !== preg_match($pattern, $this->input, $match, 0, $this->position)) {
            return null;
        }
        $this->position += \strlen($match[0]);

        return true;
    }

    /**
     * @param list<array{?string, string, ?string}> $attributes
     */
    private static function has(array $attributes, ?string ...$names): bool
    {
        return [] !== array_filter($attributes, static fn (array $attribute): bool => \in_array($attribute[0], $names, true));
    }

    /**
     * The class of a column: '' without one, null when it is known only when it is rendered.
     *
     * @param list<array{?string, string, ?string}> $attributes
     */
    private static function staticClass(array $attributes): ?string
    {
        foreach ($attributes as [$name, , $text]) {
            if (null === $name || 'class' === $name) {
                return null === $text ? null : trim($text);
            }
        }

        return '';
    }

    private static function trusted(string $text): string
    {
        return '$__letterpress->trust('.self::literal($text).')';
    }

    private static function literal(string $text): string
    {
        return "'".strtr($text, ['\\' => '\\\\', "'" => "\\'"])."'";
    }

    private function error(string $message): TemplateSyntaxException
    {
        return new TemplateSyntaxException(\sprintf('%s, line %d', $message, 1 + substr_count(substr($this->input, 0, $this->position), "\n")));
    }
}
