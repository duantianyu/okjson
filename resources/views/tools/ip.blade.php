@extends('layout')

@section('meta')
<meta name="keywords" content="IP查询工具 - 在线JSON校验格式化工具">
<meta name="description" content="搜索iP地址的地理位置!">
@stop

@section('title')
IP查询工具 - 在线JSON校验格式化工具(OK JSON)
@stop

@section('head_css')
<style>
    .ip-form {
        max-width: 720px;
    }

    @media (max-width: 480px) {
        .ip-form .input-group {
            display: block;
        }

        .ip-form .input-group-addon,
        .ip-form .input-group-btn {
            display: block;
            width: 100%;
            float: none;
        }

        .ip-form .input-group-addon {
            text-align: left;
            border-right: 1px solid #ccc;
            border-bottom: 0;
            border-radius: 3px 3px 0 0;
        }

        .ip-form .input-group .form-control {
            width: 100%;
            float: none;
            border-left: 1px solid #ccc;
            border-radius: 0;
        }

        .ip-form .input-group-btn {
            padding-top: 8px;
            white-space: normal;
        }

        .ip-form .input-group-btn .btn {
            display: block;
            width: 100%;
        }

        .ip-form .input-group-btn .btn + .btn {
            margin-top: 6px;
        }
    }
</style>
@stop


@section('content')
@include('tools.tab')

    <div class="panel panel-default">
    <div class="panel-heading">
        IP查询工具
    </div>
    <!-- /.panel-heading -->
    <div class="panel-body">
        <div class="alert alert-info" role="alert">
            <p>搜索 IP 地址的地理位置；输入框留空（或点「查询本机 IP」）则显示你当前使用的 IP，并同时检测本机的 IPv4 / IPv6 地址。</p>
        </div>
        <div class="form-group ip-form">
            <div class="input-group">
                <span class="input-group-addon">IP</span>
                <input type="text" id="ip" name="ip" class="form-control from" value="" placeholder="留空查询当前 IP，如 8.8.8.8 或 2408:8207::1" autocomplete="off">
                <span class="input-group-btn">
                    <button type="submit" class="btn btn-primary format query">查询</button>
                    <button type="button" class="btn btn-default query-self">查询本机 IP</button>
                </span>
            </div>
        </div>

        <div class="alert msg" role="alert">
        </div>

        <div class="dualstack" style="display:none;margin:0 0 15px;">
            <p style="margin-bottom:6px;">
                <span class="label label-default">本机双栈</span>
                <span class="text-muted">点地址可直接查询它的归属地</span>
            </p>
            <p style="margin-bottom:4px;">IPv4：<code class="ds-ip ds-v4">检测中…</code></p>
            <p style="margin-bottom:0;">IPv6：<code class="ds-ip ds-v6">检测中…</code></p>
        </div>

        <table id="results" width="100%"></table>


    </div>
</div>
@stop


@section('foot_js')
<script>
(function(){
    var $ip = $('#ip'),
        $msg = $('.msg'),
        $results = $('#results'),
        $btn = $('.query'),
        $btnSelf = $('.query-self'),
        $ds = $('.dualstack'),
        dsProbed = false;

    $results.css('margin-bottom', '35px');
    $msg.hide();

    // 浏览器侧探测本机 IPv4 / IPv6 出口地址（只在 https 页面上有效，失败就显示未检测到）
    function probeIp(url){
        return new Promise(function(resolve){
            var ctrl = window.AbortController ? new window.AbortController() : null,
                timer = setTimeout(function(){
                    if (ctrl) {
                        ctrl.abort();
                    }
                }, 4000),
                done = function(value){
                    clearTimeout(timer);
                    resolve(value);
                };

            if (!window.fetch) {
                done('');
                return;
            }

            window.fetch(url, {
                mode: 'cors',
                cache: 'no-store',
                signal: ctrl ? ctrl.signal : undefined
            }).then(function(res){
                return res.ok ? res.text() : '';
            }).then(function(text){
                var ip = $.trim(String(text).split(/\s+/)[0] || '');
                done(/^[0-9a-fA-F:.]+$/.test(ip) ? ip : '');
            }).catch(function(){
                done('');
            });
        });
    }

    function fillDs($el, ip){
        if (!ip) {
            $el.removeAttr('data-ip').text('未检测到').css('cursor', 'default');
            return;
        }

        $el.attr('data-ip', ip).text(ip).css('cursor', 'pointer').attr('title', '点击查询该 IP 归属地');
    }

    function detectDual(){
        if (dsProbed) {
            return;
        }

        dsProbed = true;
        $ds.show();
        $('.ds-v4').text('检测中…');
        $('.ds-v6').text('检测中…');

        Promise.all([
            probeIp('https://api-ipv4.ip.sb/ip'),
            probeIp('https://api-ipv6.ip.sb/ip')
        ]).then(function(ips){
            fillDs($('.ds-v4'), ips[0]);
            fillDs($('.ds-v6'), ips[1]);
        });
    }

    function setBusy(busy){
        $btn.prop('disabled', busy);
        $btnSelf.prop('disabled', busy);
    }

    function showMsg(type, text){
        $msg.removeClass('alert-danger alert-info alert-success alert-warning')
            .addClass('alert-' + type)
            .text(text)
            .show();
    }

    function render(fields){
        var $tbody = $('<tbody>');

        $.each(fields || [], function(_, field){
            var $tr = $('<tr>');
            $('<td>').attr('width', '25%').css('text-align', 'right').text(field.label).appendTo($tr);
            $('<td>').append($('<b>').text(field.value)).appendTo($tr);
            $tbody.append($tr);
        });

        $results.empty().append($tbody);
        $results.find('td').css('padding', '3px');
    }

    function query(self){
        var ip = self ? '' : $.trim($ip.val());

        setBusy(true);
        showMsg('info', '...请稍后...');

        $.post('/ip', {
            ip: ip,
            _token: '{{ csrf_token() }}'
        }).done(function(data){
            if (data && data.status === 'success') {
                render(data.fields);
                $ip.val(data.query);
                showMsg('success', data.self ? '已显示你当前的 IP：' + data.query : '查询成功');

                if (data.self) {
                    detectDual();
                }
            } else {
                $results.empty();
                showMsg('danger', (data && data.msg) ? data.msg : '查询失败，请稍后重试');
            }
        }).fail(function(xhr){
            $results.empty();
            showMsg('danger', xhr.status === 419 ? '页面已过期，请刷新后重试' : '网络异常，请稍后重试');
        }).always(function(){
            setBusy(false);
        });
    }

    $btn.on('click', function(){
        query(false);
    });

    $btnSelf.on('click', function(){
        query(true);
    });

    $ip.on('keydown', function(e){
        if (e.keyCode === 13) {
            e.preventDefault();
            query(false);
        }
    });

    $ds.on('click', '.ds-ip', function(){
        var ip = $(this).attr('data-ip');

        if (!ip) {
            return;
        }

        $ip.val(ip);
        query(false);
    });

    // 本次会话首次进入时自动显示当前 IP（用 sessionStorage 去重，避免反复消耗接口额度）
    try {
        if (!window.sessionStorage.getItem('okjson_ip_self')) {
            window.sessionStorage.setItem('okjson_ip_self', '1');
            query(true);
        }
    } catch (e) {}
})()
</script>
@stop