<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Fresns\WebsiteEngine\Exceptions;

use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\View;

class ErrorException extends \Exception
{
    // Convert an exception thrown by the local API controllers.
    // Only expected errors keep their message, the rest is logged and hidden from the visitor.
    public static function fromException(\Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }

        if ($e instanceof \App\Fresns\Api\Exceptions\ResponseException
            || $e instanceof \Fresns\DTO\Exceptions\ResponseException
            || $e instanceof \Fresns\CmdWordManager\Exceptions\ResponseException) {
            return new self($e->getMessage(), (int) $e->getCode() ?: 10000);
        }

        report($e);

        return new self('Operation failed, please try again', 30008);
    }

    public function render()
    {
        if (request()->wantsJson()) {
            return \response()->json([
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ]);
        }

        // set view
        $themeFskey = fs_theme('fskey');
        if ($themeFskey) {
            View::addLocation(base_path("themes/{$themeFskey}"));

            $currentPaths = View::getFinder()->getPaths();

            $currentPaths = array_unique($currentPaths);

            array_unshift($currentPaths, base_path("themes/{$themeFskey}"));

            View::getFinder()->setPaths($currentPaths);
        }

        // 403 Forbidden
        if (in_array($this->getCode(), [
            36201, 37101, 37201, 37301, 37401, 37501,
        ])) {
            return Response::view('error', [
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ], 403);
        }

        // 404 Not Found
        if (in_array($this->getCode(), [
            31602, 37100, 37200, 37300, 37302, 37400, 37402, 37500, 37502, 38100,
        ])) {
            return Response::view('error', [
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ], 404);
        }

        // 500 Header Error
        if (in_array($this->getCode(), [
            31000,
            31101, 31102, 31103,
            31201, 31202,
            31301, 31302, 31303, 31304,
            31401, 31402,
            31501, 31502, 31503, 31504, 31505,
            31601, 31603,
            31701, 31702, 31703,
        ])) {
            $finder = app('view')->getFinder();
            $originalPaths = $finder->getPaths();

            $finder->setPaths([resource_path('views')]);
            $finder->flush(); // the theme error view may already be resolved, and it requests the API again

            if (in_array($this->getCode(), [31103, 31501, 31502, 31503, 31504, 31505])) {
                fs_account()->logout();
            }

            if (in_array($this->getCode(), [31601, 31603])) {
                fs_user()->logout();
            }

            $response = Response::view('error', [
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ], 500);

            $finder->setPaths($originalPaths);
            $finder->flush();

            return $response;
        }

        // 500 Internal Server Error
        if (in_array($this->getCode(), [
            500, 34201, 36300,
        ])) {
            return Response::view('error', [
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ], 500);
        }

        // Private
        if ($this->getCode() == 35306) {
            return Response::view('portal.private');
        }

        // Other
        // The home page is the last fallback, and a page opened by the redirects below must not redirect again.
        // Otherwise the browser ends up in a redirect loop.
        if (request()->routeIs('fresns.home') || session()->has('failure')) {
            return Response::view('error', [
                'code' => $this->getCode(),
                'message' => $this->getMessage(),
            ], 500);
        }

        $previousUrl = url()->previous();
        $currentUrl = url()->current();

        $previousPath = parse_url($previousUrl, PHP_URL_PATH);
        $currentPath = parse_url($currentUrl, PHP_URL_PATH);

        $isExternal = parse_url($previousUrl, PHP_URL_HOST) != request()->getHost();

        if ($isExternal || $previousPath == $currentPath) {
            return redirect()->route('fresns.home')->with([
                'code' => $this->getCode(),
                'failure' => $this->getMessage(),
            ]);
        }

        return back()->with([
            'code' => $this->getCode(),
            'failure' => $this->getMessage(),
        ]);
    }
}
