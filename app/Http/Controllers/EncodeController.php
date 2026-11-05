<?php
/**
 * Created by PhpStorm.
 * User: tianyu
 * Date: 2017/7/24
 * Time: 18:49
 */

namespace App\Http\Controllers;


use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Exception;

class EncodeController extends Controller
{


    public static function openssl_encode(Request $request){
        $data = (string) $request->input('data', '');
        $method = (string) $request->input('method', '');
        $key = (string) $request->input('key', '');
        $options = (int) $request->input('options', 0);
        $iv = (string) $request->input('iv', '');

        try{
            if ($method === '' || $data === '') {
                return '无法获取结果，请检查所选加密算法和IV是否正确!';
            }

            $iv_length = openssl_cipher_iv_length($method);
            if($iv_length && strlen($iv) != $iv_length){
                return 'IV长度不符合算法，长度应为' . $iv_length;
            }

            $res = base64_encode(openssl_encrypt ($data , $method , $key, $options, $iv));
            if(!$res){
                $res = '对不起，加密失败!';
            }
        }catch (\Throwable $e){
            $res = '无法获取结果，请检查所选加密算法和IV是否正确!';
        }

        return $res;
    }


    public static function openssl_decode(Request $request){
        $data = (string) $request->input('data', '');
        $method = (string) $request->input('method', '');
        $key = (string) $request->input('key', '');
        $options = (int) $request->input('options', 0);
        $iv = (string) $request->input('iv', '');

        try{
            if ($method === '' || $data === '') {
                return '无法获取结果，请检查所选加密算法和IV是否正确!';
            }

            $iv_length = openssl_cipher_iv_length($method);
            if($iv_length && strlen($iv) != $iv_length){
                return 'IV长度不符合算法，长度应为' . $iv_length;
            }

            $res = openssl_decrypt (base64_decode($data) , $method , $key, $options, $iv);
            if(!$res){
                $res = '对不起，解密失败!';
            }
        }catch (\Throwable $e){
            $res = '无法获取结果，请检查所选加密算法和IV是否正确!';
        }

        return $res;
    }


    public function hash(Request $request){
        $data = $request->input('data');
        $algo = $request->input('algo');

        try{
            $res = hash($algo, $data);
        }catch (Exception $e){
            $res = '无法获取结果，请检查所选加密算法是否正确!';
        }
        return $res;
    }


    public function uuid(Request $request){
        $callback = $request->input('callback');

        $namespaces = [
            Uuid::NAMESPACE_DNS,
            Uuid::NAMESPACE_URL,
            Uuid::NAMESPACE_OID,
            Uuid::NAMESPACE_X500,
        ];

        $res = [Uuid::uuid4()->toString()];
        foreach ([3, 5] as $version) {
            foreach ($namespaces as $namespace) {
                $name = (string) mt_rand(1000, 9999);
                $res[] = $version === 3
                    ? Uuid::uuid3($namespace, $name)->toString()
                    : Uuid::uuid5($namespace, $name)->toString();
            }
        }

        //jQuery21408895808049818765_1500893177500(["f79adf3f-03b1-9072-35e3-e4fc178678f9","670262ad-7c11-2ab7-0560-48001f5aae50","4ce1d7de-1eb0-70a9-26a1-5b190ea8890f","4585d74a-610c-180a-9091-68988f652251","dbab12ff-4542-d808-9b8f-2d458f03a6e6","4fcc5ff0-312a-db9d-9ba3-b2536fa5a17e","76e6682a-25cd-af15-de6b-4f1c5d5f758e","453ee700-c864-7117-14cc-89d44de8dc50"])
        return $callback . '(' . json_encode($res) . ')';
        //return response()->json($res);
    }



}