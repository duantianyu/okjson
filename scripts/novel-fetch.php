<?php

/**
 * 小说下载任务（后台进程）。
 *
 * 由 NovelController 用 nohup 启动，给书名后自动搜索可用站点、识别章节目录、抓取正文：
 *   php scripts/novel-fetch.php --name=诡秘之主 --out=/path/诡秘之主.txt --dir=/path/job
 *
 * 进度打到 stdout（启动时重定向到 progress.log），最终状态写到 --dir 下的 status.json：
 *   running / done（含 file、size）/ failed（含 message）
 */

declare(strict_types=1);

use App\Novel\AutoNovel;
use App\Novel\Bootstrap;

require dirname(__DIR__) . '/vendor/autoload.php';

set_time_limit(0);
ini_set('memory_limit', '-1');
date_default_timezone_set('Asia/Shanghai');

Bootstrap::silenceVendorDeprecations();

$opt = getopt('', ['name:', 'out:', 'dir:', 'start:', 'end:']);

$name = trim((string) ($opt['name'] ?? ''));
$out = (string) ($opt['out'] ?? '');
$dir = rtrim((string) ($opt['dir'] ?? ''), '/');
$start = (int) ($opt['start'] ?? 0);
$end = (int) ($opt['end'] ?? 0);

if ($name === '' || $out === '' || $dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "参数不完整：需要 --name、--out、--dir\n");
    exit(2);
}

$statusFile = $dir . '/status.json';

$writeStatus = static function (array $payload) use ($statusFile): void {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    file_put_contents($statusFile, (string) $json, LOCK_EX);
};

$say = static function (string $line): void {
    echo $line, PHP_EOL;
    flush();
};

$writeStatus(['status' => 'running', 'name' => $name, 'started_at' => time()]);

$site = '';
$total = 0;

try {
    $auto = new AutoNovel('', $out);
    $auto->start = $start;
    $auto->end = $end;

    $say('开始搜索：' . $name);

    $found = $auto->findBook($name);

    if ($found === null) {
        throw new RuntimeException('没有找到可用的小说站点，换个书名或稍后重试');
    }

    $chapters = $found['chapters'];
    $total = count($chapters);
    $site = (string) ($found['site'] ?? $found['url']);

    $say('选定站点：' . $site);
    $say('识别到章节：' . $total . ' 章');
    $say('开始抓取正文...');

    $writeStatus([
        'status' => 'running',
        'name' => $name,
        'site' => $site,
        'total' => $total,
        'started_at' => time(),
    ]);

    $auto->getChapters($chapters);

    clearstatcache(true, $out);
    $size = is_file($out) ? (int) filesize($out) : 0;

    if ($size <= 0) {
        throw new RuntimeException('正文没有抓到内容，可能站点结构有变化');
    }

    $say('完成：' . basename($out) . '（' . number_format($size / 1024, 0) . ' KB）');

    $writeStatus([
        'status' => 'done',
        'name' => $name,
        'site' => $site,
        'total' => $total,
        'file' => $out,
        'size' => $size,
        'finished_at' => time(),
    ]);
} catch (Throwable $e) {
    $say('失败：' . $e->getMessage());

    $writeStatus([
        'status' => 'failed',
        'name' => $name,
        'site' => $site,
        'total' => $total,
        'message' => $e->getMessage(),
        'finished_at' => time(),
    ]);

    exit(1);
}
