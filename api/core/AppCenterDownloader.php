<?php
/**
 * 应用中心 · 站点端流式下载器
 *
 * 从 AppCenterClient 拆出下载实现：签名头与 AppCenterClient::request() 完全一致
 * （复用 AppCenterClient::sign()），但响应体不进内存，直接写入 .part 临时文件。
 *
 * 安全约束：
 *  - HEADERFUNCTION 预检 Content-Length，WRITEFUNCTION 累加字节数，双重拦截 20MB 上限；
 *  - 任一失败路径都关闭句柄并删除 .part，控制器无需关心清理细节；
 *  - 临时目录跟随 AppCenterInstaller::testRoot()，测试不污染真实 cache/。
 *
 * AppCenterClient::downloadToTemp() 仍是对外入口，本类不改动既有调用方的签名。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class AppCenterDownloader
{
    private string $apiBase;
    private string $siteKey;
    private string $siteSecret;
    private int $timeout;

    public function __construct(string $apiBase, string $siteKey = '', string $siteSecret = '', int $timeout = 30)
    {
        $this->apiBase = rtrim($apiBase, '/');
        $this->siteKey = $siteKey;
        $this->siteSecret = $siteSecret;
        $this->timeout = $timeout > 0 ? $timeout : 30;
    }

    /**
     * 流式下载到临时文件，返回 ['file','hash','headers','size']。
     *
     * @param array<string,mixed> $params 业务参数（参与签名，不含逻辑路径 s）
     * @return array{file:string,hash:string,headers:array<string,string>,size:int}
     * @throws AppCenterClientException 402=未注册，413/426=超限，其余为传输失败
     */
    public function download(string $path, array $params = []): array
    {
        // 异常类与 AppCenterClient 同文件定义；独立使用本类时先确保类已加载。
        class_exists(AppCenterClient::class, true);

        if (!function_exists('curl_init')) {
            throw new AppCenterClientException('服务端缺少 curl 扩展，无法连接应用中心', 0);
        }
        if ($this->apiBase === '') {
            throw new AppCenterClientException('应用中心 API 地址未配置', 0);
        }
        if ($this->siteKey === '' || $this->siteSecret === '') {
            throw new AppCenterClientException('站点尚未注册（缺少 site_key / site_secret）', 401);
        }

        $url = $this->apiBase . '?s=' . rawurlencode($path);
        if ($params !== []) {
            $url .= '&' . http_build_query($params);
        }
        $ts = (string)time();
        $nonce = bin2hex(random_bytes(12));
        $signature = AppCenterClient::sign($this->siteSecret, 'GET', $path, $ts, $nonce, $params);
        $headers = [
            'Accept: application/json',
            'X-Site-Key: ' . $this->siteKey,
            'X-Site-Timestamp: ' . $ts,
            'X-Site-Nonce: ' . $nonce,
            'X-Site-Signature: ' . $signature,
        ];

        $file = $this->createTempFile();
        $handle = @fopen($file, 'wb');
        if ($handle === false) {
            @unlink($file);
            throw new AppCenterClientException('无法创建下载临时文件', 0);
        }

        $responseHeaders = [];
        $size = 0;
        $prefix = '';
        $abortCode = 0;
        $writeFailed = false;
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => max(60, $this->timeout),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$responseHeaders, &$abortCode): int {
                    $length = strlen($header);
                    $pos = strpos($header, ':');
                    if ($pos !== false) {
                        $name = trim(substr($header, 0, $pos));
                        $value = trim(substr($header, $pos + 1));
                        $responseHeaders[$name] = $value;
                        if (
                            strtolower($name) === 'content-length'
                            && (int)$value > AppCenterClient::MAX_DOWNLOAD_SIZE
                        ) {
                            $abortCode = PackageSignature::ERR_TOO_LARGE;
                            return -1;
                        }
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (
                    $handle,
                    &$size,
                    &$prefix,
                    &$abortCode,
                    &$writeFailed
                ): int {
                    $length = strlen($chunk);
                    if ($size + $length > AppCenterClient::MAX_DOWNLOAD_SIZE) {
                        $abortCode = PackageSignature::ERR_TOO_LARGE;
                        return -1;
                    }
                    if (strlen($prefix) < 512) {
                        $prefix .= substr($chunk, 0, 512 - strlen($prefix));
                    }
                    $written = @fwrite($handle, $chunk);
                    if ($written === false || $written !== $length) {
                        $writeFailed = true;
                        return -1;
                    }
                    $size += $written;
                    return $length;
                },
            ]);
            $caInfo = AppCenterClient::caInfo();
            if ($caInfo !== '') {
                curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
            }
            $executed = curl_exec($ch);
            $error = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            if ($abortCode === PackageSignature::ERR_TOO_LARGE) {
                throw new AppCenterClientException('应用包下载超过 20MB 上限，已中断', $abortCode);
            }
            if ($writeFailed) {
                throw new AppCenterClientException('写入下载临时文件失败', 0);
            }
            if ($executed === false) {
                throw new AppCenterClientException('连接应用中心失败：' . $error, 0);
            }
            if ($httpCode >= 400) {
                throw new AppCenterClientException('应用中心返回 HTTP ' . $httpCode, $httpCode);
            }

            // 错误响应是 JSON 包络：流式写入后从前缀识别并转成业务异常。
            if (str_starts_with(ltrim($prefix), '{')) {
                $decoded = json_decode($prefix, true);
                if (is_array($decoded) && isset($decoded['code']) && (int)$decoded['code'] !== 200) {
                    throw new AppCenterClientException(
                        (string)($decoded['message'] ?? '下载失败'),
                        (int)$decoded['code']
                    );
                }
            }

            fclose($handle);
            $handle = null;

            $hash = '';
            foreach ($responseHeaders as $name => $value) {
                if (strtolower((string)$name) === 'x-package-hash') {
                    $hash = strtolower(trim((string)$value));
                    break;
                }
            }
            return ['file' => $file, 'hash' => $hash, 'headers' => $responseHeaders, 'size' => $size];
        } catch (\Throwable $e) {
            if ($handle !== null) {
                fclose($handle);
            }
            @unlink($file);
            throw $e;
        }
    }

    /** 创建隔离的 .part 临时文件路径；测试时跟随 AppCenterInstaller::setTestRoot()。 */
    private function createTempFile(): string
    {
        $testRoot = AppCenterInstaller::testRoot();
        $root = $testRoot ?? dirname(__DIR__, 2);
        $tmpBase = rtrim($root, '/\\') . '/cache/app-center-tmp';
        if (!is_dir($tmpBase) && !@mkdir($tmpBase, 0775, true) && !is_dir($tmpBase)) {
            throw new AppCenterClientException('无法创建下载临时目录', 0);
        }
        return $tmpBase . '/download_' . bin2hex(random_bytes(8)) . '.part';
    }
}
