<?php

namespace App\Novel;

use DiDom\Document;
use RuntimeException;

/**
 * 通过搜索引擎（搜狗 / 360）找小说站。
 *
 * 设计说明：bing/百度/duckduckgo 在无登录态的裸请求下要么弹验证要么返回缓存页，
 * 搜狗和 360 对裸请求最宽容，实测可拿到真实结果和直链。
 */
final class NovelFinder
{
    /**
     * 搜索源，可按需增删。result 为结果标题链接的 CSS 选择器。
     */
    public static array $providers = [
        // Bing 用裸书名效果好；带"笔趣阁/全文阅读"等词反而会退化成单字词典结果
        ['name' => 'bing', 'url' => 'https://cn.bing.com/search?q={q}', 'result' => 'li.b_algo h2 a', 'queries' => ['{name}']],
        ['name' => 'sogou', 'url' => 'https://www.sogou.com/web?query={q}', 'result' => 'h3 a[href]'],
        ['name' => '360', 'url' => 'https://www.so.com/s?q={q}', 'result' => 'h3 a[href]'],
    ];

    /** 每个搜索源最多探测多少个候选站点 */
    public static int $maxCandidates = 8;

    /** 章节数达到该值才认为找到了完整目录 */
    public static int $minChapters = 20;

    /** 排除非小说站（百科/词典/问答/视频/正版付费站等） */
    private const BLOCKED_HOSTS = [
        'readnovel.com', 'yousuu.com', 'baike.baidu.com', 'baike.so.com', 'zhihu.com', 'zhuanlan.zhihu.com', 'douban.com',
        'zdic.net', 'hanyuguoxue.com', 'gushici.net', 'chagushici.com', 'hanzipi.com', 'hgcha.com',
        'wenku.baidu.com', 'tieba.baidu.com', 'zhidao.baidu.com', 'weibo.com', 'weixin.qq.com',
        'v.qq.com', 'bilibili.com', 'iqiyi.com', 'youku.com', 'douyu.com',
        'qidian.com', 'zongheng.com', '17k.com', 'jjwxc.net', 'ciweimao.com',
        'book.qq.com', 'chuangshi.qq.com', 'xs8.cn', 'i.360.cn', 'roll.sohu.com', 'hongxiu.com',
        'github.com', 'stackoverflow.com', 'csdn.net', 'jianshu.com', 'segmentfault.com',
        'baidu.com/link', 'sogou.com/link', 'so.com/link',
    ];

    /** 标题里出现这些词的候选加分 */
    private const TITLE_HINTS = [
        '全文阅读', '最新章节', '章节目录', '无弹窗', '笔趣', '小说', '目录', 'txt', 'TXT',
    ];

    /** 域名里出现这些特征的是典型免费小说站，额外加分 */
    private const PREFERRED_HOSTS = [
        'biquge', 'biqiuge', 'bqg', 'xbiquge', 'iqiqw', '69shu', 'shuquge', 'booktxt',
        'quanben', 'xinwanben', 'beiquge', 'ddxsku', 'piaotia', 'kakwen',
        'bibiweige', 'bibiw', 'txtnovel', 'xbiquwx', 'wxsu', 'viviyiw', 'sqsxs',
    ];

    /** 排除典型视频/电视剧站点 */
    private const BLOCKED_TITLE_WORDS = [
        '电视剧', '大结局', '剧情介绍', '演员表', '播出时间', '动漫',
        '第三季', '第二季', '第四季', '第五季', '同人', '漫画版', '广播剧', '改编版',
        '反馈', '登录', '烂尾了',
    ];

    /**
     * 搜索书名，返回按优先级排序的候选站点（不保证可用，需逐个探测）。
     *
     * @return array<int, array{url: string, title: string, provider: string, score: int}>
     */
    /** 多组搜索词，提高候选多样性 */
    private const QUERY_TEMPLATES = [
        '"{name}" 小说 目录 全文阅读',
        '"{name}" 笔趣阁 无弹窗',
        '"{name}" 章节列表 最新章节',
    ];

