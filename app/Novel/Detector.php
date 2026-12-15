<?php

namespace App\Novel;

use DiDom\Document;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * 网页结构启发式识别：不配置任何选择器，自动找出
 * 章节列表、章节标题、正文，以及"目录"入口链接。
 *
 * 识别思路：
 * - 章节列表：文本长得像"第X章/章节数字编号"的 <a>，按祖先节点签名分组，取最大组；
 * - 正文：文本量最大、链接密度低的 div/article/td/section；
 * - 标题：h1 → h2 → <title> 逐级回退。
 */
final class Detector
{
    /** 章节标题的常见模式 */
    private const CHAPTER_PATTERNS = [
        // 标题里带 ？ ！ ， 。 很常见（如"第1010章 结束了吗？"），不能因为这些标点把整章过滤掉。
        // 用长度上限挡住误把正文段落当章节的情况即可。
        '/^第\s*[0-9〇零一二三四五六七八九十百千万两]+\s*[章节回卷篇章]\s*[^\r\n]{0,40}$/u',
        '/^(chapter|chap\.?)\s*\d+[\s:：.．\-]{0,3}[^\r\n]{0,40}$/i',
        '/^\d{1,4}([\.、]\s*\d+)?\s+[^\r\n]{1,40}$/u',
        '/^[（(]\s*\d{1,3}\s*[)）]\s*[^\r\n]{0,40}$/u',
        // "番外 不见星空"中间有空格，\S 匹配不到，要用非换行任意字符
        '/^(序章|楔子|引子|尾声|后记|终章|番外)[^\r\n]{0,25}$/u',
    ];

    /** 章节页 <title> 里常见的站点后缀词，按书名猜测时剔除 */
    private const SITE_NOISE = '/(最新章节|章节目录|章节列表|目录|全文阅读|在线阅读|无弹窗|txt下载|TXT下载|笔趣阁?|小说网|小说网页?|顶点小说|起点中文|无声小说|唯一官网)/u';

