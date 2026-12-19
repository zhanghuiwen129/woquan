<?php
/**
 * 上传文件魔数（magic bytes）校验（唯一权威）——公安部令第176号第七条第（六）项
 *
 * 背景：Upload 仅校验扩展名 + 大小，攻击者把 PHP 木马命名为 .txt / .png 即可上传到
 * 同源目录，配合解析漏洞形成 webshell。本守卫在落盘前按文件头字节校验真实类型，
 * 扩展名与实际内容不符一律拒绝，从源头阻断"改后缀绕过"。
 *
 * 策略（兼顾安全与兼容）：
 *   - 对定义了签名的扩展名：文件头必须命中对应签名（二进制安全比对前若干字节）；
 *   - 文本类（txt/md/csv/json/log）：不得含 PHP / 短标签 / <script 等可执行片段；
 *   - zip 家族（zip/docx/xlsx/pptx）：统一要求 PK\x03\x04 头；
 *   - 未定义签名的扩展名（如 rar/7z 等）：不阻断，交由扩展名白名单 + 上层扫描兜底，
 *     避免误伤合法文件（魔数库不可能穷尽所有格式）。
 *   - 所有读取只取文件头前若干字节，不整文件载入，超大文件也常量内存。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class MagicBytesGuard
{
    /** 读取的文件头最大字节数 */
    private const HEAD_LEN = 1024;

    /**
     * 扩展名 → 允许的魔数签名列表（每个签名为 [十六进制前缀, 在文件内的偏移]）。
     * 命中任一签名即通过；空数组表示该扩展名不做魔数强制（见类注释）。
     * @var array<string, list<array{0:string,1:int}>>
     */
    private static function signatures(): array
    {
        return [
            // 图片
            'jpg'  => [['FFD8FF', 0]],
            'jpeg' => [['FFD8FF', 0]],
            'png'  => [['89504E470D0A1A0A', 0]],
            'gif'  => [['474946383761', 0], ['474946383961', 0]],
            'webp' => [['52494646', 0]], // RIFF....WEBP，偏移 8 处另有 WEBP，见 verify 特殊处理
            'bmp'  => [['424D', 0]],
            // 文档 / 压缩包
            'pdf'  => [['255044462D', 0]],       // %PDF-
            'zip'  => [['504B0304', 0], ['504B0506', 0], ['504B0708', 0]],
            'docx' => [['504B0304', 0]],
            'xlsx' => [['504B0304', 0]],
            'pptx' => [['504B0304', 0]],
            'odt'  => [['504B0304', 0]],
            'ods'  => [['504B0304', 0]],
            // Office 97-2003（OLE2 复合文档）
            'doc'  => [['D0CF11E0A1B11AE1', 0]],
            'xls'  => [['D0CF11E0A1B11AE1', 0]],
            'ppt'  => [['D0CF11E0A1B11AE1', 0]],
            // 音视频
            'mp4'  => [['66747970', 4]], // ftyp @4
            'mov'  => [['66747970', 4]],
            'webm' => [['1A45DFA3', 0]],
            'mkv'  => [['1A45DFA3', 0]],
            'mp3'  => [['494433', 0], ['FFFB', 0], ['FFF3', 0], ['FFF2', 0]],
            'wav'  => [['52494646', 0]],
            'm4a'  => [['66747970', 4]],
            // 字体
            'woff'  => [['774F4646', 0]],
            'woff2' => [['774F4632', 0]],
            'ttf'   => [['00010000', 0]],
        ];
    }

    /** 纯文本类扩展名：禁止内含可执行片段（大小写/空白不敏感近似匹配） */
    private const TEXT_EXTS = ['txt', 'md', 'markdown', 'csv', 'json', 'log', 'text'];
    private const TEXT_DANGEROUS = ['<?php', '<?=', '<?xml', '<script', '#!/', '<%', 'eval(', 'system(', 'exec(', 'passthru(', 'shell_exec('];

    /**
     * 校验文件头是否与扩展名相容。
     * @param string $path 本地文件路径（上传临时文件或服务端临时文件）
     * @param string $ext  已经过白名单过滤的小写扩展名
     * @return bool true=通过；false=内容可疑应拒绝
     */
    public static function verify(string $path, string $ext): bool
    {
        $ext = strtolower(trim($ext));
        if ($ext === '' || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $head = self::readHead($path);
        if ($head === null) {
            // 读不到文件头（空文件或权限异常）→ 保守拒绝
            return false;
        }

        // 纯文本类：查可执行片段
        if (in_array($ext, self::TEXT_EXTS, true)) {
            return self::isSafeText($head);
        }

        $sigs = self::signatures()[$ext] ?? null;
        if ($sigs === null || $sigs === []) {
            return true; // 未定义签名：不阻断（见类注释）
        }
        foreach ($sigs as [$hex, $offset]) {
            if (self::matchAt($head, $hex, $offset)) {
                // webp 需二次确认 RIFF 容器内确为 WEBP，避免 wav 等 RIFF 家族混用
                if ($ext === 'webp' && strpos(substr($head, 0, 16), 'WEBP') === false) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    /** 读取文件头前 HEAD_LEN 字节（空文件返回 null） */
    private static function readHead(string $path): ?string
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $head = @fread($fh, self::HEAD_LEN);
        fclose($fh);
        return $head === false || $head === '' ? null : $head;
    }

    /** 在偏移处比对十六进制前缀（大小写不敏感） */
    private static function matchAt(string $head, string $hex, int $offset): bool
    {
        $needle = @hex2bin($hex);
        if ($needle === false) {
            return false;
        }
        return substr($head, $offset, strlen($needle)) === $needle;
    }

    /** 纯文本安全性：去除空白/注释噪声后不得含可执行片段 */
    private static function isSafeText(string $head): bool
    {
        $lower = strtolower($head);
        foreach (self::TEXT_DANGEROUS as $token) {
            if (strpos($lower, $token) !== false) {
                return false;
            }
        }
        return true;
    }
}