    public static function search(string $bookName): array
    {
        if (trim($bookName) === '') {
            throw new RuntimeException('书名为空');
        }

        $candidates = [];
        $seenUrls = [];

        foreach (self::$providers as $provider) {
            $queries = $provider['queries'] ?? self::QUERY_TEMPLATES;

            foreach ($queries as $index => $template) {
                $query = str_replace('{name}', '"' . $bookName . '"', $template);
                $providerUrl = str_replace('{q}', rawurlencode($query), $provider['url']);

                echo '搜索源 ' . $provider['name'] . '（第 ' . ($index + 1) . '/' . count($queries) . ' 组关键词）…';
                flush();

                try {
                    $results = self::collectResults($providerUrl, $provider['result']);
                } catch (RuntimeException $e) {
                    echo ' 不可用：' . $e->getMessage() . PHP_EOL;

                    continue; // 这一组关键词失败不影响其他关键词
                }

                echo ' 拿到 ' . count($results) . ' 条结果' . PHP_EOL;

                foreach ($results as $item) {
                    if (isset($seenUrls[$item['url']])) {
                        continue;
                    }

                    $seenUrls[$item['url']] = true;
                    $candidates[] = [
                        'url' => $item['url'],
                        'title' => $item['title'],
                        'provider' => $provider['name'],
                    ];
                }
            }
        }

        // 搜索引擎跳转链接有时效性，需要立刻解析出真实落地 URL；但每条都要真下载一次
        // 页面，几十条全解析会把"搜索"阶段拖到几分钟。先按标题粗排，只解析最有希望的一批。
        usort($candidates, static fn (array $a, array $b) => self::titleScore($b['title'], $bookName)
            <=> self::titleScore($a['title'], $bookName));

        $shortlist = array_slice($candidates, 0, max(12, self::$maxCandidates * 3));
        $total = count($shortlist);

        echo '解析候选站点（' . $total . ' 个）…' . PHP_EOL;

        $originalTimeout = Http::$timeout;
        Http::$timeout = 8;   // 跳转解析只是探路，别在慢站点上耗 20 秒

        foreach ($shortlist as $index => &$candidate) {
            try {
                $candidate['url'] = Http::effectiveUrl($candidate['url']);
            } catch (\Throwable) {
                // 解析失败保留原 URL，探测阶段会处理
            }

            if (($index + 1) % 5 === 0 || $index + 1 === $total) {
                echo '  已解析 ' . ($index + 1) . '/' . $total . PHP_EOL;
                flush();
            }
        }

        unset($candidate);

        Http::$timeout = $originalTimeout;

        // 去重（不同跳转链接可能落同一站点）
        $unique = [];
        $seenHosts = [];

        foreach ($shortlist as $candidate) {
            $host = parse_url($candidate['url'], PHP_URL_HOST) ?? '';
            $key = $host . parse_url($candidate['url'], PHP_URL_PATH ?? '');

            if ($host !== '' && isset($seenHosts[$key])) {
                continue;
            }

            $seenHosts[$key] = true;
            $unique[] = $candidate;
        }

        // 打分排序（跳转已解析，这里用的是真实域名）
        $scored = [];

        foreach ($unique as $candidate) {
            $score = self::score(['url' => $candidate['url'], 'title' => $candidate['title']], $bookName);

            if ($score <= 0) {
                continue;
            }

            $candidate['score'] = $score;
            $scored[] = $candidate;
        }

        $candidates = $scored;

        // 分数高的在前，同分保持搜索顺序
        usort($candidates, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($candidates, 0, self::$maxCandidates * count(self::$providers) * 2);
    }

    /**
     * 只看标题的粗排分数（不含域名判断，跳转链接解析前用）。
     */
    private static function titleScore(string $title, string $bookName): int
    {
        $score = 1;

        foreach (self::BLOCKED_TITLE_WORDS as $word) {
            if (str_contains($title, $word)) {
                return 0;
            }
        }

        foreach (self::TITLE_HINTS as $hint) {
            if (str_contains($title, $hint)) {
                $score++;
            }
        }

        if ($bookName !== '' && str_contains($title, $bookName)) {
            $score += 2;
        }

        return $score;
    }

    /**
     * 逐个探测候选站点，返回第一个能识别出完整目录的。
     *
     * @return array{url: string, chapters: array}|null
     */
    public static function probe(string $bookName, int $maxCandidates = 10): ?array
    {
        $tried = 0;
        $hosts = [];

        foreach (self::search($bookName) as $candidate) {
            if ($tried >= $maxCandidates) {
                break;
            }

            $host = parse_url($candidate['url'], PHP_URL_HOST) ?? '';

            // 同一站点试一次就够：搜索结果经常给同一本书的好几个章节页
            if ($host !== '' && isset($hosts[$host])) {
                continue;
            }

            $hosts[$host] = true;
            $tried++;

            echo "探测 [{$candidate['provider']}] {$candidate['url']} ({$candidate['title']})" . PHP_EOL;

            $auto = null;
            $found = null;

            foreach (self::catalogCandidates($candidate['url']) as $catalogUrl) {
                try {
                    $auto = new AutoNovel($catalogUrl);
                    $found = $auto->findByUrl($catalogUrl);
                } catch (\Throwable $e) {
                    echo "  不可用：{$e->getMessage()}" . PHP_EOL;

                    continue;
                }

                if ($found !== null) {
                    break;
                }
            }

            if ($found === null || $auto === null) {
                echo "  未识别出章节目录" . PHP_EOL;

                continue;
            }

            // 目录能识别不代表正文能读：JS 渲染站点正文是动态的，
            // 付费试读站只有开头几章完整、后面全是摘要。按全书位置抽样验证。
            echo '  目录共 ' . count($found['chapters']) . ' 章，抽样验证正文完整性...' . PHP_EOL;

            $profile = $auto->contentProfile($found['chapters']);
            $detail = [];

            foreach ($profile['rows'] as $row) {
                $detail[] = $row['title'] . ' ' . $row['chars'] . ' 字';
            }

            if (!$profile['ok']) {
                echo '  正文不完整（' . implode('、', $detail) . '），疑似付费试读站，换下一个' . PHP_EOL;

                continue;
            }

            echo '  可用！抽样：' . implode('、', $detail) . PHP_EOL;

            return [
                'url' => $found['url'],
                'chapters' => $found['chapters'],
                'site' => $candidate['title'],
            ];
        }

        return null;
    }

    /**
     * 候选 URL 及它的"上一级"地址。
     *
     * 搜索结果常常直接指向某一章（/txt/75245/14153312.html），
     * 而目录在上一级（/txt/75245/），识别失败时退回上一级再试。
     *
     * @return array<int, string>
     */
    private static function catalogCandidates(string $url): array
    {
        $urls = [$url];
        $parts = parse_url($url);

        if (!isset($parts['scheme'], $parts['host'])) {
            return $urls;
        }

        $path = $parts['path'] ?? '/';
        $parent = preg_replace('#/[^/]+$#', '/', rtrim($path, '/'));

        if ($parent === null || $parent === '' || $parent === $path) {
            return $urls;
        }

        $base = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $parentUrl = $base . $parent;

        if ($parentUrl !== $url) {
            $urls[] = $parentUrl;
        }

        return $urls;
    }

    /**
     * 抓取一个搜索结果页并收集标题链接。
     *
     * @return array<int, array{url: string, title: string}>
     */
    private static function collectResults(string $searchUrl, string $resultSelector): array
    {
        $final = null;
        $html = Http::get($searchUrl, $final);
        $document = new Document($html);

        try {
            $links = $document->find($resultSelector) ?: [];
        } catch (\DiDom\Exceptions\InvalidSelectorException $e) {
            throw new RuntimeException("结果选择器错误：{$resultSelector}", 0, $e);
        }

        $results = [];

        foreach ($links as $link) {
            $title = trim(preg_replace('/\s+/u', ' ', $link->text()) ?? '');
            $href = (string) $link->attr('href');

            if ($title === '' || $href === '') {
                continue;
            }

            $absolute = Http::absolute($final ?? $searchUrl, $href);

            if ($absolute === null) {
                continue;
            }

            // 搜索引擎跳转链接在探测阶段会自动跟随，这里保留原样
            $results[] = ['url' => $absolute, 'title' => $title];
        }

        return $results;
    }

    /**
     * 候选打分：标题含小说关键词加分，黑名单域名直接淘汰。
     */
    private static function score(array $item, string $bookName): int
    {
        $host = parse_url($item['url'], PHP_URL_HOST) ?? '';

        foreach (self::BLOCKED_HOSTS as $blocked) {
            if (str_contains($host, trim($blocked))) {
                return 0;
            }
        }

        $title = $item['title'];
        $score = 1;

        // 电视剧/视频类直接淘汰
        foreach (self::BLOCKED_TITLE_WORDS as $word) {
            if (str_contains($title, $word)) {
                return 0;
            }
        }

        foreach (self::TITLE_HINTS as $hint) {
            if (str_contains($title, $hint)) {
                $score++;
            }
        }

        foreach (self::PREFERRED_HOSTS as $pattern) {
            if (str_contains($host, $pattern)) {
                $score += 3;

                break;
            }
        }

        if ($bookName !== '' && str_contains($title, $bookName)) {
            $score += 2;
        }

        // 移动版站点正文多是 JS 渲染，降权
        if (preg_match('/^m\./i', $host)) {
            $score -= 3;
        }

        return $score;
    }
}
