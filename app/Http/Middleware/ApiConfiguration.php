<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Fresns\WebsiteEngine\Http\Middleware;

use App\Helpers\ConfigHelper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;

class ApiConfiguration
{
    public function handle(Request $request, Closure $next)
    {
        // The language of the visitor is part of the cache keys, so it has to be set before any data is requested.
        $langTag = ConfigHelper::fresnsConfigDefaultLangTag();

        $languageStatus = ConfigHelper::fresnsConfigByItemKey('language_status');
        $cookieLangTag = Cookie::get('fresns_lang_tag');

        if ($languageStatus && $cookieLangTag && in_array($cookieLangTag, ConfigHelper::fresnsConfigLangTags())) {
            $langTag = $cookieLangTag;
        }

        App::setLocale($langTag);

        return $next($request);
    }
}
