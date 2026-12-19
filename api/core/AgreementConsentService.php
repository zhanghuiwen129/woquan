<?php
/**
 * 用户协议 / 隐私政策 同意留痕（唯一权威）
 *
 * 《个人信息保护法》告知同意的证据链 + 公安部令第176号第七条第（十）项：
 * 用户注册即视为同意《用户协议》《隐私政策》，须留下"谁、何时、哪个版本、什么IP/UA"的证据。
 *
 * 设计要点：
 *   - 版本标识 = 当前生效正文的短哈希（后台若覆盖文本，正文变则哈希变），
 *     不依赖后台必填版本戳（历史站点没有 updated_at，哈希照样能区分版本）；
 *   - 注册写 user + privacy 两条；实名场景由认证流程单独调用 record()；
 *   - 登录按"每人每天每协议一条"去重，避免每次登录膨胀（登录即同意的证据仍需保留每日最新）；
 *   - 全部写操作包 try/catch：留痕失败不得阻断注册/登录主流程（合规是增强，不是可用性风险）。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class AgreementConsentService
{
    public const TYPE_USER = 'user';
    public const TYPE_PRIVACY = 'privacy';
    public const TYPE_REALNAME = 'realname';

    public const SCENE_REGISTER = 'register';
    public const SCENE_LOGIN = 'login';

    /** 注册成功：写《用户协议》《隐私政策》两条同意留痕 */
    public static function recordRegistration(int $userId, string $ip, string $ua): void
    {
        foreach ([self::TYPE_USER, self::TYPE_PRIVACY] as $type) {
            self::record($userId, self::SCENE_REGISTER, $type, $ip, $ua);
        }
    }

    /**
     * 登录成功：按"每人每天每协议一条"留痕（登录即同意，但避免每次登录都写）。
     * 当天已存在则更新 IP/UA/版本，保证证据是当日最新的。
     */
    public static function recordLogin(int $userId, string $ip, string $ua): void
    {
        $today = date('Y-m-d');
        foreach ([self::TYPE_USER, self::TYPE_PRIVACY] as $type) {
            $version = self::versionOf($type);
            try {
                $exists = Database::fetchColumn(
                    "SELECT id FROM user_agreement_consents
                     WHERE user_id = ? AND scene = ? AND agreement_type = ?
                       AND created_at >= ? ORDER BY id DESC LIMIT 1",
                    [$userId, self::SCENE_LOGIN, $type, $today . ' 00:00:00']
                );
                if ($exists !== false && $exists !== null) {
                    Database::update('user_agreement_consents', [
                        'version' => $version,
                        'ip'      => mb_substr($ip, 0, 45),
                        'ua'      => mb_substr($ua, 0, 255),
                    ], 'id = ?', [(int)$exists]);
                    continue;
                }
            } catch (\Throwable $e) {
                // 去重查询失败不阻断本条写入；下方 INSERT 照常尝试
            }
            self::record($userId, self::SCENE_LOGIN, $type, $ip, $ua, $version);
        }
    }

    /** 写一条同意留痕（异常吞掉，绝不阻断主流程） */
    public static function record(int $userId, string $scene, string $type, string $ip, string $ua, ?string $version = null): void
    {
        if ($userId <= 0 || !in_array($type, [self::TYPE_USER, self::TYPE_PRIVACY, self::TYPE_REALNAME], true)) {
            return;
        }
        $scene = in_array($scene, [self::SCENE_REGISTER, self::SCENE_LOGIN, 'phone'], true) ? $scene : self::SCENE_REGISTER;
        try {
            Database::insert('user_agreement_consents', [
                'user_id'       => $userId,
                'scene'         => $scene,
                'agreement_type'=> $type,
                'version'       => $version ?? self::versionOf($type),
                'ip'            => mb_substr($ip, 0, 45),
                'ua'            => mb_substr($ua, 0, 255),
                'created_at'    => Helper::now(),
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不阻断注册/登录
        }
    }

    /**
     * 当前生效协议版本 = 正文短哈希。
     * 优先取后台覆盖文本（settings.agreement_<type>_text），无则取缺省正文。
     */
    public static function versionOf(string $type): string
    {
        $type = in_array($type, [self::TYPE_USER, self::TYPE_PRIVACY, self::TYPE_REALNAME], true) ? $type : self::TYPE_USER;
        $text = '';
        try {
            $override = SettingsRepository::get('agreement_' . $type . '_text', '');
            $text = is_string($override) && $override !== '' ? $override : AgreementTexts::get($type);
        } catch (\Throwable $e) {
            try {
                $text = AgreementTexts::get($type);
            } catch (\Throwable $ignore) {
                $text = $type;
            }
        }
        return 'v1:' . substr(hash('sha256', $text), 0, 16);
    }
}
