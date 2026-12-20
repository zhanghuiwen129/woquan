<?php
/**
 * FAQPage 结构化数据注入（GEO/AEO 的站点级通用能力）
 *
 * 从最终渲染完成的 HTML 中现场解析可见问答对，按 schema.org/FAQPage 打标。
 * 关键约束：JSON-LD 必须与用户实际看到的问答逐条一致——搜索/AI 引擎会校验
 * 可见内容与标记的一致性，硬编码清单在改文案或翻译后必然漂移并被降权。
 *
 * 本类不依赖主题、插件或站点文案：只要页面存在
 * details.help-item > summary + .help-answer 结构即自动生效；
 * 无匹配结构的页面原样返回，零副作用。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class FaqSchema
{
    /**
     * 幂等注入：已有 FAQPage 标记时跳过；解析不到有效问答时原样返回。
     */
    public static function inject(string $html): string
    {
        if ($html === '' || strpos($html, '</head>') === false) {
            return $html;
        }
        // 只识别真正的结构化数据脚本，避免正文里出现 "FAQPage" 字样导致误跳过
        if (preg_match('#<script type="application/ld\+json">[^<]*"FAQPage"#i', $html)) {
            return $html;
        }
        $pattern = '/<details\b[^>]*class="[^"]*\bhelp-item\b[^"]*"[^>]*>\s*'
            . '<summary\b[^>]*>(.*?)<\/summary>\s*'
            . '<div\b[^>]*class="[^"]*\bhelp-answer\b[^"]*"[^>]*>(.*?)<\/div>/si';
        if (!preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
            return $html;
        }
        // 链接文字属于可见内容，strip_tags 保留其文本；实体还原后折叠空白
        $clean = static function (string $raw): string {
            $text = strip_tags($raw);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out = preg_replace('/\s+/u', ' ', $text);
            return trim(is_string($out) ? $out : $text);
        };
        $items = [];
        foreach ($matches as $m) {
            $question = $clean($m[1]);
            $answer = $clean($m[2]);
            if ($question === '' || $answer === '') {
                continue;
            }
            $items[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ];
        }
        if ($items === []) {
            return $html;
        }
        $lang = 'zh-CN';
        if (preg_match('/<html\b[^>]*\blang=["\']([^"\']+)["\']/i', $html, $langMatch)) {
            $lang = (string)$langMatch[1];
        }
        $json = json_encode(
            [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'inLanguage' => $lang,
                'mainEntity' => $items,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        );
        if (!is_string($json)) {
            return $html;
        }
        // HEX_TAG 杜绝答案正文里的 </script> 提前闭合脚本块
        return str_replace('</head>', '<script type="application/ld+json">' . $json . '</script>' . "\n</head>", $html);
    }
}
