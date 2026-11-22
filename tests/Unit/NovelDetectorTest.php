<?php

namespace Tests\Unit;

use App\Novel\Detector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NovelDetectorTest extends TestCase
{
    #[DataProvider('chineseNumbers')]
    public function test_chinese_numbers_are_parsed(string $input, int $expected): void
    {
        $this->assertSame($expected, Detector::cnToInt($input));
    }

    public static function chineseNumbers(): array
    {
        return [
            ['一', 1],
            ['十', 10],
            ['十一', 11],
            ['二十', 20],
            ['一百一十', 110],
            // 站点常见的按位写法（第一一零节 = 110）
            ['一一零', 110],
            ['二零', 20],
            ['零五', 5],
            ['九二二', 922],
            ['二百零五', 205],
            ['一千零一十', 1010],
        ];
    }

    public function test_chapter_number_from_title(): void
    {
        $this->assertSame(110, Detector::chapterNumber('第一一零节 顺之心隐（中）'));
        $this->assertSame(1, Detector::chapterNumber('第一节 一梦五百年（上）'));
        $this->assertSame(922, Detector::chapterNumber('第九二二章 归来（下）'));
        $this->assertSame(12, Detector::chapterNumber('第12章 试炼'));
        $this->assertNull(Detector::chapterNumber('序章 雪夜'));
    }

    public function test_ascending_chapter_order_is_kept(): void
    {
        $chapters = [
            ['url' => 'u1', 'title' => '第一节 一梦'],
            ['url' => 'u2', 'title' => '第一零节 谋生'],
            ['url' => 'u3', 'title' => '第一一零节 顺之心隐'],
        ];

        $this->assertSame(
            array_column($chapters, 'title'),
            array_column(Detector::orderChapters($chapters), 'title')
        );
    }

    public function test_descending_chapter_order_is_fixed(): void
    {
        $chapters = [
            ['url' => 'u3', 'title' => '第一一零节 顺之心隐'],
            ['url' => 'u2', 'title' => '第一零节 谋生'],
            ['url' => 'u1', 'title' => '第一节 一梦'],
        ];

        $this->assertSame(
            ['第一节 一梦', '第一零节 谋生', '第一一零节 顺之心隐'],
            array_column(Detector::orderChapters($chapters), 'title')
        );
    }
}
