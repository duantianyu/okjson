<?php

use App\Http\Controllers\EncodeController;
use App\Http\Controllers\FormatController;
use App\Http\Controllers\IdCardController;
use App\Http\Controllers\NovelController;
use App\Http\Controllers\QrController;
use App\Http\Controllers\ToolsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// 首页
Route::get('/', function () {
    return view('index');
});

// json
Route::get('/json/poster', fn () => view('json.poster'));
Route::get('/json/parser', fn () => view('json.parser'));
Route::get('/json/format', fn () => view('json.format'));
Route::post('/poster', [FormatController::class, 'poster'])->name('poster');

// 格式化
Route::get('/format/js', fn () => view('format.js'));
Route::get('/format/css', fn () => view('format.css'));
Route::get('/format/xml', fn () => view('format.xml'));
Route::get('/format/sql', fn () => view('format.sql'));
Route::post('/sql', [FormatController::class, 'sql'])->name('sql');

// 转换
Route::get('/convert/time', fn () => view('convert.time'));
Route::get('/convert/url', fn () => view('convert.url'));
Route::get('/convert/markdown', fn () => view('convert.markdown'));
Route::get('/convert/n2a', fn () => view('convert.n2a'));
Route::get('/convert/hex', fn () => view('convert.hex'));
Route::get('/convert/rgb', fn () => view('convert.rgb'));
Route::get('/convert/togglecase', fn () => view('convert.togglecase'));
Route::get('/convert/cn_tw', fn () => view('convert.cn_tw'));

// 加密
Route::get('/encrypt/md5', fn () => view('encrypt.md5'));
Route::get('/encrypt/base64', fn () => view('encrypt.base64'));
Route::get('/encrypt/openssl_encode', fn () => view('encrypt.openssl_encode', [
    'mode' => openssl_get_cipher_methods(),
    'key' => md5(env('APP_URL')),
    'iv' => substr(md5(env('APP_URL')), 0, 16),
]));
Route::get('/encrypt/openssl_decode', fn () => view('encrypt.openssl_decode', [
    'mode' => openssl_get_cipher_methods(),
    'key' => md5(env('APP_URL')),
    'iv' => substr(md5(env('APP_URL')), 0, 16),
]));
Route::get('/encrypt/hash', fn () => view('encrypt.hash'));

Route::any('/openssl_encode', [EncodeController::class, 'openssl_encode'])->name('openssl_encode');
Route::post('/openssl_decode', [EncodeController::class, 'openssl_decode'])->name('openssl_decode');
Route::post('/hash', [EncodeController::class, 'hash'])->name('hash');

// 表格
Route::get('/tables/rgb', fn () => view('tables.rgb'));
Route::get('/tables/httpstatus', fn () => view('tables.httpstatus'));
Route::get('/tables/httpheader', fn () => view('tables.httpheader'));
Route::get('/tables/httpmethod', fn () => view('tables.httpmethod'));
Route::get('/tables/androidmanifest', fn () => view('tables.androidmanifest'));
Route::get('/tables/geo', fn () => view('tables.geo'));

// tools
Route::get('/tools/wordcount', fn () => view('tools.wordcount'));
Route::get('/tools/regex', fn () => view('tools.regex'));
Route::get('/tools/qr', fn () => view('tools.qr'));
Route::get('/qr', [QrController::class, 'generate'])->name('qr');
Route::get('/tools/uuid', fn () => view('tools.uuid'));
Route::get('/uuid', [EncodeController::class, 'uuid'])->name('uuid');
Route::get('/tools/shortcut', fn () => view('tools.shortcut'));
Route::get('/tools/screenshot', fn () => view('tools.screenshot'));
Route::get('/tools/downpage', fn () => view('tools.downpage'));
Route::get('/tools/g', fn () => view('tools.g'));
Route::get('/tools/ip', fn () => view('tools.ip'));
Route::get('/tools/novel', fn () => view('tools.novel'));
Route::get('/tools/diff', fn () => view('tools.diff'));
Route::get('/tools/verify', fn () => view('tools.verify'));

// 校验工具
Route::get('/verify/idCard', fn () => view('verify.idCard'));
Route::post('/getIdCardInfo', [IdCardController::class, 'getInfo'])->name('getIdCardInfo');

Route::post('/screen_shot', [ToolsController::class, 'screen_shot'])->name('screen_shot');
Route::post('/shortcut', [ToolsController::class, 'shortcut'])->name('shortcut');
Route::post('/down_page', [ToolsController::class, 'down_page'])->name('down_page');
Route::post('/ip', [ToolsController::class, 'getLocation'])->name('ip');
Route::post('/novel/search', [NovelController::class, 'search'])->name('novel.search');
Route::get('/novel/tasks', [NovelController::class, 'tasks'])->name('novel.tasks');
Route::delete('/novel/tasks/{job}', [NovelController::class, 'destroy'])->name('novel.destroy');
Route::get('/novel/progress', [NovelController::class, 'progress'])->name('novel.progress');
Route::get('/novel/download/{job}', [NovelController::class, 'download'])->name('novel.download');
Route::post('/verify', [ToolsController::class, 'verify'])->name('verify');
Route::post('/verifyQQ', [ToolsController::class, 'verifyQQ'])->name('verifyQQ');
Route::post('/verifyVaptcha', [ToolsController::class, 'verifyVaptcha'])->name('verifyVaptcha');
Route::get('/verifyGeetest', [ToolsController::class, 'verifyGeetest'])->name('verifyGeetest');
Route::post('/validateGeetest', [ToolsController::class, 'validateGeetest'])->name('validateGeetest');

// common sense
Route::get('/cs/for_short', fn () => view('common_sense.for_short'));

// fm / miner
Route::get('/page/fm', fn () => view('page.fm'));
Route::get('/page/miner', fn () => view('page.miner'));
