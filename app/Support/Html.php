<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/** Sanitise admin-authored rich text (product descriptions, blog posts) so it is safe to render on the storefront. */
class Html
{
    public static function clean(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'p,br,strong,b,em,i,u,s,ul,ol,li,h2,h3,h4,blockquote,hr,span,a[href|title],img[src|alt|width|height],table,thead,tbody,tr,th,td,figure,figcaption');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('HTML.Nofollow', true);
        $config->set('Cache.DefinitionImpl', null);   // no cache dir needed
        return (new HTMLPurifier($config))->purify($html);
    }
}
