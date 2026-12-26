<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Fresns\WebsiteEngine\Helpers;

use App\Helpers\AppHelper;
use App\Helpers\CacheHelper;
use App\Helpers\ConfigHelper;
use App\Helpers\SignHelper;
use App\Models\SessionKey;
use Fresns\WebsiteEngine\Exceptions\ErrorException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class HttpHelper
{
    public static function concurrentRequests(array $requests): array
    {
        // $requests = [
        //     [
        //         'name' => 'detail',
        //         'method' => 'GET',
        //         'path' => '/api/fresns/v1/comment/cid/detail',
        //         'params' => ['query' => 'value1']
        //     ],
        //     [
        //         'name' => 'list',
        //         'method' => 'GET',
        //         'path' => '/api/fresns/v1/comment/list',
        //         'params' => ['data' => 'value2'],
        //         'optional' => true, // a failure returns an empty list instead of an exception
        //     ],
        // ];

        $isLocal = is_local_api();

        $responses = $isLocal ? [] : self::poolRequests($requests);

        $results = [];
        foreach ($requests as $key => $request) {
            try {
                $result = $isLocal
                    ? self::request($request['method'], $request['path'], $request['params'] ?? [])
                    : self::getResult($responses[$key] ?? null);

                $result = self::checkResult($result);
            } catch (ErrorException $e) {
                if (! ($request['optional'] ?? false)) {
                    throw $e;
                }

                $result = DataHelper::getApiDataTemplate();
            }

            $name = $request['name'];

            $results[$name] = $result;
        }

        return $results;
    }

    private static function poolRequests(array $requests): array
    {
        $baseUrl = self::getBaseUrl();
        $headers = self::getHeaders();

        return Http::pool(function (Pool $pool) use ($baseUrl, $headers, $requests) {
            $poolRequests = [];
            foreach ($requests as $request) {
                $method = strtolower($request['method']);
                $apiUrl = $baseUrl.$request['path'];
                $params = $request['params'] ?? [];

                $poolRequests[] = $pool->withHeaders($headers)->$method($apiUrl, $params);
            }

            return $poolRequests;
        });
    }

    public static function get(string $endpointPath, ?array $parameters = [], bool $withUser = true): array
    {
        return self::sendRequest('get', $endpointPath, $parameters, $withUser);
    }

    public static function post(string $endpointPath, array $parameters = []): array
    {
        return self::sendRequest('post', $endpointPath, $parameters);
    }

    public static function put(string $endpointPath, array $parameters = []): array
    {
        return self::sendRequest('put', $endpointPath, $parameters);
    }

    public static function patch(string $endpointPath, array $parameters = []): array
    {
        return self::sendRequest('patch', $endpointPath, $parameters);
    }

    public static function delete(string $endpointPath, array $parameters = []): array
    {
        return self::sendRequest('delete', $endpointPath, $parameters);
    }

    // Request the API and return its result, whatever the result code is.
    // Local mode runs the API of the main program in the current process, only remote mode uses HTTP.
    public static function request(string $method, string $endpointPath, ?array $parameters = [], array $files = [], bool $withUser = true): array
    {
        $method = strtolower($method);
        $parameters = $parameters ?? [];

        $headers = self::getHeaders($withUser);

        // Only the API routes, visitors can choose the path and other routes would share the session of the web page
        if (is_local_api() && Str::startsWith($endpointPath, '/api/fresns/')) {
            return self::localRequest($method, $endpointPath, $parameters, $files, $headers);
        }

        $client = Http::withHeaders($headers);
        foreach ($files as $name => $file) {
            $client->attach($name, fopen($file->getPathname(), 'r'), $file->getClientOriginalName(), [
                'Content-Type' => $file->getMimeType(),
            ]);
        }

        try {
            $response = $client->$method(self::getBaseUrl().$endpointPath, $parameters);
        } catch (ConnectionException $e) {
            throw new ErrorException('Operation failed, please try again', 30008, $e);
        }

        return self::getResult($response);
    }

    private static function sendRequest(string $method, string $endpointPath, ?array $parameters = [], bool $withUser = true): array
    {
        $result = self::request($method, $endpointPath, $parameters, [], $withUser);

        return self::checkResult($result);
    }

    // Dispatch the API route directly. The route middleware still verifies the signature, the tokens and the site mode.
    private static function localRequest(string $method, string $endpointPath, array $parameters, array $files, array $headers): array
    {
        $app = app();
        $webRequest = $app->make('request');
        $webLocale = App::getLocale();

        // same value types as a query string
        if ($method == 'get') {
            parse_str(http_build_query($parameters), $parameters);
        }

        $url = $webRequest->getSchemeAndHttpHost().$webRequest->getBaseUrl().$endpointPath;

        try {
            $apiRequest = Request::create($url, strtoupper($method), $parameters, [], $files, [
                'REMOTE_ADDR' => $webRequest->ip(),
                'SCRIPT_NAME' => $webRequest->server('SCRIPT_NAME', ''),
                'SCRIPT_FILENAME' => $webRequest->server('SCRIPT_FILENAME', ''),
                'HTTP_USER_AGENT' => $webRequest->userAgent(),
            ]);

            foreach ($headers as $name => $value) {
                $apiRequest->headers->set($name, $value);
            }

            // The API reads its headers and pagination from the global request
            self::setGlobalRequest($apiRequest);

            // The clone keeps the current route of the web page
            $response = (clone $app->make('router'))->dispatch($apiRequest);
        } catch (HttpExceptionInterface|RequestExceptionInterface $e) {
            throw new ErrorException('Operation failed, please try again', 30008, $e);
        } finally {
            self::setGlobalRequest($webRequest);

            App::setLocale($webLocale);
        }

        return self::parseResult($response->getStatusCode(), json_decode((string) $response->getContent(), true));
    }

    private static function setGlobalRequest(Request $request): void
    {
        app()->instance('request', $request);

        Facade::clearResolvedInstance('request');
    }

    // A request pool returns connection failures as exception objects, so $response is not always a response
    private static function getResult(mixed $response): array
    {
        if (! $response instanceof Response) {
            throw new ErrorException('Operation failed, please try again', 30008);
        }

        return self::parseResult($response->status(), $response->json());
    }

    private static function parseResult(int $status, mixed $result): array
    {
        if ($status != 200 || ! is_array($result) || ! isset($result['code'])) {
            throw new ErrorException('Operation failed, please try again', 30008);
        }

        return $result;
    }

    private static function checkResult(array $result): array
    {
        if ($result['code'] != 0) {
            throw new ErrorException($result['message'] ?? '', (int) $result['code']);
        }

        return $result;
    }

    public static function getBaseUrl(): string
    {
        $baseUrl = config('app.url');

        if (is_remote_api()) {
            $baseUrl = ConfigHelper::fresnsConfigByItemKey('website_engine_api_host');
        }

        return $baseUrl;
    }

    public static function getHeaders(bool $withUser = true): array
    {
        $cacheKey = 'fresns_web_api_key';
        $cacheTags = ['fresnsWeb', 'fresnsWebConfigs'];

        $keyConfig = CacheHelper::get($cacheKey, $cacheTags);

        if (empty($keyConfig)) {
            $apiConfigs = ConfigHelper::fresnsConfigByItemKeys([
                'website_engine_key_id',
                'website_engine_api_type',
                'website_engine_api_app_id',
                'website_engine_api_app_key',
            ]);

            $keyInfo = SessionKey::find($apiConfigs['website_engine_key_id']);

            $keyConfig = match ($apiConfigs['website_engine_api_type']) {
                'local' => [
                    'platformId' => $keyInfo?->platform_id,
                    'appId' => $keyInfo?->app_id,
                    'appKey' => $keyInfo?->app_key,
                ],
                'remote' => [
                    'platformId' => SessionKey::PLATFORM_WEB_RESPONSIVE,
                    'appId' => $apiConfigs['website_engine_api_app_id'],
                    'appKey' => $apiConfigs['website_engine_api_app_key'],
                ],
                default => [
                    'platformId' => SessionKey::PLATFORM_WEB_RESPONSIVE,
                    'appId' => null,
                    'appKey' => null,
                ],
            };

            CacheHelper::put($keyConfig, $cacheKey, $cacheTags);
        }

        // headers
        $headers = [
            'Accept' => 'application/json',
            'X-Fresns-App-Id' => $keyConfig['appId'],
            'X-Fresns-Client-Platform-Id' => $keyConfig['platformId'],
            'X-Fresns-Client-Version' => fs_theme('version'),
            'X-Fresns-Client-Device-Info' => base64_encode(json_encode(AppHelper::getDeviceInfo())),
            'X-Fresns-Client-Timezone' => Cookie::get('fresns_timezone'),
            'X-Fresns-Client-Lang-Tag' => fs_theme('lang'),
            'X-Fresns-Client-Content-Format' => null,
            'X-Fresns-Aid' => Cookie::get('fresns_aid'),
            'X-Fresns-Aid-Token' => Cookie::get('fresns_aid_token'),
            'X-Fresns-Uid' => $withUser ? Cookie::get('fresns_uid') : null,
            'X-Fresns-Uid-Token' => $withUser ? Cookie::get('fresns_uid_token') : null,
            'X-Fresns-Signature' => null,
            'X-Fresns-Signature-Timestamp' => time(),
        ];
        $headers['X-Fresns-Signature'] = SignHelper::makeSign($headers, $keyConfig['appKey']);

        return $headers;
    }
}
