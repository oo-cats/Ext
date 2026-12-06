<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Http\UrlGenerator;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Configurator\Items\Regexp;
use s9e\TextFormatter\Parser\Tag;

final readonly class AttachmentMarkup
{
    public function __construct(private UrlGenerator $url) {}

    public function __invoke(Configurator $config): void
    {
        $config->Litedown;
        foreach (['IMG' => ['src', Kind::Image], 'URL' => ['url', Kind::Document]] as $name => [$attribute, $kind]) {
            $tag = $config->tags[$name];
            $stored = $tag->attributes->add('extattachment');
            $stored->required = false;
            $stored->filterChain->append('#regexp')->setRegexp('/^[a-f0-9]{32}$/D');

            $tag->filterChain->prepend([self::class, 'useAttachment'])
                ->addParameterByValue($attribute)
                ->addParameterByValue(new Regexp('/^attachment:([a-f0-9]{32})$/D'))
                ->addParameterByValue($this->url->to('api')->path('ext/attachments/'.$kind->segment().'/'))
                ->setJS('(function (tag, attribute, pattern, base) {
                    const source = tag.getAttribute(attribute);
                    const match = source && pattern.exec(source);
                    if (match) {
                        tag.setAttribute("extattachment", match[1]);
                        tag.setAttribute(attribute, base + match[1]);
                    }
                })');

            $template = $tag->template->asDOM();
            foreach ($template->getElementsByTagName($kind === Kind::Image ? 'img' : 'a') as $element) {
                $attachment = $element->prependXslIf('@extattachment');
                if ($kind === Kind::Image) {
                    $attachment->appendXslAttribute('loading', 'lazy');
                    $attachment->appendXslAttribute('decoding', 'async');
                } else {
                    $attachment->appendXslAttribute('class', 'ExtAttachments-postDocument');
                }
            }
            $template->saveChanges();
        }
    }

    public static function useAttachment(Tag $tag, string $attribute, string $pattern, string $base): void
    {
        if ($tag->hasAttribute($attribute) && preg_match($pattern, $tag->getAttribute($attribute), $match)) {
            $tag->setAttribute('extattachment', $match[1]);
            $tag->setAttribute($attribute, $base.$match[1]);
        }
    }
}