    /**
     * 文本是否长得像章节名。
     */
    public static function looksLikeChapter(string $text): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 60) {
            return false;
        }

        foreach (self::CHAPTER_PATTERNS as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 从页面里自动识别章节列表。
     *
     * @return array<int, array{url: string, title: string}>
     */
    public static function detectChapters(Document $document, string $baseUrl): array
    {
        $xpath = new DOMXPath($document->getDocument());
        $anchors = $xpath->query('//a[@href]');
        $groups = [];

        foreach ($anchors as $anchor) {
            /** @var DOMElement $anchor */
            $text = trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');

            if (!self::looksLikeChapter($text)) {
                continue;
            }

            $absolute = Http::absolute($baseUrl, $anchor->getAttribute('href'));

            if ($absolute === null) {
                continue;
            }

            $signature = self::ancestorSignature($anchor);
            $groups[$signature][] = ['url' => $absolute, 'title' => $text];
        }

        if ($groups === []) {
            return [];
        }

        // 取链接数最多的组（"最新章节"组通常小于"全部章节"组）
        uasort($groups, static fn (array $a, array $b) => count($b) <=> count($a));
        $best = reset($groups);

        // 按 URL 去重，保持页面顺序
        $seen = [];
        $chapters = [];

        foreach ($best as $chapter) {
            if (isset($seen[$chapter['url']])) {
                continue;
            }

            $seen[$chapter['url']] = true;
            $chapters[] = $chapter;
        }

        return $chapters;
    }

    /**
     * 提取节点文本，保留段落结构（块级元素后补换行，br 转换行）。
     */
    public static function extractText(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }

        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);

        if (in_array($tag, ['script', 'style'], true)) {
            return '';
        }

        $blockTags = ['p', 'div', 'section', 'article', 'li', 'tr', 'td', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
        $out = '';

        foreach ($node->childNodes as $child) {
            $out .= self::extractText($child);

            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), $blockTags, true)) {
                $out .= PHP_EOL;
            }
        }

        return $out;
    }

    /**
     * 识别章节页标题。
     */
    public static function detectTitle(Document $document): ?string
    {
        $xpath = new DOMXPath($document->getDocument());

        foreach (['//h1', '//h2'] as $query) {
            foreach ($xpath->query($query) as $node) {
                $text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');

                if ($text !== '' && mb_strlen($text) <= 80
                    && (self::looksLikeChapter($text) || mb_strlen($text) <= 30)
                ) {
                    return $text;
                }
            }
        }

        $titleNodes = $xpath->query('//head/title');

        if ($titleNodes->length > 0) {
            $text = trim(explode('_', trim($titleNodes[0]->textContent))[0]);

            if ($text !== '' && self::looksLikeChapter($text)) {
                return $text;
            }
        }

        return null;
    }

    /**
     * 识别正文节点（文本量最大且链接密度低的容器）。
     * 注意：很多小说站正文 div 里内嵌 script 广告，所以长度和密度
     * 都按剔除 script/style 后的文本计算，不因含 script 整体排除。
     */
    public static function detectContent(Document $document): ?DOMElement
    {
        $xpath = new DOMXPath($document->getDocument());
        $candidates = [];

        foreach ($xpath->query('//div|//article|//td|//section') as $node) {
            /** @var DOMElement $node */
            $text = self::extractText($node);
            $length = mb_strlen(preg_replace('/\s+/u', '', $text) ?? '');

            if ($length < 100) {
                continue;
            }

            $linkLength = 0;

            foreach ($xpath->query('.//a', $node) as $link) {
                $linkLength += mb_strlen(trim($link->textContent));
            }

            $density = $linkLength / max($length, 1);

            if ($density > 0.25) {
                continue;
            }

            $candidates[] = [
                'node' => $node,
                'length' => $length,
                'density' => $density,
                'children' => $node->getElementsByTagName('*')->length,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        // 淘汰"外层容器"：如果某个候选还包含另一个候选，说明它只是把正文和
        // 页头/侧栏包在一起的包装（它的文本量必然更大），真正的正文在内层
        $leaves = [];

        foreach ($candidates as $candidate) {
            /** @var DOMElement $node */
            $node = $candidate['node'];
            $containsOther = false;

            foreach ($candidates as $other) {
                if ($other['node'] === $node) {
                    continue;
                }

                // other 是否为 node 的后代
                for ($parent = $other['node']->parentNode; $parent !== null; $parent = $parent->parentNode) {
                    if ($parent === $node) {
                        $containsOther = true;

                        break 2;
                    }
                }
            }

            if (!$containsOther) {
                $leaves[] = $candidate;
            }
        }

        if ($leaves === []) {
            $leaves = $candidates;
        }

        // 叶子容器里选文本量最大的（正文几乎总是叶子容器里最长的）
        $best = null;
        $bestLength = -1;

        foreach ($leaves as $candidate) {
            if ($candidate['length'] > $bestLength) {
                $bestLength = $candidate['length'];
                $best = $candidate['node'];
            }
        }

        return $best;
    }

    /**
     * 章节号提取：支持中文数字（第十二章）和阿拉伯数字（第12章）。
     */
    public static function chapterNumber(string $title): ?int
    {
        if (preg_match('/第\s*(\d{1,5})\s*[章节回卷]/u', $title, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/第\s*([〇零一二三四五六七八九十百千万两]{1,10})\s*[章节回卷]/u', $title, $m)) {
            return self::cnToInt($m[1]);
        }

        return null;
    }

    /**
     * 中文数字转整数（支持到千万级）。
     */
    public static function cnToInt(string $cn): ?int
    {
        $digits = ['零' => 0, '〇' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3,
            '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        $units = ['十' => 10, '百' => 100, '千' => 1000, '万' => 10000];

        // 没有单位词的是"按位念"的写法（第一一零节 = 110、二零 = 20），要逐位拼接，
        // 不能像带单位的写法那样按位累加，否则 "一一零" 会被当成 0。
        if (!preg_match('/[十百千万]/u', $cn)) {
            $value = '';
            $length = mb_strlen($cn);

            for ($i = 0; $i < $length; $i++) {
                $char = mb_substr($cn, $i, 1);

                if (!isset($digits[$char])) {
                    return null;
                }

                $value .= (string) $digits[$char];
            }

            return $value === '' ? null : (int) $value;
        }

        $total = 0;
        $section = 0;   // 当前"万段"内的累计
        $current = 0;
        $matched = false;

        $length = mb_strlen($cn);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($cn, $i, 1);

            if (isset($digits[$char])) {
                $current = $digits[$char];
                $matched = true;
            } elseif (isset($units[$char])) {
                $unit = $units[$char];

                if ($unit === 10000) {
                    $section = ($section + $current) * 10000;
                    $total += $section;
                    $section = 0;
                } else {
                    $section += ($current === 0 ? 1 : $current) * $unit;
                }

                $current = 0;
                $matched = true;
            } else {
                return null;
            }
        }

        if (!$matched) {
            return null;
        }

        return $total + $section + $current;
    }

    /**
     * 去掉目录开头倒序的"最新章节"区块（如 1009、1008…1、2、3…）。
     *
     * @param array<int, array{url: string, title: string}> $chapters
     * @return array<int, array{url: string, title: string}>
     */
    private static function stripLatestBlock(array $chapters): array
    {
        $numbers = [];

        foreach ($chapters as $index => $chapter) {
            $no = self::chapterNumber($chapter['title']);

            if ($no !== null) {
                $numbers[$index] = $no;
            }
        }

        if (count($numbers) < 20) {
            return $chapters;
        }

        $indexes = array_keys($numbers);
        $cut = null;

        for ($k = 1; $k < count($indexes); $k++) {
            $prev = $numbers[$indexes[$k - 1]];
            $current = $numbers[$indexes[$k]];

            // 从大章号突然回到 1~5，且后面基本是升序，说明前面是"最新章节"区块
            if ($current <= 5 && $current < $prev - 50 && count($indexes) - $k >= 10) {
                $ascents = 0;
                $descents = 0;

                for ($j = $k + 1; $j < count($indexes); $j++) {
                    if ($numbers[$indexes[$j]] > $numbers[$indexes[$j - 1]]) {
                        $ascents++;
                    } elseif ($numbers[$indexes[$j]] < $numbers[$indexes[$j - 1]]) {
                        $descents++;
                    }
                }

                if ($ascents > $descents * 2) {
                    $cut = $indexes[$k];
                }

                break;
            }
        }

        if ($cut === null) {
            return $chapters;
        }

        $prefixNumbered = [];
        $prefixUnnumbered = [];
        $rest = [];

        foreach ($chapters as $index => $chapter) {
            if ($index >= $cut) {
                $rest[] = $chapter;
            } elseif (isset($numbers[$index])) {
                $prefixNumbered[$numbers[$index]] = $chapter;
            } else {
                $prefixUnnumbered[] = $chapter;
            }
        }

        // "最新章节"里的后续章节（主目录可能还没收录）不能丢，去重后接到末尾
        $seenUrls = [];
        $seenNumbers = [];

        foreach ($rest as $chapter) {
            $seenUrls[$chapter['url']] = true;
            $no = self::chapterNumber($chapter['title']);

            if ($no !== null) {
                $seenNumbers[$no] = true;
            }
        }

        ksort($prefixNumbered);

        foreach ($prefixNumbered as $no => $chapter) {
            if (isset($seenUrls[$chapter['url']]) || isset($seenNumbers[$no])) {
                continue;
            }

            $rest[] = $chapter;
        }

        return array_merge($rest, $prefixUnnumbered);
    }

    /**
     * 把章节列表归一化：多数章节带编号时，去掉插在中间的无编号项（如置顶的"后记"），
     * 编号乱序时按编号重排。无编号项移到末尾。
     *
     * @param array<int, array{url: string, title: string}> $chapters
     * @return array<int, array{url: string, title: string}>
     */
    public static function orderChapters(array $chapters): array
    {
        // 很多站点把"最新章节"倒序放在目录最前面（1009、1008…，接着才是 1、2、3…）。
        // 先把这段去掉，否则按整体升降序判断会把正文顺序弄错。
        $chapters = self::stripLatestBlock($chapters);

        $numbers = [];

        foreach ($chapters as $index => $chapter) {
            $no = self::chapterNumber($chapter['title']);

            if ($no !== null) {
                $numbers[$index] = $no;
            }
        }

        // 编号占比不高就尊重原顺序
        if (count($numbers) < count($chapters) * 0.8) {
            return $chapters;
        }

        $values = array_values($numbers);
        $ascents = 0;
        $descents = 0;

        for ($i = 1; $i < count($values); $i++) {
            if ($values[$i] > $values[$i - 1]) {
                $ascents++;
            } elseif ($values[$i] < $values[$i - 1]) {
                $descents++;
            }
        }

        // 只有明显"倒序"时才重排（站点把最新章节放前面）。
        // 分卷、上下篇会出现同号或小范围乱序，一律尊重页面原顺序，避免把正文顺序搅乱。
        $reversed = $descents > $ascents;

        $numbered = [];
        $unnumbered = [];

        foreach ($chapters as $index => $chapter) {
            if (isset($numbers[$index])) {
                $chapter['no'] = $numbers[$index];
                $numbered[] = $chapter;
            } else {
                $unnumbered[] = $chapter;
            }
        }

        if ($reversed) {
            usort($numbered, static fn (array $a, array $b) => $a['no'] <=> $b['no']);
        }

        // 无编号项数量不多时移到末尾（"后记""番外"通常在结尾）
        if (count($unnumbered) <= max(1, (int) (count($chapters) * 0.05))) {
            return array_merge($numbered, $unnumbered);
        }

        // 否则保持原相对顺序：按原 index 归并回来
        $merged = [];
        $ni = 0;
        $ui = 0;

        foreach ($chapters as $index => $_) {
            $merged[] = isset($numbers[$index]) ? $numbered[$ni++] : $unnumbered[$ui++];
        }

        return $merged;
    }

    /**
     * 从书籍首页 <title> / <h1> 猜测书名（用于按名搜索其他站点）。
     */
    public static function detectBookName(Document $document): ?string
    {
        $xpath = new DOMXPath($document->getDocument());

        $candidates = [];

        foreach ($xpath->query('//meta[@property="og:novel:book_name"]') as $meta) {
            $candidates[] = $meta->getAttribute('content');
        }

        foreach ($xpath->query('//h1') as $node) {
            $candidates[] = trim($node->textContent);
        }

        foreach ($xpath->query('//head/title') as $node) {
            $candidates[] = trim($node->textContent);
        }

        foreach ($candidates as $candidate) {
            $name = self::cleanBookName($candidate);

            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }

    /** 清洗书名：去站点后缀、按常见分隔符切段取第一个干净段 */
    public static function cleanBookName(string $raw): ?string
    {
        $raw = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';

        if ($raw === '') {
            return null;
        }

        foreach (preg_split('/[|｜_\-—·,，:：;；\/]/u', $raw) as $segment) {
            $segment = preg_replace(self::SITE_NOISE, '', trim($segment)) ?? '';

            // 去掉尾部的"最新章节列表"之类杂词后再判断
            if ($segment !== '' && mb_strlen($segment) >= 2 && mb_strlen($segment) <= 30
                && !preg_match('/(小说|章节|阅读|下载|更新|推荐|排行榜|首页)/u', $segment)
            ) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * 找"目录 / 全部章节"入口链接（书籍首页通常只放最新几章）。
     */
    public static function detectCatalogLink(Document $document, string $baseUrl): ?string
    {
        $xpath = new DOMXPath($document->getDocument());

        foreach ($xpath->query('//a[@href]') as $anchor) {
            /** @var DOMElement $anchor */
            $text = trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');

            if (preg_match('/^(章节目录|目录|全部章节|最新章节列表|章节列表|查看目录|全文目录|正文卷)$/u', $text)) {
                $absolute = Http::absolute($baseUrl, $anchor->getAttribute('href'));

                if ($absolute !== null) {
                    return $absolute;
                }
            }
        }

        return null;
    }

    /**
     * 找目录页的"下一页"链接（目录分页时用）。
     */
    public static function detectNextCatalogLink(Document $document, string $baseUrl): ?string
    {
        $xpath = new DOMXPath($document->getDocument());

        foreach ($xpath->query('//a[@href]') as $anchor) {
            /** @var DOMElement $anchor */
            $text = trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');

            if (preg_match('/^(下一页|下页|下一张)(\s*[（(]?|$)/u', $text)) {
                $absolute = Http::absolute($baseUrl, $anchor->getAttribute('href'));

                if ($absolute !== null) {
                    return $absolute;
                }
            }
        }

        return null;
    }

    /**
     * 找章节内容分页的"下一页"。
     * 注意：有些站点没有"下一章"链接，章节末尾的"下一页"其实是下一章，
     * 所以调用方要用章节号做二次校验。
     */
    public static function detectChapterNextPage(Document $document, string $baseUrl): ?string
    {
        $xpath = new DOMXPath($document->getDocument());
        $nextPage = null;
        $hasNextChapter = false;

        foreach ($xpath->query('//a[@href]') as $anchor) {
            /** @var DOMElement $anchor */
            $text = trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');

            if (!$hasNextChapter && preg_match('/^(下一章|下一节|下一话|下章)$/u', $text)) {
                $hasNextChapter = true;
            }

            if ($nextPage === null && preg_match('/^(下一页|下页|下一张)(\s*[（(]?|$)/u', $text)) {
                $nextPage = Http::absolute($baseUrl, $anchor->getAttribute('href'));
            }
        }

        return $nextPage;
    }

    /**
     * 祖先节点签名（最多 3 层，tag + id + 首个 class），用于把同类章节链接分组。
     */
    private static function ancestorSignature(DOMNode $node): string
    {
        // 从节点往上收集最多 4 层（含自身）
        $current = $node;
        $chain = [];

        while (count($chain) < 4 && $current instanceof DOMElement) {
            $chain[] = $current;
            $current = $current->parentNode;
        }

        foreach ($chain as $element) {
            $signature = $element->tagName;

            if (($id = $element->getAttribute('id')) !== '') {
                $signature .= '#' . $id;
            } elseif (($class = trim($element->getAttribute('class'))) !== '') {
                $signature .= '.' . explode(' ', $class)[0];
            }

            $parts[] = $signature;
        }

        return implode('<', $parts);
    }
}
