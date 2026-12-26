<?php

namespace Typefoundry\Letterpress\Blade\Tests;

use Typefoundry\Letterpress\Blade\EmailRendererBuilder;
use Typefoundry\Letterpress\Css\HtmlMinifier;
use Typefoundry\Letterpress\Inspection\Lint\EmailWarning;
use Typefoundry\Letterpress\RenderedEmail;
use Typefoundry\Letterpress\TemplateSyntax;

trait BuildsEmails
{
    private static function builder(): EmailRendererBuilder
    {
        return EmailRendererBuilder::create()->setMinify(new HtmlMinifier(compactAttributes: false))
            ->addTemplatePath(__DIR__.'/views')
            ->setComponentDirectory('emails/components')
            ->setCacheDirectory(sys_get_temp_dir().'/letterpress-blade-tests');
    }

    /**
     * The body of an e-mail in the frame every test needs.
     *
     * @param array<string, mixed> $data
     */
    private static function email(string $body, array $data = [], ?TemplateSyntax $syntax = null): RenderedEmail
    {
        return self::builder()->build()->renderString('<Html><Head title="Test" /><Body><Container>'.$body.'</Container></Body></Html>', $data, $syntax);
    }

    /**
     * @return list<string>
     */
    private static function warnings(RenderedEmail $email): array
    {
        return array_values(array_map(
            static fn (EmailWarning $warning): string => $warning->message,
            array_filter($email->warnings, static fn (EmailWarning $warning): bool => EmailWarning::INFO !== $warning->level),
        ));
    }
}
