<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Configurator\Items\Regexp;
use s9e\TextFormatter\Parser;
use s9e\TextFormatter\Parser\Tag;

final class ImageLayout
{
    private const PIXELS = '(?:[1-9][0-9]{0,2}|[1-3][0-9]{3}|40[0-8][0-9]|409[0-6])px';
    private const RULES = [
        'width' => '/^(?:auto|'.self::PIXELS.'|(?:[1-9][0-9]?|100)%)$/D',
        'height' => '/^(?:auto|'.self::PIXELS.')$/D',
        'align' => '/^(?:left|center|right)$/D',
        'float' => '/^(?:left|right|none)$/D',
        'fit' => '/^(?:contain|cover)$/D',
    ];

    public static function configure(Configurator $config): void
    {
        // Load Markdown before editing its image tag, regardless of extender order.
        $config->Litedown;
        $tag = $config->tags['IMG'];
        $rules = array_map(static fn (string $pattern) => new Regexp($pattern), self::RULES);
        foreach ($rules as $name => $rule) {
            $attribute = $tag->attributes->add('ext'.$name);
            $attribute->required = false;
            $attribute->filterChain->append('#regexp')->setRegexp($rule);
        }
        $tag->filterChain->append([self::class, 'readLayout'])
            ->addParameterByName('parser')
            ->addParameterByName('text')
            ->addParameterByValue(new Regexp('/^[ \t]*\{([a-z0-9% =\t]{1,120})\}/'))
            ->addParameterByValue($rules)
            ->setJS(file_get_contents(__DIR__.'/../js/format-image.js'));

        $template = $tag->template->asDOM();
        foreach ($template->getElementsByTagName('img') as $image) {
            $layout = $image->prependXslIf('@extwidth or @extheight or @extalign or @extfloat or @extfit');
            $layout->appendXslAttribute('class', 'ExtPosts-image');
            foreach (['align', 'float', 'fit'] as $name) {
                $layout->appendXslIf('@ext'.$name)->appendXslAttribute('data-image-'.$name)->appendXslValueOf('@ext'.$name);
            }
            $dimensions = $layout->appendXslIf('contains(@extwidth, "px") and contains(@extheight, "px")');
            foreach (['width', 'height'] as $axis) {
                $dimensions->appendXslAttribute($axis)->appendXslValueOf('substring-before(@ext'.$axis.', "px")');
            }
            $style = $layout->appendXslIf('@extwidth or @extheight')->appendXslAttribute('style');
            foreach (['width', 'height'] as $axis) {
                $dimension = $style->appendXslIf('@ext'.$axis, '--ext-post-image-'.$axis.':');
                $dimension->appendXslValueOf('@ext'.$axis);
                $dimension->appendChild($template->createTextNode(';'));
            }
        }
        $template->saveChanges();
    }

    public static function readLayout(Tag $tag, Parser $parser, string $text, string $suffix, array $rules): void
    {
        $end = $tag->getEndTag();
        if ($end === null || substr($text, $tag->getPos(), 2) !== '![') {
            return;
        }
        $offset = $end->getPos() + $end->getLen();
        if (!preg_match($suffix, substr($text, $offset, 160), $match)) {
            return;
        }
        $options = preg_split('/[ \t]+/', trim($match[1], " \t"), flags: PREG_SPLIT_NO_EMPTY);
        $layout = [];
        foreach ($options as $option) {
            [$name, $value] = array_pad(explode('=', $option, 2), 2, '');
            if (($name === 'width' || $name === 'height') && ctype_digit($value)) {
                $value .= 'px';
            }
            if (!isset($rules[$name]) || isset($layout[$name]) || !preg_match($rules[$name], $value)) {
                return;
            }
            $layout[$name] = $value;
        }
        if ($layout === []) {
            return;
        }
        foreach ($layout as $name => $value) {
            $tag->setAttribute('ext'.$name, $value);
        }
        $tag->cascadeInvalidationTo($parser->addIgnoreTag($offset, strlen($match[0])));
    }
}
