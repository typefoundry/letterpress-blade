# Letterpress for Blade

HTML emails of components in Blade: the tags (`<Button>`, `<Section>`), their look in your CSS, the tables and inline
styles Outlook and Gmail need. Without a framework; for Laravel, install
[letterpress-laravel](../letterpress-laravel). The core is `typefoundry/letterpress`, the same as for Twig: the same tags
give the same HTML.

> [!WARNING]
> **An independent open source package. Not affiliated with or endorsed by Laravel.** It is not published on Packagist:
> install it from a local path repository.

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

- [Without Laravel](../letterpress-blade-docs/index.md#without-laravel): the builder
- [Components](../letterpress-blade-docs/components.md): every tag, and the CSS it reads
- [Example](examples/order): `php examples/order/render.php`
- [Changelog](CHANGELOG.md)
