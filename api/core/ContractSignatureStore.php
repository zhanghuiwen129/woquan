<?php
/**
 * Hublog 授权合同手写签名 PNG 存储与校验（V107）
 *
 * 从 ContractService 拆出，单职责：校验 dataURL → 判笔画非空 → 落盘 → 生成哈希/路径。
 * 安全红线：签名有效性一律从 PNG 二进制派生，禁止直接用前端上报的 drawn/hash。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class ContractSignatureStore
{
    /** 签名 PNG 体积上限（字节） */
    public const MAX_BYTES = 262144; // 256KB

    private const MIN_WIDTH = 32;
    private const MIN_HEIGHT = 16;
    private const MAX_WIDTH = 4096;
    private const MAX_HEIGHT = 1024;

    private static function signatureDir(): string
    {
        return dirname(__DIR__) . '/data/contract_signatures';
    }

    /**
     * 校验并落盘手写签名 PNG，把派生字段写回 body。
     *
     * @param array<string,mixed> $body 合同正文（引用修改）
     * @return array{ok:bool,error:string}
     */
    public static function apply(array &$body, string $dataUrl, string $contractNo, string $inputType): array
    {
        if (!preg_match('/^data:image\/png;base64,(.+)$/s', $dataUrl, $m)) {
            return ['ok' => false, 'error' => '签名图像格式不合法（仅接受 PNG dataURL）'];
        }
        $png = base64_decode($m[1], true);
        if ($png === false || strlen($png) < 64) {
            return ['ok' => false, 'error' => '签名图像数据无效'];
        }
        if (strlen($png) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => '签名图像过大（上限 256KB）'];
        }
        // PNG 魔数校验
        if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return ['ok' => false, 'error' => '签名图像不是有效 PNG'];
        }
        $size = @getimagesizefromstring($png);
        if ($size === false || $size[0] < self::MIN_WIDTH || $size[1] < self::MIN_HEIGHT
            || $size[0] > self::MAX_WIDTH || $size[1] > self::MAX_HEIGHT) {
            return ['ok' => false, 'error' => '签名图像尺寸不合法'];
        }
        if (!in_array($inputType, ['touch', 'pen', 'mouse'], true)) {
            return ['ok' => false, 'error' => '签名输入方式不合法'];
        }

        // 服务端判定笔画非空：非透明且非近白像素计数
        $inkPixels = self::countInkPixels($png, (int)$size[0], (int)$size[1]);
        if ($inkPixels < 12) {
            return ['ok' => false, 'error' => '签名区没有有效笔画，请在签名区手写签名'];
        }

        $dir = self::signatureDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => '签名存储目录不可用'];
        }
        // 文件名只用合同号白名单字符，防路径穿越
        $safeName = preg_replace('/[^A-Za-z0-9_-]/', '', $contractNo);
        if ($safeName === '' || $safeName !== $contractNo) {
            return ['ok' => false, 'error' => '合同编号不合法'];
        }
        $path = $dir . '/' . $safeName . '.png';
        if (file_put_contents($path, $png, LOCK_EX) === false) {
            return ['ok' => false, 'error' => '签名文件写入失败'];
        }
        @chmod($path, 0640);

        $body['signature_image_hash'] = hash('sha256', $png);
        $body['signature_image_path'] = 'data/contract_signatures/' . $safeName . '.png';
        $body['signature_input_type'] = $inputType;
        $body['signature_drawn'] = true;

        return ['ok' => true, 'error' => ''];
    }

    /** 非透明且非近白色像素计数（GD 不可用时按文件体积粗判） */
    private static function countInkPixels(string $png, int $w, int $h): int
    {
        if (function_exists('imagecreatefromstring')) {
            $img = @imagecreatefromstring($png);
            if ($img !== false) {
                $count = 0;
                for ($y = 0; $y < $h; $y++) {
                    for ($x = 0; $x < $w; $x++) {
                        $rgba = @imagecolorat($img, $x, $y);
                        $a = ($rgba >> 24) & 0x7F;
                        $r = ($rgba >> 16) & 0xFF;
                        $g = ($rgba >> 8) & 0xFF;
                        $b = $rgba & 0xFF;
                        if ($a > 100) {
                            continue;
                        }
                        if ($r > 240 && $g > 240 && $b > 240) {
                            continue;
                        }
                        $count++;
                        if ($count >= 64) {
                            imagedestroy($img);
                            return $count;
                        }
                    }
                }
                imagedestroy($img);
                return $count;
            }
        }
        return strlen($png) > 1024 ? 64 : 0;
    }

    /** 读取签名文件绝对路径（路径白名单 + hash 校验） */
    public static function file(string $relativePath, string $expectedHash): ?string
    {
        if (!preg_match('#^data/contract_signatures/[A-Za-z0-9_-]+\.png$#', $relativePath)) {
            return null;
        }
        $file = dirname(__DIR__) . '/' . $relativePath;
        if (!is_file($file)) {
            return null;
        }
        if ($expectedHash !== '' && hash_file('sha256', $file) !== $expectedHash) {
            return null;
        }
        return $file;
    }
}
