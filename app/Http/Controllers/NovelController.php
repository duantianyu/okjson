<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * 小说下载：输入书名 → 后台进程跑抓取任务 → 前端轮询进度 → 下载 txt。
 */
class NovelController extends Controller
{
    /** job id 固定 16 位十六进制，避免路径穿越 */
    private const JOB_PATTERN = '/^[a-f0-9]{16}$/';

    /** 全局同时运行的最大任务数 */
    private const MAX_RUNNING = 5;

    /** 未完成任务目录保留时长（秒） */
    private const JOB_TTL = 86400;

    /** 已完成任务目录保留时长（秒）——近期下载列表要能点开 */
    private const DONE_TTL = 604800;

    /** 近期下载最多保留的任务数 */
    private const MAX_RECENT = 30;

    /** 没有进度更新的最长容忍时间（秒），超过视为进程已中断 */
    private const STALE_SECONDS = 600;

    /**
     * 启动一个抓取任务（全局最多 5 个并发）
     */
    public function search(Request $request)
    {
        $name = $this->cleanName((string) $request->input('name', ''));

        if ($name === '' || mb_strlen($name) > 60) {
            return response()->json(['status' => 'fail', 'msg' => '请输入 1-60 个字的小说名称'], 422);
        }

        $start = (int) $request->input('start', 0);
        $end = (int) $request->input('end', 0);

        // 计数与创建必须在同一把锁内，避免并发请求同时挤进来
        return $this->withLock(function () use ($name, $start, $end) {
            $running = $this->runningJobs();

            if (count($running) >= self::MAX_RUNNING) {
                return response()->json([
                    'status' => 'fail',
                    'msg' => '当前已有 ' . self::MAX_RUNNING . ' 个抓取任务正在进行，请等其中一个完成后再搜索',
                ], 429);
            }

            $this->cleanup();

            $job = bin2hex(random_bytes(8));
            $dir = $this->jobDir($job);

            File::ensureDirectoryExists($dir);

            $out = $dir . '/' . $name . '.txt';
            $log = $dir . '/progress.log';

            File::put($log, '');
            $this->writeStatus($job, ['status' => 'pending', 'name' => $name, 'started_at' => time()]);

            $command = implode(' ', [
                escapeshellarg($this->phpBinary()),
                escapeshellarg(base_path('scripts/novel-fetch.php')),
                '--name=' . escapeshellarg($name),
                '--out=' . escapeshellarg($out),
                '--dir=' . escapeshellarg($dir),
                '--start=' . $start,
                '--end=' . $end,
            ]);

            if (!$this->launch($command, $log, $dir . '/pid')) {
                $this->writeStatus($job, ['status' => 'failed', 'name' => $name, 'message' => '服务器无法启动后台任务（exec/proc_open 被禁用）']);

                return response()->json(['status' => 'fail', 'msg' => '服务器无法启动后台任务，请联系管理员'], 500);
            }

            return response()->json([
                'status'  => 'ok',
                'job'     => $job,
                'name'    => $name,
                'running' => count($running) + 1,
                'limit'   => self::MAX_RUNNING,
            ]);
        });
    }

    /**
     * 任务列表：进行中的任务 + 近期已下载
     */
    public function tasks()
    {
        return response()->json([
            'limit'   => self::MAX_RUNNING,
            'running' => $this->runningJobs(),
            'recent'  => $this->recentJobs(),
        ]);
    }

    /**
     * 删除一个任务（含进行中的任务：先尝试终止后台进程，再删目录）
     */
    public function destroy(string $job)
    {
        if (!$this->validJob($job) || !is_dir($this->jobDir($job))) {
            return response()->json(['status' => 'fail', 'msg' => '任务不存在或已过期'], 404);
        }

        $this->stopProcess($job);
        File::deleteDirectory($this->jobDir($job));

        return response()->json(['status' => 'ok']);
    }

    /**
     * 轮询进度：返回 offset 之后新增的日志行 + 任务状态
     */
    public function progress(Request $request)
    {
        $job = (string) $request->query('job', '');

        if (!$this->validJob($job)) {
            return response()->json(['status' => 'fail', 'msg' => '任务不存在或已过期'], 404);
        }

        $status = $this->readStatus($job);
        $offset = max(0, (int) $request->query('offset', 0));
        $all = $this->readLines($job);
        $lines = array_slice($all, $offset);
        $offset = count($all);

        // 状态是 running 但日志长时间没更新：进程多半被杀了
        if (($status['status'] ?? '') === 'running' && $this->isStale($job)) {
            $status = [
                'status'  => 'failed',
                'name'    => $status['name'] ?? '',
                'message' => '任务超时或已中断，请重新搜索',
            ];

            $this->writeStatus($job, $status);
        }

        [$done, $total, $chapter] = $this->parseProgress($all, $status);

        $payload = [
            'status'  => $status['status'] ?? 'running',
            'name'    => $status['name'] ?? '',
            'site'    => $status['site'] ?? '',
            'lines'   => $lines,
            'offset'  => $offset,
            'done'    => $done,
            'total'   => $total,
            'chapter' => $chapter,
            'size'    => $status['size'] ?? 0,
        ];

        if ($payload['status'] === 'done') {
            $payload['download'] = route('novel.download', ['job' => $job]);
            $payload['filename'] = ($status['name'] ?? 'novel') . '.txt';
        } elseif ($payload['status'] === 'failed') {
            $payload['msg'] = $status['message'] ?? '下载失败';
        }

        return response()->json($payload);
    }

