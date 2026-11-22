<?php

namespace App\Novel;

use DiDom\Document;
use RuntimeException;

/**
 * 全自动模式：给一个 URL 或书名，自动找站点、识别章节列表和正文。
 *
 * 用法一（已知书籍页 URL）：
 *   $auto = new AutoNovel('https://example.com/book/1.html');
 *   $found = $auto->findByUrl($auto->url);
 *   $auto->getChapters($found['chapters']);
 *
 * 用法二（只有书名，自动搜索可用站点）：
 *   $auto = new AutoNovel();
 *   $found = $auto->findBook('诡秘之主');
 *   $auto->getChapters($found['chapters']);
 */
class AutoNovel extends DownloadNovel
{
    /** 目录分页最多跟随多少页 */
    public int $max_catalog_pages = 30;

    /** 单章内容分页最多跟随多少页 */
    public int $max_pages_per_chapter = 10;

    /** 目录里章节数达到该值才算找到完整列表 */
    public int $min_chapters = 20;

    public function __construct(string $url = '', ?string $file_name = null)
    {
        parent::__construct($url, $file_name);
    }

    /**
     * 探测一个 URL：识别章节列表；如果只是书籍首页，
     * 会尝试跟随"目录"链接再识别一次。
     *
     * @return array{url: string, chapters: array<int, array{url: string, title: string}>}|null
     */
    public function findByUrl(string $url): ?array
    {
        $final = null;
        $document = $this->fetchDocument($url, $final);

        $chapters = Detector::detectChapters($document, $final ?? $url);

        if (count($chapters) >= $this->min_chapters) {
            $this->url = $final ?? $url;
            $this->refreshHost();
            $chapters = Detector::orderChapters($this->followCatalogPages($chapters, $final ?? $url));

            return ['url' => $final ?? $url, 'chapters' => $chapters];
        }

        // 书籍首页通常只放最新几章，找"目录"入口再试一次
        $catalog = Detector::detectCatalogLink($document, $final ?? $url);

        if ($catalog !== null) {
            $catalogFinal = null;
            $catalogDoc = $this->fetchDocument($catalog, $catalogFinal);
            $chapters = Detector::detectChapters($catalogDoc, $catalogFinal ?? $catalog);

            if (count($chapters) >= $this->min_chapters) {
                $this->url = $catalogFinal ?? $catalog;
                $this->refreshHost();
                $chapters = Detector::orderChapters($this->followCatalogPages($chapters, $catalogFinal ?? $catalog));

                return ['url' => $catalogFinal ?? $catalog, 'chapters' => $chapters];
            }
        }

        return null;
    }

    /**
     * 跟随目录页的"下一页"，把分页的章节合并成完整列表。
     *
     * @param array<int, array{url: string, title: string}> $chapters
     * @return array<int, array{url: string, title: string}>
     */
    protected function followCatalogPages(array $chapters, string $catalogUrl): array
    {
        $seen = [];

        foreach ($chapters as $chapter) {
            $seen[$chapter['url']] = true;
        }

        $visited = [$catalogUrl => true];
        $current = $catalogUrl;

        for ($page = 0; $page < $this->max_catalog_pages; $page++) {
            try {
                $document = $this->fetchDocument($current);
            } catch (RuntimeException) {
                break;
            }

            $next = Detector::detectNextCatalogLink($document, $current);

            if ($next === null || isset($visited[$next])) {
                break;
            }

            $visited[$next] = true;

            try {
                $document = $this->fetchDocument($next);
            } catch (RuntimeException) {
                break;
            }

            $more = Detector::detectChapters($document, $next);
            $added = 0;

            foreach ($more as $chapter) {
                if (!isset($seen[$chapter['url']])) {
                    $seen[$chapter['url']] = true;
                    $chapters[] = $chapter;
                    $added++;
                }
            }

            if ($added === 0) {
                break;
            }

            $current = $next;
            echo '目录分页：', $next, '（+', $added, ' 章）', PHP_EOL;
        }

        return $chapters;
    }

    /**
     * 按书名搜索可用站点（搜狗 → 360 逐个探测）。
     *
     * @return array{url: string, chapters: array, site: string}|null
     */
    public function findBook(string $bookName): ?array
    {
        return NovelFinder::probe($bookName, 12);
    }

    /**
     * 下载已识别的章节列表（应用 start/end，防止重复）。
     *
     * @param array<int, array{url: string, title: string}> $chapters
     */
    public function getChapters(array $chapters): void
    {
        $total = count($chapters);

        if ($total === 0) {
            throw new RuntimeException('章节列表为空');
        }

        $index = 0;

        foreach ($chapters as $chapter) {
            $index++;

            if ($this->start > 0 && $index < $this->start) {
                continue;
            }

            if ($this->end > 0 && $index > $this->end) {
                break;
            }

            if ($this->isSeen($chapter['url'])) {
                continue;
            }

            $this->parseAutoChapter($chapter);

            echo "{$index}/{$total} ok", PHP_EOL;
            flush();
        }
    }

