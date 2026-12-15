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
        $chapter = $('.novel-chapter');

    var job = null,
        offset = 0,
        done = 0,
        total = 0,
        timer = null,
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
    }

    function fail(message){
        stopPolling();
        forgetJob();
        $bar.hide();
        $current.hide();
        $btn.prop('disabled', false);
        showMsg('danger', message || '抓取失败，请换个书名重试');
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

            showMsg('info', data.resumed ? '已有任务在进行中，继续显示它的进度' : '任务已启动，正在搜索可用站点...');

            startPolling();
        }).fail(function(xhr){
            $btn.prop('disabled', false);

            var body = xhr.responseJSON || {};

            if (xhr.status === 419) {
                showMsg('danger', '页面已过期，请刷新后重试');
            } else if (xhr.status === 422 || xhr.status === 500) {
                showMsg('danger', body.msg || (xhr.status === 500 ? '服务器内部错误，请联系管理员' : '参数不正确'));
            } else {
                showMsg('danger', '网络异常，请稍后重试（HTTP ' + xhr.status + '）');
            }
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
})()
</script>
@stop
