<?php

namespace App\Novel;

use RuntimeException;

/**
 * 极简 HTTP 抓取工具（不依赖 curl 扩展，用 stream wrapper）。
 * 手动跟随重定向，并返回最终落地 URL（搜索结果多为跳转链接，需要它来补全相对路径）。
 */
final class Http
{
    public static string $userAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** 单次请求超时（秒） */
    public static int $timeout = 20;

    /** 失败重试次数 */
    public static int $retries = 2;

    /** 最多跟随重定向次数 */
    public static int $maxRedirects = 5;

    /** 全局 Referer（图床普遍靠它防盗链，空表示不发送） */
    public static string $referer = '';

    /** 追加到每个请求的自定义头 */
    public static array $extraHeaders = [];

    /**
     * GET 一个 URL，返回响应正文。
     *
     * @param string|null $effectiveUrl 引用传出：重定向后的最终 URL
     * @throws RuntimeException 请求失败或返回空内容
     */
    public static function get(string $url, ?string &$effectiveUrl = null, array $headers = []): string
    {
        if ($url === '') {
            throw new RuntimeException('URL 为空');
        }

        $lastError = '';

        for ($attempt = 0; $attempt <= self::$retries; $attempt++) {
            [$body, $status, $finalUrl, $contentLength] = self::request($url, $headers);

            $complete = $contentLength === null || strlen((string) $body) >= $contentLength;

            if ($body !== null && $body !== '' && $status > 0 && $status < 400 && $complete) {
                $effectiveUrl = $finalUrl;

                return $body;
            }

            $lastError = $status > 0 ? "HTTP {$status}" : '请求失败（网络或域名不可达）';

            if ($contentLength !== null && $body !== null && strlen($body) < $contentLength) {
                $lastError .= sprintf('（响应不完整 %d/%d 字节）', strlen($body), $contentLength);
            }

            // 4xx（除 429 限流）重试没有意义
            if ($status >= 400 && $status < 500 && $status !== 429) {
                break;
            }

            if ($attempt < self::$retries) {
                usleep(300_000 * ($attempt + 1));
            }
        }

        throw new RuntimeException("GET {$url} 失败：{$lastError}");
    }

    /**
     * 只解析重定向链，返回最终落地 URL（搜索引擎跳转链接有时效性，需紧跟搜索后立刻解析）。
     */
    public static function effectiveUrl(string $url, array $headers = []): string
    {
        [$body, $status, $finalUrl] = self::request($url, $headers);

        return $finalUrl;
    }

    /**
     * 单次请求（含手动重定向跟随）。
     *
     * @return array{0: ?string, 1: int, 2: string, 3: ?int} [正文|null, 状态码, 最终 URL, Content-Length|null]
     */
    private static function request(string $url, array $headers = []): array
    {
        $headerLines = [
            'User-Agent: ' . self::$userAgent,
            'Accept: text/html,application/xhtml+xml,image/webp,*/*;q=0.8',
            'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
            'Connection: close',
        ];

        if (self::$referer !== '') {
            $headerLines[] = 'Referer: ' . self::$referer;
        }

        foreach (array_merge(self::$extraHeaders, $headers) as $name => $value) {
            if (is_int($name)) {
                $headerLines[] = $value;
            } else {
                $headerLines[] = $name . ': ' . $value;
            }
        }

        for ($redirect = 0; $redirect <= self::$maxRedirects; $redirect++) {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headerLines),
                    'timeout' => self::$timeout,
                    'follow_location' => 0,
                    'max_redirects' => self::$maxRedirects + 1,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);

            $body = @file_get_contents($url, false, $context);
            $headers = $http_response_header ?? [];
            $status = self::statusCode($headers);
            $lengthHeader = self::headerValue($headers, 'Content-Length');
            $contentLength = $lengthHeader !== null && ctype_digit($lengthHeader)
                ? (int) $lengthHeader
                : null;

            if ($body === false && $status === 0) {
                return [null, 0, $url, $contentLength];
            }

            if ($status >= 300 && $status < 400) {
                $location = self::headerValue($headers, 'Location');

                if ($location === null || $location === '') {
                    return [$body, $status, $url, $contentLength];
                }

                $next = self::absolute($url, $location);

                if ($next === null) {
                    return [$body, $status, $url, $contentLength];
                }

                $url = $next;

                continue;
            }

            // 部分搜索引擎的跳转链接用 JS / meta refresh 落地，也要跟随
            if ($body !== null && $status === 200) {
                $next = self::jsRedirectTarget($body);

                if ($next !== null) {
                    $next = self::absolute($url, $next);

                    if ($next !== null && $next !== $url) {
                        $url = $next;

                        continue;
                    }
                }
            }

            return [$body === false ? null : $body, $status, $url, $contentLength];
        }

        return [null, 0, $url, null];
    }

    /**
     * 从页面里找 JS / meta refresh 跳转目标（仅匹配明确指向新地址的写法）。
     */
    private static function jsRedirectTarget(string $html): ?string
    {
        if (mb_strlen($html) > 5000) {
            return null; // 只在小页面里找，避免误判正常内容页
        }

        if (preg_match('/window\.location\.(?:replace|assign)\(\s*["\']([^"\']+)["\']\s*\)/i', $html, $m)
            || preg_match('/window\.location(?:\.href)?\s*=\s*["\']([^"\']+)["\']/i', $html, $m)
            || preg_match('/<meta[^>]+http-equiv=["\']?refresh["\']?[^>]+url=([^"\'>\s]+)/i', $html, $m)
        ) {
            return trim($m[1]);
        }

        return null;
    }

    /** 解析响应头里的状态码 */
    private static function statusCode(array $headers): int
    {
        $status = 0;

        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }

        return $status;
    }

    /** 取响应头字段（大小写不敏感） */
    private static function headerValue(array $headers, string $name): ?string
    {
        $lower = strtolower($name);

        foreach ($headers as $line) {
            $pos = strpos($line, ':');

            if ($pos !== false && strtolower(substr($line, 0, $pos)) === $lower) {
                return trim(substr($line, $pos + 1));
            }
        }

        return null;
    }

    /**
     * 把相对地址补全为绝对地址；无法补全时返回 null。
     */
    public static function absolute(string $base, string $href): ?string
    {
        $href = trim($href);

        if ($href === ''
            || str_starts_with($href, 'javascript:')
            || str_starts_with($href, 'data:')
            || str_starts_with($href, '#')
            || str_starts_with($href, 'mailto:')
        ) {
            return null;
        }

        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return 'https:' . $href;
        }

        $parts = parse_url($base);

        if (!isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $root = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if ($href[0] === '/') {
            return $root . $href;
        }

        $path = $parts['path'] ?? '/';
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '/' : substr($path, 0, $slash + 1);

        return $root . $dir . $href;
    }
}
