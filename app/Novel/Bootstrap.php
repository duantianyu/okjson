<?php

namespace App\Novel;

/**
 * CLI 入口的小工具。
 */
final class Bootstrap
{
    /**
     * DiDOM 2.0.1 里还有两处 PHP 8.4+ 的「隐式可空参数」弃用警告
     * （Document::load()、Element::attributes()），上游未修。
     * 这里只压掉来自 vendor 的 E_DEPRECATED，自己代码的弃用照常输出。
     */
    public static function silenceVendorDeprecations(): void
    {
        set_error_handler(static function (int $level, string $message, string $file = ''): bool {
            if (($level & E_DEPRECATED) !== 0 && str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
                return true;
            }

            return false;
        });
    }
}
