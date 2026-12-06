<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\Api\Client;
use Flarum\Forum\Content\User;
use Flarum\Frontend\Document;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Local\Ext\Common\ApiError;
use Psr\Http\Message\ServerRequestInterface;

final class ProfileTabContent extends User
{
    public function __construct(Client $api, UrlGenerator $url, private readonly Profiles $profiles)
    {
        parent::__construct($api, $url);
    }

    public function __invoke(Document $document, ServerRequestInterface $request): Document
    {
        $viewer = RequestUtil::getActor($request);
        $viewer->assertCan('viewForum');
        $document = parent::__invoke($document, $request);
        $user = $document->payload['apiDocument']->data;
        $tabId = $request->getQueryParams()['tabId'];
        try {
            $this->profiles->assertTabVisible($viewer, (int) $user->id, $tabId);
        } catch (ApiError $error) {
            if ($error->status !== 404) {
                throw $error;
            }
            throw new ModelNotFoundException();
        }
        $document->canonicalUrl = $this->url->to('forum')->route('ext.profile.tab', ['username' => $user->attributes->slug, 'tabId' => $tabId]);

        return $document;
    }
}
