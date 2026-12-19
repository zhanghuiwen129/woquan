<?php
/**
 * 问答主题 · 中文用户名转拼音（ICU Han-Latin）
 *
 * 只用于「显示文本」，不改写 data-username / onclick 等路由属性，
 * 保证英文版链接仍能定位到原中文用户名。
 */

declare(strict_types=1);

namespace Hublog\Plugin\wendazhuti;

final class Pinyin
{
    /** @var \Transliterator|null */
    private static $transliterator = null;

    /** 常见复姓：合并为单姓形式，避免「Ou Yang」被误拆成两个字 */
    private const COMPOUND_SURNAMES = [
        'ou yang' => 'ouyang', 'shang guan' => 'shangguan',
        'si ma' => 'sima', 'zhu ge' => 'zhuge', 'dong fang' => 'dongfang',
        'xia hou' => 'xiahou', 'huang fu' => 'huangfu', 'yu chi' => 'yuchi',
        'gong sun' => 'gongsun', 'mu rong' => 'murong', 'chang sun' => 'changsun',
        'yu wen' => 'yuwen', 'si tu' => 'situ', 'xian yu' => 'xianyu',
        'lv qiu' => 'lvqiu', 'zhong li' => 'zhongli', 'xuan yuan' => 'xuanyuan',
    ];

    /**
     * 把中文人名转成拼音。非纯中文（如英文用户名）原样返回。
     */
    public static function toLatin(string $text): string
    {
        $text = trim($text);
        if ($text === '' || !preg_match('/^[\x{4e00}-\x{9fff}·]{2,12}$/u', $text)) {
            return $text;
        }
        if (self::$transliterator === null) {
            self::$transliterator = class_exists('Transliterator')
                ? \Transliterator::create('Han-Latin')
                : false;
        }
        if (!self::$transliterator) {
            return $text;
        }

        $s = self::$transliterator->transliterate($text);
        $s = \Normalizer::normalize($s, \Normalizer::FORM_D);
        $s = preg_replace('/[\x{0300}-\x{036f}]/u', '', $s) ?? '';
        $s = preg_replace('/[^a-zA-Z\s]/u', ' ', $s) ?? '';
        $s = strtolower(trim(preg_replace('/\s+/', ' ', $s) ?? ''));
        if ($s === '') {
            return $text;
        }

        foreach (self::COMPOUND_SURNAMES as $zh => $en) {
            if (strpos($s, $zh) === 0) {
                $s = $en . substr($s, strlen($zh));
                break;
            }
        }

        $parts = explode(' ', $s);
        foreach ($parts as &$p) {
            $p = $p === '' ? '' : ucfirst($p);
        }
        unset($p);

        return implode(' ', array_filter($parts));
    }
}
