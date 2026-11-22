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
        ['name' => 'sogou', 'url' => 'https://www.sogou.com/web?query={q}', 'result' => 'h3 a[href]'],
        ['name' => '360', 'url' => 'https://www.so.com/s?q={q}', 'result' => 'h3 a[href]'],
    ];

    /** 每个搜索源最多探测多少个候选站点 */
    public static int $maxCandidates = 8;

    /** 章节数达到该值才认为找到了完整目录 */
    public static int $minChapters = 20;

    /** 排除非小说站（百科/词典/问答/视频/正版付费站等） */
    private const BLOCKED_HOSTS = [
        'baike.baidu.com', 'baike.so.com', 'zhihu.com', 'zhuanlan.zhihu.com', 'douban.com',
        'zdic.net', 'hanyuguoxue.com', 'gushici.net', 'chagushici.com', 'hanzipi.com', 'hgcha.com',
        'wenku.baidu.com', 'tieba.baidu.com', 'zhidao.baidu.com', 'weibo.com', 'weixin.qq.com',
        'v.qq.com', 'bilibili.com', 'iqiyi.com', 'youku.com', 'douyu.com',
        'qidian.com', 'zongheng.com', '17k.com', 'jjwxc.net', 'ciweimao.com',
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
        'quanben', 'readnovel', 'xinwanben', 'beiquge', 'ddxsku', 'piaotia', 'kakwen',
        'bibiweige', 'bibiw', 'txtnovel', 'xbiquwx', 'wxsu', 'viviyiw', 'sqsxs',
    ];

    /** 排除典型视频/电视剧站点 */
    private const BLOCKED_TITLE_WORDS = [
        '电视剧', '大结局', '剧情介绍', '演员表', '播出时间', '动漫',
        '第三季', '第二季', '第四季', '第五季', '同人', '漫画版', '广播剧', '改编版',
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
            foreach (self::QUERY_TEMPLATES as $template) {
                $query = str_replace('{name}', '"' . $bookName . '"', $template);
                $providerUrl = str_replace('{q}', rawurlencode($query), $provider['url']);

                try {
                    $results = self::collectResults($providerUrl, $provider['result']);
                } catch (RuntimeException $e) {
                    fwrite(STDERR, "搜索源 {$provider['name']} 不可用：{$e->getMessage()}" . PHP_EOL);

                    break; // 该搜索源整体不可用，换下一个源
                }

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

        // 搜索引擎跳转链接有时效性，先立刻批量解析出真实落地 URL
        foreach ($candidates as &$candidate) {
            try {
                $candidate['url'] = Http::effectiveUrl($candidate['url']);
            } catch (\Throwable) {
                // 解析失败保留原 URL，探测阶段会处理
            }
        }

        unset($candidate);

        // 去重（不同跳转链接可能落同一站点）
        $unique = [];
        $seenHosts = [];

        foreach ($candidates as $candidate) {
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
     * 逐个探测候选站点，返回第一个能识别出完整目录的。
     *
     * @return array{url: string, chapters: array}|null
     */
    public static function probe(string $bookName, int $maxCandidates = 6): ?array
    {
        $tried = 0;

        foreach (self::search($bookName) as $candidate) {
            if ($tried >= $maxCandidates) {
                break;
            }

            $tried++;

            echo "探测 [{$candidate['provider']}] {$candidate['url']} ({$candidate['title']})" . PHP_EOL;

            try {
                $auto = new AutoNovel($candidate['url']);
                $found = $auto->findByUrl($candidate['url']);
            } catch (\Throwable $e) {
                fwrite(STDERR, "  不可用：{$e->getMessage()}" . PHP_EOL);

                continue;
            }

            if ($found !== null) {
                // 目录能识别不代表正文能读（JS 渲染站点目录是静态的、正文是动态的），先验证
                echo '  目录共 ' . count($found['chapters']) . ' 章，验证正文可读性...' . PHP_EOL;

                if (!$auto->canReadChapters($found['chapters'])) {
                    echo '  正文无法识别（可能是 JS 渲染站点），换下一个' . PHP_EOL;

                    continue;
                }

                echo '  可用！' . PHP_EOL;

                return [
                    'url' => $found['url'],
                    'chapters' => $found['chapters'],
                    'site' => $candidate['title'],
                ];
            }

            echo "  未识别出章节目录" . PHP_EOL;
        }

        return null;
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
