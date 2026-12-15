@extends('layout')

@section('meta')
<meta name="keywords" content="小说下载 - 在线JSON校验格式化工具">
<meta name="description" content="输入小说名称，自动搜索可用站点并抓取正文，生成 txt 文件。">
@stop

@section('title')
小说下载 - 在线JSON校验格式化工具(OK JSON)
@stop

@section('head_css')
<style>
    .novel-log {
        max-height: 420px;
        overflow: auto;
        background: #f7f7f7;
        color: #444;
        border: 1px solid #e3e3e3;
        border-radius: 3px;
        font-family: Menlo, Monaco, Consolas, "Courier New", monospace;
        font-size: 12px;
        line-height: 1.7;
        padding: 10px 12px;
        white-space: pre-wrap;
        word-break: break-all;
        margin-bottom: 12px;
    }

    .novel-meta .novel-chapter {
        color: #444;
    }

    .novel-form {
        max-width: 620px;
    }

    .novel-board {
        margin-top: 20px;
        border-top: 1px solid #eee;
        padding-top: 15px;
    }

    .novel-panel {
        background: #fff;
        border: 1px solid #e3e3e3;
        border-radius: 3px;
        margin-bottom: 16px;
    }

    .novel-panel-head {
        padding: 9px 12px;
        background: #f7f7f7;
        border-bottom: 1px solid #e3e3e3;
        font-size: 14px;
        font-weight: bold;
        color: #555;
    }

    .novel-panel-head .badge {
        margin: 0 6px;
    }

    .novel-panel-body {
        padding: 0 12px 8px;
    }

    .novel-panel .table {
        margin-bottom: 0;
        background: #fff;
    }

    .novel-panel .table > thead > tr > th,
    .novel-panel .table > tbody > tr > td {
        vertical-align: middle;
        font-size: 13px;
    }

    .novel-board .novel-task-name {
        max-width: 320px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .novel-board .progress {
        min-width: 90px;
        margin: 0;
    }

    .novel-actions {
        white-space: nowrap;
    }

    .novel-actions .btn + .btn {
        margin-left: 4px;
    }

    .novel-empty {
        padding: 12px 0 8px;
        color: #999;
        font-size: 13px;
    }

    .novel-hint {
        color: #999;
        font-size: 12px;
    }

    @media (max-width: 480px) {
        .novel-form .input-group {
            display: block;
        }

        .novel-form .input-group-addon,
        .novel-form .input-group-btn {
            display: block;
            width: 100%;
            float: none;
        }

        .novel-form .input-group-addon {
            text-align: left;
            border-right: 1px solid #ccc;
            border-bottom: 0;
            border-radius: 3px 3px 0 0;
        }

        .novel-form .input-group .form-control {
            width: 100%;
            float: none;
            border-left: 1px solid #ccc;
            border-radius: 0;
        }

        .novel-form .input-group-btn {
            padding-top: 8px;
            white-space: normal;
        }

        .novel-form .input-group-btn .btn {
            display: block;
            width: 100%;
        }

        /* 窄屏把任务表改成堆叠卡片，保证「查看进度 / 下载 / 删除」都能点到 */
        .novel-panel .table thead {
            display: none;
        }

        .novel-panel .table,
        .novel-panel .table tbody,
        .novel-panel .table tr,
        .novel-panel .table td {
            display: block;
            width: 100%;
        }

        .novel-panel .table tr {
            padding: 8px 0;
            border-bottom: 1px solid #eee;
        }

        .novel-panel .table td {
            border: 0;
            padding: 2px 0;
            white-space: normal;
        }

        .novel-panel .table td:before {
            content: attr(data-label);
            display: inline-block;
            width: 62px;
            color: #999;
            font-size: 12px;
            vertical-align: top;
        }

        .novel-board .novel-task-name {
            max-width: none;
            white-space: normal;
        }

        .novel-panel .table td .progress {
            display: inline-block;
            width: calc(100% - 70px);
            vertical-align: middle;
        }

        .novel-panel .table td.novel-actions {
            padding-top: 6px;
        }

        .novel-panel .table td.novel-actions:before {
            display: none;
        }
    }
</style>
@stop

@section('content')
@include('tools.tab')

    <div class="panel panel-default">
    <div class="panel-heading">
        小说下载
    </div>
    <!-- /.panel-heading -->
    <div class="panel-body">
        <div class="alert alert-info" role="alert">
            <p>输入小说名称，自动搜索可用站点、识别章节目录并抓取正文，完成后生成「小说名称.txt」。整本抓取可能需要几分钟，可以留在本页看进度，关掉页面也不会中断后台任务。</p>
        </div>
        <div class="form-group novel-form">
            <div class="input-group">
                <span class="input-group-addon">书名</span>
                <input type="text" id="novel_name" name="name" class="form-control" value="" placeholder="如：诡秘之主" autocomplete="off">
                <span class="input-group-btn">
                    <button type="button" class="btn btn-primary novel-search">搜索并下载</button>
                </span>
            </div>
        </div>

        <div class="alert msg" role="alert">
        </div>

        <div class="novel-result" style="display:none;">
            <p>
                <span class="label label-default">智能搜索</span>
                <span class="text-muted novel-meta"></span>
            </p>
            <p class="novel-current text-muted" style="display:none;margin-bottom:8px;">
                正在抓取：<span class="novel-chapter"></span>
            </p>
            <div class="progress" style="display:none;margin-bottom:10px;">
                <div class="progress-bar progress-bar-striped active" role="progressbar" style="width:0%;min-width:2em;">0%</div>
            </div>
            <pre class="novel-log"></pre>
            <p>
                <a class="btn btn-success novel-download" style="display:none;" href="#">下载</a>
                <span class="text-muted novel-size"></span>
            </p>
        </div>

        <div class="novel-board">
            <div class="novel-panel novel-running-board">
                <div class="novel-panel-head">
                    进行中的任务 <span class="badge novel-running-count">0</span>
                    <span class="novel-hint">最多 5 个，关掉页面也不会中断；点「查看进度」随时回来</span>
                </div>
                <div class="novel-panel-body table-responsive">
                    <table class="table table-condensed table-hover">
                        <thead><tr><th>书名</th><th>进度</th><th>启动时间</th><th style="width:150px;">操作</th></tr></thead>
                        <tbody class="novel-running-list"></tbody>
                    </table>
                    <div class="novel-empty novel-running-empty">暂无进行中的任务</div>
                </div>
            </div>

            <div class="novel-panel novel-recent-board">
                <div class="novel-panel-head">
                    近期已下载 <span class="badge novel-recent-count">0</span>
                    <span class="novel-hint">不用重新搜索，点书名或「下载」即可取回；删除只清列表文件</span>
                </div>
                <div class="novel-panel-body table-responsive">
                    <table class="table table-condensed table-hover">
                        <thead><tr><th>书名</th><th>章节</th><th>大小</th><th>完成时间</th><th style="width:130px;">操作</th></tr></thead>
                        <tbody class="novel-recent-list"></tbody>
                    </table>
                    <div class="novel-empty novel-recent-empty">暂无近期下载</div>
                </div>
            </div>
        </div>

    </div>
</div>
@stop


@section('foot_js')
@php($presetJob = preg_match('/^[a-f0-9]{16}$/', (string) request('job', '')) ? (string) request('job') : '')
<script>
(function(){
    var $name = $('#novel_name'),
        $msg = $('.msg'),
        $btn = $('.novel-search'),
        $box = $('.novel-result'),
        $log = $('.novel-log'),
        $meta = $('.novel-meta'),
        $bar = $('.progress'),
        $barInner = $('.progress-bar'),
        $dl = $('.novel-download'),
        $size = $('.novel-size'),
        $current = $('.novel-current'),
        $chapter = $('.novel-chapter'),
        $runningList = $('.novel-running-list'),
        $runningCount = $('.novel-running-count'),
        $runningEmpty = $('.novel-running-empty'),
        $recentList = $('.novel-recent-list'),
        $recentCount = $('.novel-recent-count'),
        $recentEmpty = $('.novel-recent-empty'),
        $limit = 5;

    var job = null,
        offset = 0,
        done = 0,
        total = 0,
        timer = null,
        boardTimer = null,
        polling = false;

    $msg.hide();

    function showMsg(type, text){
        $msg.removeClass('alert-danger alert-info alert-success alert-warning')
            .addClass('alert-' + type)
            .text(text)
            .show();
    }

    function appendLines(lines){
        if (!lines || !lines.length) {
            return;
        }

        var el = $log[0],
            atBottom = el.scrollTop + el.clientHeight >= el.scrollHeight - 30;

        $log.append(document.createTextNode(lines.join('\n') + '\n'));

        if (atBottom) {
            el.scrollTop = el.scrollHeight;
        }
    }

    function updateBar(){
        if (!total) {
            $bar.show();
            $barInner.css('width', '100%').text('搜索站点中…');

            return;
        }

        var percent = Math.min(100, Math.round(done / total * 100));

        $bar.show();
        $barInner.css('width', percent + '%').text(percent + '%（' + done + '/' + total + '）');
    }

    function updateMeta(data){
        var parts = [];

        if (data.site) {
            parts.push('站点：' + data.site);
        }

        if (total) {
            parts.push('章节：' + done + '/' + total);
        }

        $meta.text(parts.join(' · '));
    }

    function formatSize(bytes){
        if (!bytes) {
            return '';
        }

        if (bytes >= 1024 * 1024) {
            return (bytes / 1024 / 1024).toFixed(1) + ' MB';
        }

        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function formatTime(ts){
        if (!ts) {
            return '';
        }

        var d = new Date(ts * 1000),
            pad = function(n){ return n < 10 ? '0' + n : '' + n; };

        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
            + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    function esc(text){
        return $('<div>').text(text == null ? '' : text).html();
    }

    function renderBoards(data){
        if (!data) {
            return;
        }

        $limit = data.limit || 5;
        $runningList.empty();
        $recentList.empty();

        var running = data.running || [],
            recent = data.recent || [];

        $runningCount.text(running.length);
        $recentCount.text(recent.length);

        function cell(label){
            return $('<td>').attr('data-label', label);
        }

        $.each(running, function(_, t){
            var percent = t.total ? Math.min(100, Math.round(t.done / t.total * 100)) : 0,
                text = t.total ? percent + '%（' + t.done + '/' + t.total + '）' : '搜索站点中…',
                $tr = $('<tr>'),
                $barCell = cell('进度'),
                $actions = cell('操作').addClass('novel-actions');

            cell('书名').addClass('novel-task-name').text(t.name || '未命名')
                .append($('<div>').addClass('novel-hint').text(t.chapter || '')).appendTo($tr);

            $('<div>').addClass('progress').append(
                $('<div>').addClass('progress-bar progress-bar-striped active')
                    .css('width', (t.total ? percent : 100) + '%').text(text)
            ).appendTo($barCell);
            $barCell.appendTo($tr);

            cell('启动时间').text(formatTime(t.started_at)).appendTo($tr);

            $('<button>').addClass('btn btn-xs btn-default novel-view')
                .attr('type', 'button').attr('data-job', t.job).text('查看进度').appendTo($actions);
            $('<button>').addClass('btn btn-xs btn-danger novel-delete')
                .attr('type', 'button').attr('data-job', t.job).text('删除').appendTo($actions);
            $actions.appendTo($tr);

            $runningList.append($tr);
        });

        $.each(recent, function(_, t){
            var $tr = $('<tr>'),
                $actions = cell('操作').addClass('novel-actions');

            cell('书名').addClass('novel-task-name').append(
                $('<a>').attr('href', t.download).attr('title', t.name || '下载').text(t.name || '未命名')
            ).appendTo($tr);
            cell('章节').text(t.total ? t.total + ' 章' : '-').appendTo($tr);
            cell('大小').text(formatSize(t.size)).appendTo($tr);
            cell('完成时间').text(formatTime(t.finished_at)).appendTo($tr);

            $('<a>').addClass('btn btn-xs btn-success').attr('href', t.download).text('下载').appendTo($actions);
            $('<button>').addClass('btn btn-xs btn-danger novel-delete')
                .attr('type', 'button').attr('data-job', t.job).text('删除').appendTo($actions);
            $actions.appendTo($tr);

            $recentList.append($tr);
        });

        $runningEmpty.toggle(running.length === 0);
        $recentEmpty.toggle(recent.length === 0);
    }

    function loadBoards(){
        $.getJSON('/novel/tasks').done(renderBoards).fail(function(){});
    }

    // 从列表里点「查看进度」：直接切到那个任务，关掉页面也能再找回来
    $runningList.on('click', '.novel-view', function(){
        var picked = $(this).attr('data-job');

        if (!picked || picked === job) {
            return;
        }

        job = picked;
        offset = 0;
        done = 0;
        total = 0;
        $box.show();
        $dl.hide();
        $size.text('');
        $log.empty();
        $bar.hide().find('.progress-bar').css('width', '0%').text('0%');
        $current.hide();
        $chapter.text('');
        $meta.text('正在载入进度…');

        try {
            window.localStorage.setItem('okjson_novel_job', job);
        } catch (e) {}

        startPolling();
        $('html, body').animate({scrollTop: $box.offset().top - 70}, 250);
    });

    // 删除任务：进行中的会先停掉后台进程，再连同目录和 txt 一起清掉
    function deleteJob(picked){
        if (!picked || !window.confirm('确定删除这个任务及其 txt 文件吗？删除后无法恢复。')) {
            return;
        }

        $.ajax({
            url: '/novel/tasks/' + encodeURIComponent(picked),
            type: 'POST',
            data: {_method: 'DELETE', _token: '{{ csrf_token() }}'}
        }).done(function(){
            if (picked === job) {
                stopPolling();
                forgetJob();
                $box.hide();
                showMsg('info', '任务已删除');
            }

            loadBoards();
        }).fail(function(xhr){
            var body = xhr.responseJSON || {};

            showMsg('danger', body.msg || '删除失败，请稍后重试');
        });
    }

    $('.novel-board').on('click', '.novel-delete', function(){
        deleteJob($(this).attr('data-job'));
    });

    function stopPolling(){
        if (timer) {
            clearInterval(timer);
            timer = null;
        }

        polling = false;
    }

    function forgetJob(){
        job = null;

        try {
            window.localStorage.removeItem('okjson_novel_job');
        } catch (e) {}
    }

    function finish(data){
        stopPolling();
        forgetJob();
        $bar.hide();
        $current.hide();
        $btn.prop('disabled', false);
        $dl.attr('href', data.download).text('下载 ' + (data.filename || '小说.txt')).show();
        $size.text(formatSize(data.size));
        showMsg('success', '抓取完成' + (total ? '，共 ' + total + ' 章' : '') + '，点击下方按钮下载');
        loadBoards();
    }

    function fail(message){
        stopPolling();
        forgetJob();
        $bar.hide();
        $current.hide();
        $btn.prop('disabled', false);
        showMsg('danger', message || '抓取失败，请换个书名重试');
        loadBoards();
    }

    function poll(){
        if (polling || !job) {
            return;
        }

        polling = true;

        $.getJSON('/novel/progress', {job: job, offset: offset})
            .done(function(data){
                if (!data || data.status === 'fail') {
                    fail((data && data.msg) || '任务不存在或已过期');

                    return;
                }

                appendLines(data.lines);
                offset = data.offset || offset;

                if (data.total) {
                    total = data.total;
                }

                if (data.done) {
                    done = Math.max(done, data.done);
                }

                updateBar();
                updateMeta(data);

                if (data.chapter) {
                    $chapter.text(data.chapter);
                    $current.show();
                }

                if (data.status === 'done') {
                    finish(data);
                } else if (data.status === 'failed') {
                    fail(data.msg);
                }
            })
            .fail(function(xhr){
                if (xhr.status === 404) {
                    fail('任务不存在或已过期，请重新搜索');
                }
                // 其他错误（网络抖动）留到下一轮再试
            })
            .always(function(){
                polling = false;
            });
    }

    function startPolling(){
        stopPolling();
        poll();
        timer = setInterval(poll, 1500);
    }

    function search(){
        var name = $.trim($name.val());

        if (!name) {
            showMsg('danger', '请输入小说名称');

            return;
        }

        stopPolling();
        forgetJob();
        offset = 0;
        done = 0;
        total = 0;

        $btn.prop('disabled', true);
        $dl.hide();
        $size.text('');
        $log.empty();
        $bar.hide().find('.progress-bar').css('width', '0%').text('0%');
        $current.hide();
        $chapter.text('');
        $msg.removeClass('alert-danger alert-info alert-success').addClass('alert-info').text('正在搜索可用站点，请稍候...').show();

        $.post('/novel/search', {
            name: name,
            _token: '{{ csrf_token() }}'
        }).done(function(data){
            if (!data || data.status !== 'ok') {
                $btn.prop('disabled', false);
                showMsg('danger', (data && data.msg) || '启动失败，请稍后重试');

                return;
            }

            job = data.job;
            $box.show();
            $btn.prop('disabled', false);

            try {
                window.localStorage.setItem('okjson_novel_job', job);
            } catch (e) {}

            showMsg('info', '任务已启动，正在搜索可用站点...(当前 ' + (data.running || 1) + '/' + (data.limit || $limit) + ' 个任务)');

            startPolling();
            loadBoards();
        }).fail(function(xhr){
            $btn.prop('disabled', false);

            var body = xhr.responseJSON || {};

            if (xhr.status === 419) {
                showMsg('danger', '页面已过期，请刷新后重试');
            } else if (xhr.status === 422 || xhr.status === 429 || xhr.status === 500) {
                showMsg('danger', body.msg || (xhr.status === 500 ? '服务器内部错误，请联系管理员' : '参数不正确'));
            } else {
                showMsg('danger', '网络异常，请稍后重试（HTTP ' + xhr.status + '）');
            }

            loadBoards();
        });
    }

    $btn.on('click', search);

    $name.on('keydown', function(e){
        if (e.keyCode === 13 && !$btn.prop('disabled')) {
            e.preventDefault();
            search();
        }
    });

    // 刷新页面（或从小说的任务链接进入）后接着显示任务进度
    try {
        var saved = '{{ $presetJob }}' || window.localStorage.getItem('okjson_novel_job');

        if (saved) {
            job = saved;
            $box.show();
            startPolling();
        }
    } catch (e) {}

    // 任务列表：首次加载 + 每 10 秒刷新（关掉页面后再回来也能看到所有任务）
    loadBoards();
    boardTimer = setInterval(loadBoards, 10000);
})()
</script>
@stop
