<?php

namespace App\Novel;

use DiDom\Document;
use DiDom\Exceptions\InvalidSelectorException;
use InvalidArgumentException;
use RuntimeException;

/**
 * 按章节列表抓取小说正文，拼接写入单个 txt。
 *
 * 用法：
 *   $d = new DownloadNovel('https://example.com/book/1/');
 *   $d->chapter_labels = '#list a';
 *   $d->title_labels   = 'h1';
 *   $d->content_labels = '#content';
 *   $d->start = 1;
 *   $d->end   = 10;
 *   $d->getTxt();
 */
class DownloadNovel
{
    /** 章节列表页 URL */
    public string $url = '';

    /** 输出文件名 */
    public string $file_name = '';

    /** 章节列表标签（CSS 选择器） */
    public ?string $chapter_labels = null;

    /** 章节标题标签 */
    public ?string $title_labels = null;

    /** 正文标签 */
    public ?string $content_labels = null;

    /** 分页区域标签（正文内分页时用） */
    public ?string $page_labels = null;

    /** 需要从正文中删除的字符串或字符串数组 */
    public array|string|null $strip = null;

    /** 起始章节（从 1 开始，0 表示不限制） */
    public int $start = 0;

    /** 结束章节（0 表示直到最后） */
    public int $end = 0;

    /** 已抓取过的 URL，防止重复 */
    protected array $arr_href = [];

    /** 站点域名前缀，用于补全相对链接 */
    protected string $host = '';

    /**
     * @throws InvalidArgumentException 未提供 URL
     */
    public function __construct(string $url = '', ?string $file_name = null)
    {
        $this->file_name = $file_name ?: date('m-d His') . '.txt';

        if ($url !== '') {
            $this->url = $url;
        }

        $this->refreshHost();
    }

    /** 根据 url 刷新站点域名缓存（用于相对链接补全） */
    protected function refreshHost(): void
    {
        $this->host = '';

        $parts = parse_url($this->url);

        if (isset($parts['scheme'], $parts['host'])) {
            $this->host = $parts['scheme'] . '://' . $parts['host'];

            if (isset($parts['port'])) {
                $this->host .= ':' . $parts['port'];
            }
        }
    }

    /**
     * 抓取全部章节。
     *
     * @throws RuntimeException 列表页抓取失败或选择器无匹配
     */
    public function getTxt(): void
    {
        if ($this->url === '') {
            throw new InvalidArgumentException('请输入章节列表 url');
        }

        $document = $this->load($this->url, '章节列表');

        $selector = $this->chapter_labels ?: 'a[href]';
        $links = $this->find($document, $selector);

        if ($links === []) {
            throw new RuntimeException("章节列表未匹配到任何链接：{$selector}");
        }

        foreach ($links as $index => $link) {
            $number = $index + 1;

            if ($this->start > 0 && $number < $this->start) {
                continue;
            }

            if ($this->end > 0 && $number > $this->end) {
                break;
            }

            $href = $this->resolve((string) $link->attr('href'));

            if ($href === '' || $this->isSeen($href)) {
                continue;
            }

            $this->parseChapter($href, true);

            if ($this->page_labels) {
                $this->followPagination($document);
            }

            echo $number, " ok\n";
            flush();
        }
    }

    /**
     * 抓取单章节（可含分页）。
     */
    protected function parseChapter(string $url, bool $withTitle = false): void
    {
        $document = $this->load($url, '章节');

        $buffer = '';

        if ($withTitle && $this->title_labels) {
            $nodes = $this->find($document, $this->title_labels);

            if ($nodes !== []) {
                $buffer .= trim($nodes[0]->text()) . PHP_EOL;
                echo $buffer;
            }
        }

        $selector = $this->content_labels ?: 'body';

        $nodes = $this->find($document, $selector);

        if ($nodes === []) {
            fwrite(STDERR, "正文未匹配：{$selector} @ {$url}" . PHP_EOL);

            return;
        }

        $text = $nodes[0]->text();

        if ($this->page_labels) {
            $pageNodes = $this->find($document, $this->page_labels);

            if ($pageNodes !== []) {
                $text = str_replace($pageNodes[0]->text(), '', $text);
            }
        }

        // 全角空格当作段落换行
        $text = str_replace('　　', PHP_EOL, $text);

        $buffer .= trim($text) . PHP_EOL;

        $this->write($buffer);
    }

    /**
     * 正文分页：跟随分页区域的链接（最后一个是"下一页"之类，跳过）。
     */
    protected function followPagination(Document $document): void
    {
        $pageNodes = $this->find($document, (string) $this->page_labels);

        if ($pageNodes === []) {
            return;
        }

        $links = $this->find($pageNodes[0], 'a[href]');

        if ($links === []) {
            return;
        }

        $lastKey = array_key_last($links);

        foreach ($links as $key => $link) {
            if ($key === $lastKey) {
                break;
            }

            $href = $this->resolve((string) $link->attr('href'));

            if ($href === '' || $this->isSeen($href)) {
                continue;
            }

            $this->parseChapter($href);
        }
    }

    /**
     * 写入文件（先按 strip 规则清理）。
     */
    protected function write(string $content): void
    {
        if ($content === '') {
            return;
        }

        if ($this->strip !== null && $this->strip !== '') {
            $rules = is_array($this->strip) ? $this->strip : [$this->strip];
            $content = str_replace($rules, '', $content);
        }

        file_put_contents($this->file_name, $content, FILE_APPEND);
    }

    /**
     * 抓取并解析一个页面。
     */
    protected function load(string $url, string $label): Document
    {
        $html = Http::get($url);
        $html = $this->toUtf8($html);

        if (strlen($html) < 100) {
            fwrite(STDERR, "{$label}页内容过短（" . strlen($html) . ' 字节）：' . $url . PHP_EOL);
        }

        try {
            return new Document($html);
        } catch (InvalidSelectorException $e) {
            throw new RuntimeException("HTML 解析失败：{$url}（{$e->getMessage()}）", 0, $e);
        }
    }

    /**
     * CSS 选择器查找，统一返回数组。
     *
     * @return array<int, \DiDom\Element>
     */
    protected function find(Document|\DiDom\Element $scope, string $selector): array
    {
        if ($selector === '') {
            return [];
        }

        try {
            return $scope->find($selector) ?: [];
        } catch (InvalidSelectorException $e) {
            throw new RuntimeException("CSS 选择器语法错误：{$selector}（{$e->getMessage()}）", 0, $e);
        }
    }

    /**
     * 记录并判断 URL 是否已抓取过。
     */
    protected function isSeen(string $href): bool
    {
        if (in_array($href, $this->arr_href, true)) {
            return true;
        }

        $this->arr_href[] = $href;

        return false;
    }

    /**
     * 把相对链接补全成绝对链接（统一走 Http::absolute，无法补全返回空串）。
     */
    protected function resolve(string $href): string
    {
        return Http::absolute($this->url, $href) ?? '';
    }

    /**
     * 统一转 UTF-8（GB18030 是 GB2312/GBK 的超集）。
     */
    protected function toUtf8(string $html): string
    {
        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }

        $encoding = mb_detect_encoding($html, ['UTF-8', 'GB18030', 'GBK', 'BIG5', 'ASCII'], true);

        if ($encoding === false || $encoding === 'UTF-8' || $encoding === 'ASCII') {
            return $html;
        }

        return mb_convert_encoding($html, 'UTF-8', $encoding);
    }

    public function __destruct()
    {
        $this->arr_href = [];
    }
}