    /**
     * 下载生成的 txt
     */
    public function download(string $job)
    {
        if (!$this->validJob($job)) {
            abort(404);
        }

        $status = $this->readStatus($job);

        if (($status['status'] ?? '') !== 'done' || empty($status['file'])) {
            abort(404);
        }

        $dir = realpath($this->jobDir($job));
        $file = realpath((string) $status['file']);

        // 只允许下载任务目录内的文件
        if ($dir === false || $file === false || !str_starts_with($file, $dir . DIRECTORY_SEPARATOR) || !is_file($file)) {
            abort(404);
        }

        $filename = ($status['name'] ?? 'novel') . '.txt';

        $response = response()->download($file, $filename, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);

        // 中文文件名：老客户端用 ASCII 兜底名，现代浏览器用 filename*
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            'novel-' . $job . '.txt'
        ));

        return $response;
    }

    /**
     * 书名清洗：去掉路径分隔符、控制字符和文件系统非法字符
     */
    private function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = preg_replace('/[\\\\\/:*?"<>|]/u', '', $name) ?? '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';

        return trim($name);
    }

    private function jobDir(string $job): string
    {
        return storage_path('app/novel/' . $job);
    }

    private function validJob(string $job): bool
    {
        return (bool) preg_match(self::JOB_PATTERN, $job) && is_dir($this->jobDir($job));
    }

    private function readStatus(string $job): array
    {
        $file = $this->jobDir($job) . '/status.json';

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function writeStatus(string $job, array $payload): void
    {
        File::put(
            $this->jobDir($job) . '/status.json',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /** @return array<int, string> */
    private function readLines(string $job): array
    {
        $log = $this->jobDir($job) . '/progress.log';

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    private function isStale(string $job): bool
    {
        $dir = $this->jobDir($job);
        $times = [];

        foreach (['status.json', 'progress.log'] as $file) {
            clearstatcache(true, $dir . '/' . $file);

            if (is_file($dir . '/' . $file)) {
                $times[] = (int) filemtime($dir . '/' . $file);
            }
        }

        if ($times === []) {
            return true;
        }

        return time() - max($times) > self::STALE_SECONDS;
    }

    /**
     * 所有正在进行的任务（顺带把僵死任务标成 failed）
     *
     * @return array<int, array<string, mixed>>
     */
    private function runningJobs(): array
    {
        $jobs = [];

        foreach ($this->jobDirectories() as $dir) {
            $job = basename($dir);
            $status = $this->readStatus($job);
            $state = $status['status'] ?? '';

            if (!in_array($state, ['pending', 'running'], true)) {
                continue;
            }

            if ($this->isStale($job)) {
                $this->writeStatus($job, [
                    'status'      => 'failed',
                    'name'        => $status['name'] ?? '',
                    'message'     => '任务超时或已中断，请重新搜索',
                    'finished_at' => time(),
                ]);

                continue;
            }

            [$done, $total, $chapter] = $this->parseProgress($this->readLines($job), $status);

            $jobs[] = [
                'job'        => $job,
                'name'       => $status['name'] ?? '',
                'site'       => $status['site'] ?? '',
                'done'       => $done,
                'total'      => $total,
                'chapter'    => $chapter,
                'started_at' => (int) ($status['started_at'] ?? 0),
            ];
        }

        usort($jobs, static fn (array $a, array $b) => $b['started_at'] <=> $a['started_at']);

        return $jobs;
    }

    /**
     * 近期已下载列表
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentJobs(): array
    {
        $jobs = [];

        foreach ($this->jobDirectories() as $dir) {
            $job = basename($dir);
            $status = $this->readStatus($job);

            if (($status['status'] ?? '') !== 'done' || empty($status['file'])) {
                continue;
            }

            $file = realpath((string) $status['file']);
            $root = realpath($dir);

            // 文件已被清理的不展示，避免给出 404 链接
            if ($file === false || $root === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
                continue;
            }

            $jobs[] = [
                'job'         => $job,
                'name'        => $status['name'] ?? '',
                'site'        => $status['site'] ?? '',
                'total'       => (int) ($status['total'] ?? 0),
                'size'        => (int) ($status['size'] ?? filesize($file)),
                'finished_at' => (int) ($status['finished_at'] ?? filemtime($file)),
                'download'    => route('novel.download', ['job' => $job]),
            ];
        }

        usort($jobs, static fn (array $a, array $b) => $b['finished_at'] <=> $a['finished_at']);

        return array_slice($jobs, 0, 20);
    }

    /** @return array<int, string> */
    private function jobDirectories(): array
    {
        $root = storage_path('app/novel');

        if (!is_dir($root)) {
            return [];
        }

        $dirs = [];

        foreach (File::directories($root) as $dir) {
            if (preg_match(self::JOB_PATTERN, basename($dir))) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    /**
     * 从「12/1385  第十二章 标题  3188 字」进度行里取章节数、总数与当前章节名
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function parseProgress(array $lines, array $status): array
    {
        $done = 0;
        $total = (int) ($status['total'] ?? 0);
        $chapter = '';

        foreach ($lines as $line) {
            if (!preg_match('/^(\d+)\s*\/\s*(\d+)\s+(.+)$/u', (string) $line, $m)) {
                continue;
            }

            $done = (int) $m[1];
            $total = (int) $m[2];
            // 去掉行尾的字数标注（可能带「偏短」备注）
            $chapter = trim((string) preg_replace('/\s+\d+\s*字.*$/u', '', $m[3]));
        }

        return [$done, $total, $chapter];
    }

    /**
     * 全局互斥锁：保证「检查并发数 + 创建任务」不会被并发请求穿透
     */
    private function withLock(callable $callback): mixed
    {
        $lock = storage_path('app/novel/.lock');
        File::ensureDirectoryExists(dirname($lock));

        $handle = @fopen($lock, 'c');

        if ($handle === false) {
            return $callback();
        }

        try {
            flock($handle, LOCK_EX);

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 后台启动抓取进程，不等待抓取结束
     *
     * 注意：不能用 exec()——它会等 shell 和后台子进程全部结束，请求会挂住十几分钟。
     * proc_open + 文件描述符只等外层 shell 退出（命令已 & 到后台），立刻返回。
     */
    private function launch(string $command, string $log, string $pidFile): bool
    {
        // exec 让后台子 shell 直接变成 php 进程，$! 才是抓取进程的真实 pid，
        // 删除任务时才能按 pid 停掉它，避免目录删了进程还在写文件。
        $full = 'cd ' . escapeshellarg(base_path()) . ' && exec nohup ' . $command
            . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null & echo $! > ' . escapeshellarg($pidFile);

        if (function_exists('proc_open')) {
            $process = @proc_open(
                $full,
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );

            if (is_resource($process)) {
                proc_close($process);

                return true;
            }
        }

        if (function_exists('exec')) {
            @exec($full);

            return true;
        }

        return false;
    }

    /**
     * 终止抓取进程：优先用 posix，必要时退回 kill 命令
     */
    private function stopProcess(string $job): void
    {
        $pidFile = $this->jobDir($job) . '/pid';

        if (!is_file($pidFile)) {
            return;
        }

        $pid = (int) trim((string) file_get_contents($pidFile));
        @unlink($pidFile);

        if ($pid <= 1) {
            return;
        }

        if (function_exists('posix_kill')) {
            @posix_kill($pid, 15); // SIGTERM

            return;
        }

        if (function_exists('exec')) {
            @exec('kill -TERM ' . $pid . ' 2>/dev/null');
        }
    }

    private function phpBinary(): string
    {
        $configured = trim((string) config('novel.php_binary', ''));

        if ($configured !== '') {
            return $configured;
        }

        if (in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return PHP_BINARY;
        }

        $candidate = PHP_BINDIR . '/php';

        return is_file($candidate) ? $candidate : 'php';
    }

    /**
     * 清理过期任务目录：未完成的 24 小时，已完成的 7 天
     */
    private function cleanup(): void
    {
        $doneJobs = [];

        foreach ($this->jobDirectories() as $dir) {
            $job = basename($dir);
            $status = $this->readStatus($job);
            $isDone = ($status['status'] ?? '') === 'done' && !empty($status['file']);
            $reference = $isDone
                ? (int) ($status['finished_at'] ?? filemtime($dir))
                : (int) filemtime($dir);
            $ttl = $isDone ? self::DONE_TTL : self::JOB_TTL;

            if (time() - $reference < $ttl) {
                if ($isDone) {
                    $doneJobs[$job] = $reference;
                }

                continue;
            }

            File::deleteDirectory($dir);
        }

        // 近期下载只留最新的若干本，防止目录无限增长
        arsort($doneJobs);

        foreach (array_slice(array_keys($doneJobs), self::MAX_RECENT) as $job) {
            File::deleteDirectory($this->jobDir($job));
        }
    }
}
