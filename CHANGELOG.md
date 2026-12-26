# CHANGELOG

## 1.2.0

-   `EmailRendererBuilder::setMinify()` takes an `HtmlMinifier` too: `new HtmlMinifier(compactAttributes: false)` keeps the classes of
    the components (`lp-*`) and the spaces of `style=""` in the built HTML, the core removes them now to make the e-mail smaller

## 1.1.0

-   The places of the tags in the compiled templates, for the preview (`TagTrace`)

## 1.0.0

-   The package: the components of Letterpress in Blade, `EmailRendererBuilder`. For Laravel, `typefoundry/letterpress-laravel`
