# CHANGELOG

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
