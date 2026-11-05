<?php
/**
 * Created by PhpStorm.
 * User: tianyu
 * Date: 2017/7/24
 * Time: 17:24
 */

namespace App\Http\Controllers;


use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use SqlFormatter;

class FormatController extends Controller
{
    public function sql(Request $request)
    {
        $query = $request->input('query', '');
        $type = $request->input('type', 'format');
        if ($type == 'compress') {
//            $result = '<pre>'.SqlFormatter::compress($query).'</pre>';
            $result = SqlFormatter::compress($query);
        } else {
            $result = SqlFormatter::format($query);
        }

        return response()->json(compact('result'));
    }

    public function poster(Request $request){
        $url = $request->input('url', '');
        $method = strtolower($request->input('method', ''));
        $parameter = $request->input('parameter', '');
        $cookie = $request->input('cookie', '');
        $header = $request->input('header', '');

        if(!in_array($method, ['post', 'get'])){
            return '请选择请求方式';
        }

        $headers = [];
        if($header){
            json_decode($header, true);
            if(json_last_error() == JSON_ERROR_NONE){
                $headers = json_decode($header, true) ?: [];
            }else{
                parse_str(urldecode($header), $headers);
            }
        }

        if($cookie){
            $headers['Cookie'] = $cookie;
        }

        $isJson = false;
        if($parameter){
            json_decode($parameter, true);
            if(json_last_error() == JSON_ERROR_NONE){
                $isJson = true;
            }else{
                $parameter = urldecode($parameter);
            }
        }

        try {
            $client = Http::withHeaders($headers)->timeout(30);

            if($method === 'get'){
                if($parameter){
                    $url .= (str_contains($url, '?') ? '&' : '?') . ltrim($parameter, '?&');
                }
                return $client->get($url)->body();
            }

            return $client
                ->withBody((string) $parameter, $isJson ? 'application/json;charset=utf-8' : 'application/x-www-form-urlencoded')
                ->post($url)
                ->body();
        } catch (\Throwable $e) {
            return '请求失败：' . $e->getMessage();
        }

    }
}