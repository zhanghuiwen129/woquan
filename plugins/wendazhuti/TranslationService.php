<?php
/**
 * 问答主题 · 英文版 UGC 翻译服务
 *
 * 复用系统 AiService（OpenAI 兼容协议），结果按文本哈希缓存到 qa_i18n_translations。
 * 未配置或调用失败时原样返回中文，绝不阻塞页面渲染。
 */

declare(strict_types=1);

namespace Hublog\Plugin\wendazhuti;

use Hublog\Core\AiService;
use Hublog\Core\Database;
use Hublog\Core\SettingsRepository;

final class TranslationService
{
    /** 插件自建缓存表，不触碰核心迁移 */
    public static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            Database::query(
                'CREATE TABLE IF NOT EXISTS qa_i18n_translations ('
                . ' id INT AUTO_INCREMENT PRIMARY KEY,'
                . ' hash CHAR(32) NOT NULL,'
                . ' lang VARCHAR(8) NOT NULL DEFAULT "en",'
                . ' source TEXT NOT NULL,'
                . ' translated TEXT NOT NULL,'
                . ' created_at DATETIME NOT NULL,'
                . ' UNIQUE KEY uniq_hash_lang (hash, lang)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (\Throwable $e) {
            // 表创建失败时退化为无缓存翻译，不影响页面
        }
    }

    /** @return array 配置：enabled / api_url / api_key / model */
    private static function config(): array
    {
        // 直接读库而非走 300s 缓存：后台开启翻译后立即生效
        $get = static function (string $key, string $fallbackKey = ''): string {
            $v = SettingsRepository::fetchValueByKey($key);
            $v = is_scalar($v) ? trim((string)$v) : '';
            if ($v === '' && $fallbackKey !== '') {
                $v = SettingsRepository::fetchValueByKey($fallbackKey);
                $v = is_scalar($v) ? trim((string)$v) : '';
            }
            return $v;
        };
        return [
            'enabled' => $get('i18n_translate_enabled'),
            'api_url' => $get('i18n_translate_api_url', 'ai_comment_api_url'),
            'api_key' => $get('i18n_translate_api_key', 'ai_comment_api_key'),
            'model'   => $get('i18n_translate_model', 'ai_comment_model'),
        ];
    }

    /**
     * 批量翻译。返回与输入等长、同键的数组；失败项保留原文。
     *
     * @param array<int|string,string> $texts
     * @return array<int|string,string>
     */
    public static function translate(array $texts, string $lang = 'en'): array
    {
        $out = $texts;
        if ($texts === [] || $lang !== 'en') return $out;

        $cfg = self::config();
        if ($cfg['enabled'] !== '1' && $cfg['enabled'] !== 'true') return $out;
        if ($cfg['api_url'] === '') return $out;

        self::ensureTable();

        // 1) 先查缓存
        $pending = [];
        foreach ($texts as $key => $text) {
            $text = (string)$text;
            if (trim($text) === '' || !preg_match('/[\x{4e00}-\x{9fff}]/u', $text)) {
                continue;
            }
            $hash = md5($lang . "\0" . $text);
            try {
                $row = Database::fetchOne(
                    'SELECT translated FROM qa_i18n_translations WHERE hash = ? AND lang = ? LIMIT 1',
                    [$hash, $lang]
                );
                if ($row && isset($row['translated'])) {
                    $out[$key] = (string)$row['translated'];
                    continue;
                }
            } catch (\Throwable $e) {
                // 缓存查询失败直接走翻译
            }
            $pending[$key] = $text;
        }
        if ($pending === []) return $out;

        // 2) 分批调用 AI（每批 20 条，避免单次请求过长）
        $chunks = array_chunk($pending, 20, true);
        foreach ($chunks as $chunk) {
            $translated = self::callAi(array_values($chunk), $cfg);
            $keys = array_keys($chunk);
            foreach ($keys as $i => $key) {
                $en = isset($translated[$i]) ? trim((string)$translated[$i]) : '';
                if ($en === '' || $en === (string)$chunk[$key]) continue;
                $out[$key] = $en;
                self::saveCache((string)$chunk[$key], $en, $lang);
            }
        }
        return $out;
    }

    /** @return array<int,string> */
    private static function callAi(array $texts, array $cfg): array
    {
        if ($texts === []) return [];
        $lines = [];
        foreach ($texts as $i => $text) {
            $lines[] = ($i + 1) . '. ' . str_replace(["\r", "\n"], ' ', $text);
        }
        $system = 'You are a professional Chinese-to-English translator for a Q&A community. '
            . 'Translate each numbered line into natural, fluent English. '
            . 'Keep the exact numbering and one line per item. '
            . 'Preserve code, URLs, brand names and technical terms verbatim. '
            . 'Output only the translated numbered lines, no explanations.';

        try {
            $res = AiService::chatCompletion($system, implode("\n", $lines), [
                'api_url'     => $cfg['api_url'],
                'api_key'     => $cfg['api_key'],
                'model'       => $cfg['model'] !== '' ? $cfg['model'] : 'deepseek-chat',
                'timeout'     => 25,
                'max_tokens'  => 3000,
                'temperature' => 0.2,
            ]);
        } catch (\Throwable $e) {
            return [];
        }
        if (!$res) return [];

        $map = [];
        foreach (preg_split('/\r?\n/', $res) ?: [] as $line) {
            if (preg_match('/^\s*(\d+)\s*[.、)]\s*(.*)$/u', $line, $m)) {
                $idx = (int)$m[1] - 1;
                if ($idx >= 0 && $idx < count($texts)) {
                    $map[$idx] = trim($m[2]);
                }
            }
        }
        return $map;
    }

    private static function saveCache(string $source, string $translated, string $lang): void
    {
        try {
            Database::query(
                'INSERT IGNORE INTO qa_i18n_translations (hash, lang, source, translated, created_at)'
                . ' VALUES (?, ?, ?, ?, ?)',
                [md5($lang . "\0" . $source), $lang, $source, $translated, date('Y-m-d H:i:s')]
            );
        } catch (\Throwable $e) {
            // 忽略缓存写入失败
        }
    }
}
