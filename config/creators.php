<?php

use App\Models\AppResource;
use App\Models\BasicHealth;
use App\Models\BasicIslam;
use App\Models\BuySellItem;
use App\Models\BuySellPost;
use App\Models\CommunityPost;
use App\Models\Dowa;
use App\Models\EstablishmentBd;
use App\Models\ExcelTutorial;
use App\Models\Food;
use App\Models\HistoryBd;
use App\Models\Holiday;
use App\Models\Hospital;
use App\Models\Institution;
use App\Models\IntroBd;
use App\Models\LiveChannel;
use App\Models\LiveMatch;
use App\Models\Minister;
use App\Models\NewsHeading;
use App\Models\Person;
use App\Models\Sign;
use App\Models\Sura;
use App\Models\Test;
use App\Models\TourismBd;
use App\Models\YoutubeStream;

return [
    'types' => [
        // আগে থেকে আছে
        'intro-bd'         => IntroBd::class,
        'tourism-bd'       => TourismBd::class,
        'history-bd'       => HistoryBd::class,
        'establishment-bd' => EstablishmentBd::class,
        'people'           => Person::class,
        'apps'             => AppResource::class,
        'holidays'         => Holiday::class,
        'islam-basic'      => BasicIslam::class,
        'islam-dowan'      => Dowa::class,
        'signs'            => Sign::class,

        // নতুন (commentables থেকে)
        'community-post'   => CommunityPost::class,
        'buy-sell-item'    => BuySellItem::class,
        'buy-sell-post'    => BuySellPost::class,
        'minister'         => Minister::class,
        'institution'      => Institution::class,
        'hospital'         => Hospital::class,
        'food'             => Food::class,
        'basic-health'     => BasicHealth::class,
        'sura'             => Sura::class,
        'excel-tutorial'   => ExcelTutorial::class,
        'news-heading'     => NewsHeading::class,
        'live-match'       => LiveMatch::class,
        'live-channel'     => LiveChannel::class,
        'youtube-stream'   => YoutubeStream::class,
        'test'             => Test::class,
    ],

    'cache_ttl'  => 3600, // seconds
    'list_limit' => 50,
];