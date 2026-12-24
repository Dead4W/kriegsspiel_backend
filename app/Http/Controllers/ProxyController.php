<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProxyController extends Controller
{
    private const FORWARDED_HEADERS = [
        'Content-Type',
        'Content-Length',
        'Content-Range',
        'Accept-Ranges',
        'Last-Modified',
        'ETag',
        'Cache-Control',
    ];

    public function image(Request $request)
    {
        $url = $request->query('url');

        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return response('Invalid url', 400);
        }

        // whitelist to avoid SSRF
        if (!str_starts_with($url, 'https://')) {
            return response('Only https allowed', 403);
        }

        $origin = $this->fetchOriginHeaders($url);
        if ($origin['status'] < 200 || $origin['status'] >= 400) {
            return $this->corsResponse(response('Origin request failed', 502));
        }

        if ($this->isNotModified($request, $origin['headers'])) {
            return $this->corsResponse($this->emptyResponse(304, $origin['headers']));
        }

        if ($request->isMethod('HEAD')) {
            return $this->corsResponse($this->emptyResponse(200, $origin['headers']));
        }

        $headers = [
            'Origin' => config('app.url'),
        ];

        if ($request->headers->has('Range')) {
            $headers['Range'] = $request->headers->get('Range');
        }
        if ($request->headers->has('If-Modified-Since')) {
            $headers['If-Modified-Since'] = $request->headers->get('If-Modified-Since');
        }
        if ($request->headers->has('If-None-Match')) {
            $headers['If-None-Match'] = $request->headers->get('If-None-Match');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => $this->formatHeaders($headers),
            CURLOPT_HEADER => false,
            CURLOPT_WRITEFUNCTION => function ($ch, $data) {
                echo $data;
                flush();
                return strlen($data);
            },
        ]);

        $response = new StreamedResponse(function () use ($ch) {
            curl_exec($ch);
            curl_close($ch);
        }, $origin['status'] >= 200 && $origin['status'] < 300 ? $origin['status'] : 200);

        $this->applyOriginHeaders($response, $origin['headers']);
        $this->applyCorsHeaders($response);

        return $response;
    }

    /**
     * @return array{status: int, headers: array<string, string>}
     */
    private function fetchOriginHeaders(string $url): array
    {
        $headers = $this->curlHead($url);
        if ($headers['status'] >= 200 && $headers['status'] < 400) {
            return $headers;
        }

        return $this->curlHead($url, false);
    }

    /**
     * @return array{status: int, headers: array<string, string>}
     */
    private function curlHead(string $url, bool $nobody = true): array
    {
        $rawHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => $nobody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $this->formatHeaders([
                'Origin' => config('app.url'),
            ]),
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$rawHeaders) {
                $length = strlen($headerLine);
                $trimmed = trim($headerLine);
                if ($trimmed === '') {
                    return $length;
                }
                if (stripos($trimmed, 'HTTP/') === 0) {
                    $rawHeaders = [];
                    return $length;
                }
                $parts = explode(':', $trimmed, 2);
                if (count($parts) === 2) {
                    $rawHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ]);

        if (!$nobody) {
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, $data) {
                return strlen($data);
            });
        }

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $normalized = [];
        foreach (self::FORWARDED_HEADERS as $name) {
            $key = strtolower($name);
            if (isset($rawHeaders[$key]) && $rawHeaders[$key] !== '') {
                $normalized[$name] = $rawHeaders[$key];
            }
        }

        return [
            'status' => $status,
            'headers' => $normalized,
        ];
    }

    /**
     * @param array<string, string> $originHeaders
     */
    private function isNotModified(Request $request, array $originHeaders): bool
    {
        $ifNoneMatch = $request->headers->get('If-None-Match');
        $etag = $originHeaders['ETag'] ?? null;
        if ($ifNoneMatch && $etag && $this->etagMatches($ifNoneMatch, $etag)) {
            return true;
        }

        $ifModifiedSince = $request->headers->get('If-Modified-Since');
        $lastModified = $originHeaders['Last-Modified'] ?? null;
        if ($ifModifiedSince && $lastModified) {
            $since = strtotime($ifModifiedSince);
            $modified = strtotime($lastModified);
            if ($since !== false && $modified !== false && $modified <= $since) {
                return true;
            }
        }

        return false;
    }

    private function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $originHeaders
     */
    private function emptyResponse(int $status, array $originHeaders): Response
    {
        $response = response('', $status);
        $this->applyOriginHeaders($response, $originHeaders);
        if ($status === 304) {
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    /**
     * @param array<string, string> $originHeaders
     */
    private function applyOriginHeaders(Response $response, array $originHeaders): void
    {
        foreach ($originHeaders as $name => $value) {
            $response->headers->set($name, $value);
        }

        if (!$response->headers->has('Cache-Control')) {
            $response->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
        }
    }

    private function corsResponse(Response $response): Response
    {
        $this->applyCorsHeaders($response);
        return $response;
    }

    private function applyCorsHeaders(Response $response): void
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set(
            'Access-Control-Expose-Headers',
            'Content-Length, Content-Range, Last-Modified, ETag, Cache-Control'
        );
    }

    private function formatHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[] = "$k: $v";
        }
        return $out;
    }
}