    /**
     * 自动识别单章：标题 + 正文（自动跟随内容分页），写入文件。
     * 站点经常掐断连接返回半截页面，抓取失败会自动重试几次。
     */
    protected function parseAutoChapter(array $chapter): void
    {
        $maxAttempts = 3;
        $visited = [];
        $url = $chapter['url'];
        $title = null;
        $texts = [];
        $chapterNo = $this->chapterNumber($chapter['title']);
        $contentRetries = 0;

        for ($page = 0; $page < $this->max_pages_per_chapter; $page++) {
            if (isset($visited[$url])) {
                break;
            }

            $visited[$url] = true;

            $document = null;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $document = $this->fetchDocument($url);

                    break;
                } catch (RuntimeException $e) {
                    if ($attempt === $maxAttempts) {
                        fwrite(STDERR, "抓取失败：{$url}（{$e->getMessage()}）" . PHP_EOL);
                    } else {
                        usleep(500_000 * $attempt);
                    }
                }
            }

            if ($document === null) {
                break;
            }

            $title ??= Detector::detectTitle($document) ?: $chapter['title'];
            $contentNode = Detector::detectContent($document);

            if ($contentNode === null) {
                if ($page === 0 && $contentRetries < 2) {
                    // 首页读不出正文，可能是半截页面，整体重试
                    $contentRetries++;
                    unset($visited[$url]);
                    usleep(500_000 * $contentRetries);
                    $page--;

                    continue;
                }

                if ($page === 0) {
                    fwrite(STDERR, "正文未识别：{$url}" . PHP_EOL);
                }

                break;
            }

            $texts[] = $this->cleanContentText(Detector::extractText($contentNode));

            $next = Detector::detectChapterNextPage($document, $url);

            if ($next === null || isset($visited[$next])) {
                break;
            }

            // 预检下一页：如果已经是新的章节号，说明这不是内容分页而是下一章
            try {
                $nextDocument = $this->fetchDocument($next);
            } catch (RuntimeException) {
                break;
            }

            $nextNo = $this->chapterNumber(Detector::detectTitle($nextDocument) ?? '');

            if ($chapterNo !== null && $nextNo !== null && $nextNo !== $chapterNo) {
                break;
            }

            $url = $next;
        }

        if ($texts === []) {
            return;
        }

        $text = implode(PHP_EOL, $texts);

        $this->write(trim((string) $title) . PHP_EOL . trim($text) . PHP_EOL);
    }

    /**
     * 验证章节正文能否自动识别（探测站点时用，JS 渲染的站点会返回 false）。
     *
     * @param array<int, array{url: string, title: string}> $chapters
     */
    public function canReadChapters(array $chapters, int $checkCount = 2): bool
    {
        foreach (array_slice($chapters, 0, $checkCount) as $chapter) {
            try {
                $document = $this->fetchDocument($chapter['url']);
            } catch (RuntimeException) {
                continue;
            }

            $node = Detector::detectContent($document);

            if ($node === null) {
                continue;
            }

            // 页头简介也能"识别"出来，要求足够长的中文正文才算真能读
            $text = Detector::extractText($node);
            $chineseCount = preg_match_all('/[\x{4e00}-\x{9fff}]/u', $text) ?: 0;

            if ($chineseCount >= 200) {
                return true;
            }
        }

        return false;
    }

    /**
     * 从书籍页猜测书名（供自动搜索其他站点时使用）。
     */
    public function guessBookName(string $url): ?string
    {
        try {
            return Detector::detectBookName($this->fetchDocument($url));
        } catch (\Throwable) {
            return null;
        }
    }

    /** 抓取并解析为 Document */
    protected function fetchDocument(string $url, ?string &$finalUrl = null): Document
    {
        $html = Http::get($url, $finalUrl);
        $html = $this->toUtf8($html);

        return new Document($html);
    }

    /** 正文文本清理：页码标记、全角缩进、多余空行 */
    protected function cleanContentText(string $text): string
    {
        $text = str_replace('　　', PHP_EOL, $text);
        $text = preg_replace('/\s*第\s*[(（]\s*\d+\s*\/\s*\d+\s*[)）]\s*页\s*/u', '', $text) ?? $text;
        $text = preg_replace("/(\r\n|\r|\n){3,}/u", PHP_EOL . PHP_EOL, $text) ?? $text;
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /** 从「第12章 xxx」样式的标题里取章节号 */
    protected function chapterNumber(string $title): ?int
    {
        return preg_match('/第\s*(\d{1,5})\s*[章节回卷]/u', $title, $m) ? (int) $m[1] : null;
    }
}
