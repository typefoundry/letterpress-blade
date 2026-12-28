# CHANGELOG

## 1.2.8

-   A component made in PHP: `{{ $block }}` prints an object with `#[AsEmailComponent]`, `new Cart($items)`, as its tag
-   The data of a component can be in its constructor, `__construct(public array $items)`: its public arguments are the props
    of the tag

## 1.2.7

-   The rules of the names of the other boxes, `.Section`, `.Column`, `.Row`, `.Container`, `.Body`, `.Background`, take any
    CSS too, as `.Button` in 1.2.6: a `box-shadow`, a font, `letter-spacing` were in no e-mail

## 1.2.6

-   The text styles of a rule `.Button { … }` (`font-family`, `font-size`, `letter-spacing`), on phones too, and
    `.Button:hover` were in no e-mail: they are on the link of the button now, as the ones of a class

## 1.2.5

-   The dark mode in the new Outlook: the light text of a dark theme was on the light page. It drops the rules with
    `:not()`, the background of the page and of `<Code>` had one

## 1.2.4

-   Outlook.com and the Outlook apps dropped the rules of `<style>` after the first `@media`: the minifier wrote `}}`
-   No `bgcolor` of a gradient (`background: linear-gradient(…)`): it is not a color, some clients showed a random one

## 1.2.3

-   A message forwarded in the new Outlook: the text of a `<Button>` with a width went to a second line, the names of the
    columns of `<Table cards>` were shown in every cell, `<MobileOnly>`, `<DarkOnly>`
    and the `darkSrc` of `<Img>` were shown always

## 1.2.2

-   A box with a background and a color of its text that do not change in the dark mode keeps both: the light text of the
    dark mode of the theme was put on the light background
-   The preview warns of a text hard to read in the dark mode: a box with a light background and no color of its text

## 1.2.1

-   A long word or a link written out breaks at the end of the line: it made the whole e-mail wider than the phone
-   A fluid `<Img>` fits the phone in a mail client that drops `<style>`, as the Gmail app with an account of another service
-   The text version: the code keeps its indentation, a link written out is printed once although it has UTM parameters, a
    number or a dash in a cell of its own is on the line of its text

## 1.2.0

-   `EmailRendererBuilder::setMinify()` takes an `HtmlMinifier` too: `new HtmlMinifier(compactAttributes: false)` keeps the classes of
    the components (`lp-*`) and the spaces of `style=""` in the built HTML, the core removes them now to make the e-mail smaller

## 1.1.0

-   The places of the tags in the compiled templates, for the preview (`TagTrace`)

## 1.0.0

-   The package: the components of Letterpress in Blade, `EmailRendererBuilder`. For Laravel, `typefoundry/letterpress-laravel`
