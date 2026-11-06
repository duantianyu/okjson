@extends('layout')
@section('meta')
<meta name="keywords" content="必应搜索,bing搜索 - 在线JSON校验格式化工具">
<meta name="description" content="必应搜索：输入关键字在新标签页打开搜索结果，支持网页、新闻、学术等全类目搜索">
@stop
@section('title')
必应搜索 - 在线JSON校验格式化工具(OK JSON)
@stop
@section('content')
@include('tools.tab')

    <div class="panel panel-default">
    <div class="panel-heading">
        必应搜索（Bing）
    </div>
    <div class="panel-body">
        <form class="form-se" onsubmit="return false;">
            <div class="form-group input-group">
                <span class="input-group-addon">关键字</span>
                <input type="text" class="form-control kwd" style="max-width: 350px;" placeholder="" name="q">
                &nbsp;&nbsp;&nbsp;<button type="button" class="btn btn-primary format variable se-btn">搜索</button>
            </div>
        </form>
    </div>
</div>
@stop

@section('foot_js')
<script type="text/javascript">
(function(){
    function submit_form(){
        var kwd = $(".kwd").val();
        if(!kwd){ return; }
        window.open('https://www.bing.com/search?q=' + encodeURIComponent(kwd));
    }
    $('.se-btn').on('click', function(){
        submit_form();
    });
    $('.kwd').on('keyup', function(e){
        if(e.keyCode === 13){
            submit_form();
        }
    });
})()
</script>
@stop
