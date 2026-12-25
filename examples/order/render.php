<?php

/**
 * php examples/order/render.php
 */

declare(strict_types=1);

use Typefoundry\Letterpress\Blade\EmailRendererBuilder;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$renderer = EmailRendererBuilder::create()
    ->addTemplatePath(__DIR__.'/views')
    ->setCacheDirectory(sys_get_temp_dir().'/letterpress-blade-example')
    ->build();

$email = $renderer->renderHtmlAndText('order', [
    'items' => ['Phone case' => 15.0, 'Cable' => 9.5],
    'url' => 'https://example.com/orders/1',
]);

foreach ($email->warnings as $warning) {
    echo $warning, "\n";
}
@mkdir(__DIR__.'/dist');
file_put_contents(__DIR__.'/dist/order.html', $email->html);
file_put_contents(__DIR__.'/dist/order.txt', $email->text);
echo 'Saved: '.__DIR__."/dist/order.html\n";
