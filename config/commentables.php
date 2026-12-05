<?php

return [
    'max_depth' => 3,          // 0 = root, max 3 level reply
    'max_length' => 1000,
    'edit_window_minutes' => null, // null = jokhon khushi edit; 30 dile 30 min-er moddhe

    // Key shudhu underscore; dash (community-post) automatically normalize hoy
    'map' => [
        'community_post'   => \App\Models\CommunityPost::class,
        'community_answer' => \App\Models\CommunityAnswer::class,
        'buy_sell_item'    => \App\Models\BuySellItem::class,
        'buy_sell_post'    => \App\Models\BuySellPost::class,
        'person'           => \App\Models\Person::class,
        'minister'         => \App\Models\Minister::class,
        'institution'      => \App\Models\Institution::class,
        'hospital'         => \App\Models\Hospital::class,
        'tourism_bd'       => \App\Models\TourismBd::class,
        'history_bd'       => \App\Models\HistoryBd::class,
        'establishment_bd' => \App\Models\EstablishmentBd::class,
        'food'             => \App\Models\Food::class,
        'basic_health'     => \App\Models\BasicHealth::class,
        'basic_islam'      => \App\Models\BasicIslam::class,
        'dowa'             => \App\Models\Dowa::class,
        'sura'             => \App\Models\Sura::class,
        'excel_tutorial'   => \App\Models\ExcelTutorial::class,
        'news_heading'     => \App\Models\NewsHeading::class,
        'live_match'       => \App\Models\LiveMatch::class,
        'live_channel'     => \App\Models\LiveChannel::class,
        'youtube_stream'   => \App\Models\YoutubeStream::class,
        'test'             => \App\Models\Test::class,
        'holiday'          => \App\Models\Holiday::class,
        'intro_bd' => \App\Models\IntroBd::class,
        'sign'     => \App\Models\Sign::class,
    ],
];