<?php
/**
 * SeoPush 出站 HTTP 客户端
 *
 * - curl 的 CONNECTTIMEOUT / TIMEOUT 取自 seo_push_http_timeout；
 * - SSL 校验强制开启，禁止跟随跳转；
 * - 可注入 transport callable 便于单元测试 mock（不发起真实网络请求）。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

final class HttpClient
{
    /** @var callable(string,string,string,int):array|null */
    private $transport;
    private int $timeout;

    /**
     * @param array  $cfg       插件配置
     * @param callable|null $transport 测试注入：fn($url,$contentType,$body,$timeout):array
     */
    public function __construct(array $cfg = [], ?callable $transport = null)
    {
        $this->timeout = Config::positiveInt($cfg, 'seo_push_http_timeout', 5);
        $this->transport = $transport;
    }

    /**
     * 发送 POST 请求。
     *
     * @return array{ok:bool,http_code:int,body:string,error:string}
     *         ok 表示"传输层没有出错"，业务成败由各 Adapter::parseResponse() 判定。
     */
    public function post(string $url, string $contentType, string $body): array
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return self::result(false, 0, '', '非法的请求协议');
        }

        if ($this->transport !== null) {
            $raw = call_user_func($this->transport, $url, $contentType, $body, $this->timeout);
            return is_array($raw) ? self::normalize($raw) : self::result(false, 0, '', 'transport 返回格式非法');
        }

        if (!function_exists('curl_init')) {
            return self::result(false, 0, '', 'PHP curl 扩展不可用');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return self::result(false, 0, '', 'curl 初始化失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_USERAGENT      => 'Hublog-SeoPush/1.0',
            CURLOPT_HTTPHEADER     => [
                'Content-Type: ' . $contentType,
                'Accept: application/json, text/plain, */*',
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string)curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return self::result(false, $code, '', $error !== '' ? $error : '请求失败');
        }
        return self::result(true, $code, (string)$raw, '');
    }

    /** @return array{ok:bool,http_code:int,body:string,error:string} */
    private static function normalize(array $raw): array
    {
        return self::result(
            !empty($raw['ok']),
            (int)($raw['http_code'] ?? 0),
            (string)($raw['body'] ?? ''),
            (string)($raw['error'] ?? '')
        );
    }

    private static function result(bool $ok, int $code, string $body, string $error): array
    {
        return ['ok' => $ok, 'http_code' => $code, 'body' => $body, 'error' => $error];
    }
}
