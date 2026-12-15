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

    #[DataProvider('punctuatedTitles')]
    public function test_titles_with_punctuation_and_spaces_are_recognized(string $title): void
    {
        $this->assertTrue(Detector::looksLikeChapter($title), $title);
    }

    public static function punctuatedTitles(): array
    {
        return [
            ['第1010章 结束了吗？'],
            ['第1008章 两难之境！'],
            ['第906章 支援，'],
            ['第41章 聚阴，凝魂'],
            ['第120章 不看了，走了'],
            ['第999章 双方的准备。'],
            ['番外 不见星空'],
            ['番外 请老祖宗出棺'],
        ];
    }

    public function test_plain_navigation_links_are_not_chapters(): void
    {
        $this->assertFalse(Detector::looksLikeChapter('首页'));
        $this->assertFalse(Detector::looksLikeChapter('从枯木开始打造寰宇第一仙族最新章节'));
        $this->assertFalse(Detector::looksLikeChapter('笔趣阁www.blqiuge.cc'));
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

    public function test_latest_chapter_block_is_moved_to_end(): void
    {
        $titles = ['第1010章 结束', '第1009章 五脏升天', '第1008章 两难之境'];

        for ($i = 1; $i <= 25; $i++) {
            $titles[] = '第' . $i . '章 正文' . $i;
        }

        $chapters = [];

        foreach ($titles as $i => $title) {
            $chapters[] = ['url' => 'u' . $i, 'title' => $title];
        }

        $ordered = Detector::orderChapters($chapters);
        $result = array_column($ordered, 'title');

        $this->assertSame('第1章 正文1', $result[0]);
        $this->assertSame('第25章 正文25', $result[24]);
        $this->assertSame(['第1009章 五脏升天', '第1010章 结束'], array_slice($result, -2));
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
