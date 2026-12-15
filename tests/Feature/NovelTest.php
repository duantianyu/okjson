<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class NovelTest extends TestCase
{
    /** @var array<int, string> 测试期间创建的 job 目录 */
    private array $jobs = [];

    protected function tearDown(): void
    {
        foreach ($this->jobs as $job) {
            File::deleteDirectory(storage_path('app/novel/' . $job));
        }

        $this->jobs = [];

        parent::tearDown();
    }

    /**
     * 造一个任务目录（不起真实抓取进程）
     */
    private function makeJob(array $status, string $log = ''): string
    {
        $job = bin2hex(random_bytes(8));
        $dir = storage_path('app/novel/' . $job);

        File::ensureDirectoryExists($dir);
        File::put($dir . '/status.json', (string) json_encode($status, JSON_UNESCAPED_UNICODE));
        File::put($dir . '/progress.log', $log);

        $this->jobs[] = $job;

        return $job;
    }

    public function test_empty_name_is_rejected(): void
    {
        $this->postJson('/novel/search', ['name' => '   '])
            ->assertStatus(422)
            ->assertJson(['status' => 'fail']);
    }

    public function test_unknown_job_returns_404(): void
    {
        $this->getJson('/novel/progress?job=deadbeefdeadbeef')->assertStatus(404);
        $this->getJson('/novel/progress?job=../../etc')->assertStatus(404);
    }

    public function test_progress_returns_new_lines_only(): void
    {
        $job = $this->makeJob(
            ['status' => 'running', 'name' => '测试小说', 'site' => '示例站', 'total' => 100],
            "开始搜索：测试小说\n探测 [360] https://example.com/book\n"
            . "1/100  第一章 开始  3188 字\n2/100  第二章 继续  2960 字\n"
        );

        $first = $this->getJson('/novel/progress?job=' . $job . '&offset=0')->assertOk();

        $first->assertJson([
            'status'  => 'running',
            'name'    => '测试小说',
            'site'    => '示例站',
            'total'   => 100,
            'done'    => 2,
            'chapter' => '第二章 继续',
            'offset'  => 4,
        ]);

        $this->assertCount(4, $first->json('lines'));

        // 不能把服务器上的绝对路径返回给前端
        $this->assertArrayNotHasKey('file', $first->json());
        $this->assertStringNotContainsString(storage_path(), json_encode($first->json(), JSON_UNESCAPED_UNICODE));

        $second = $this->getJson('/novel/progress?job=' . $job . '&offset=4')->assertOk();

        $this->assertCount(0, $second->json('lines'));
        $this->assertSame(4, $second->json('offset'));
        // 没有新日志时也要能带回当前章节
        $this->assertSame('第二章 继续', $second->json('chapter'));
    }

    public function test_finished_job_offers_download(): void
    {
        $job = $this->makeJob(['status' => 'running', 'name' => '测试小说', 'total' => 2]);
        $file = storage_path('app/novel/' . $job . '/测试小说.txt');

        File::put($file, "第一章 开始\n正文内容\n");
        File::put(storage_path('app/novel/' . $job . '/status.json'), (string) json_encode([
            'status' => 'done',
            'name'   => '测试小说',
            'total'  => 2,
            'file'   => $file,
            'size'   => strlen("第一章 开始\n正文内容\n"),
        ], JSON_UNESCAPED_UNICODE));

        $progress = $this->getJson('/novel/progress?job=' . $job . '&offset=0')->assertOk();

        $progress->assertJson([
            'status'   => 'done',
            'filename' => '测试小说.txt',
        ]);

        $this->assertSame(route('novel.download', ['job' => $job]), $progress->json('download'));

        $response = $this->get('/novel/download/' . $job);

        $response->assertOk();
        $this->assertSame("第一章 开始\n正文内容\n", $response->streamedContent());

        $disposition = $response->headers->get('Content-Disposition');

        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString(rawurlencode('测试小说.txt'), $disposition);
    }

    public function test_download_outside_job_dir_is_blocked(): void
    {
        $job = $this->makeJob([
            'status' => 'done',
            'name'   => '恶意路径',
            'file'   => '/etc/hosts',
            'size'   => 10,
        ]);

        $this->get('/novel/download/' . $job)->assertNotFound();
    }

    public function test_stale_running_job_is_marked_failed(): void
    {
        $job = $this->makeJob(['status' => 'running', 'name' => '测试小说', 'total' => 10], "1/10 ok\n");
        $dir = storage_path('app/novel/' . $job);
        $old = time() - 1200;

        touch($dir . '/status.json', $old);
        touch($dir . '/progress.log', $old);

        $this->getJson('/novel/progress?job=' . $job . '&offset=0')
            ->assertOk()
            ->assertJson(['status' => 'failed']);

        $status = json_decode((string) file_get_contents($dir . '/status.json'), true);

        $this->assertSame('failed', $status['status']);
    }

    public function test_tasks_list_shows_running_and_recent_jobs(): void
    {
        $running = $this->makeJob(
            ['status' => 'running', 'name' => '进行中', 'site' => '示例站', 'total' => 100, 'started_at' => time()],
            "3/100  第三章 测试  2000 字\n"
        );

        $doneJob = $this->makeJob(['status' => 'running', 'name' => '已download', 'total' => 2]);
        $file = storage_path('app/novel/' . $doneJob . '/已download.txt');
        File::put($file, "正文内容\n");
        File::put(storage_path('app/novel/' . $doneJob . '/status.json'), (string) json_encode([
            'status' => 'done', 'name' => '已download', 'total' => 2,
            'file' => $file, 'size' => 9, 'finished_at' => time(),
        ], JSON_UNESCAPED_UNICODE));

        $response = $this->getJson('/novel/tasks')->assertOk();

        $response->assertJson(['limit' => 5]);

        $runningRows = collect($response->json('running'))->firstWhere('job', $running);
        $this->assertNotNull($runningRows);
        $this->assertSame('进行中', $runningRows['name']);
        $this->assertSame(3, $runningRows['done']);
        $this->assertSame(100, $runningRows['total']);
        $this->assertSame('第三章 测试', $runningRows['chapter']);

        $recentRows = collect($response->json('recent'))->firstWhere('job', $doneJob);
        $this->assertNotNull($recentRows);
        $this->assertSame('已download', $recentRows['name']);
        $this->assertSame(route('novel.download', ['job' => $doneJob]), $recentRows['download']);

        // 列表里不能泄露服务器绝对路径
        $this->assertStringNotContainsString(storage_path(), json_encode($response->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_tasks_skips_done_jobs_without_file(): void
    {
        $job = $this->makeJob(['status' => 'done', 'name' => '残缺任务', 'file' => '/tmp/not-exists.txt', 'size' => 10]);

        $response = $this->getJson('/novel/tasks')->assertOk();

        $this->assertNull(collect($response->json('recent'))->firstWhere('job', $job));
    }

    public function test_delete_job_removes_task_and_its_file(): void
    {
        $job = $this->makeJob(
            ['status' => 'running', 'name' => '待删除', 'total' => 10, 'started_at' => time()],
            "1/10  第一章  1000 字\n"
        );
        $dir = storage_path('app/novel/' . $job);
        File::put($dir . '/待删除.txt', "正文\n");

        $this->deleteJson('/novel/tasks/' . $job)->assertOk()->assertJson(['status' => 'ok']);

        $this->assertDirectoryDoesNotExist($dir);

        $response = $this->getJson('/novel/tasks')->assertOk();
        $this->assertNull(collect($response->json('running'))->firstWhere('job', $job));
        $this->assertNull(collect($response->json('recent'))->firstWhere('job', $job));
    }

    public function test_delete_job_rejects_bad_job_id(): void
    {
        $this->deleteJson('/novel/tasks/../../etc')->assertStatus(404);
        $this->deleteJson('/novel/tasks/deadbeefdeadbeef')->assertStatus(404);
    }

    public function test_search_is_rejected_when_five_jobs_running(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeJob([
                'status' => 'running', 'name' => '并发任务' . $i,
                'total' => 10, 'started_at' => time(),
            ], "1/10  第一章  1000 字\n");
        }

        $this->postJson('/novel/search', ['name' => '第六本'])
            ->assertStatus(429)
            ->assertJson(['status' => 'fail'])
            ->assertJsonPath('msg', '当前已有 5 个抓取任务正在进行，请等其中一个完成后再搜索');
    }
}
