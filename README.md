# Letterpress for Blade

HTML emails of components in Blade: the tags (`<Button>`, `<Section>`), their look in your CSS, the tables and inline
styles Outlook and Gmail need. Without a framework; for Laravel, install
[letterpress-laravel](https://github.com/typefoundry/letterpress-laravel). The core is `typefoundry/letterpress`, the same as for Twig: the same tags
give the same HTML.

> [!WARNING]
> **An independent open source package. Not affiliated with or endorsed by Laravel.**

```bash
composer require typefoundry/letterpress-blade
```

```php
use Typefoundry\Letterpress\Blade\EmailRendererBuilder;

$renderer = EmailRendererBuilder::create()
    ->addTemplatePath(__DIR__.'/views')
    ->setCacheDirectory(__DIR__.'/var/cache/email')
    ->build();

$html = $renderer->render('emails.welcome', ['name' => 'Ann', 'url' => $url]);
```

## Resources

- [Without Laravel](https://typefoundry.github.io/letterpress-blade-docs/#without-laravel): the builder
- [Components](https://typefoundry.github.io/letterpress-blade-docs/components.html): every tag, and the CSS it reads
- [Example](examples/order): `php examples/order/render.php`
- [Changelog](CHANGELOG.md)
