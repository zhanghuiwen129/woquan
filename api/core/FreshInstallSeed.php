<?php
/**
 * 全新安装集中种子 —— 由 scripts/build_fresh_seed.php 从纯净参考库生成，勿手工编辑。
 *
 * 用途：install.php 全新安装时一次性写入全部默认数据，不再循环跑 migrate36~118 拿种子。
 * 历史迁移文件保留，仅供老库升级使用（老库仍按版本号逐个补表补列补种子）。
 *
 * 动态字段在 apply() 时生成：时间戳用 NOW()，系统用户密码用随机 bcrypt，
 * plugin_states 状态行、schema_versions 版本号按规则写入。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class FreshInstallSeed
{
    public const SCHEMA_VERSION = 118;

    /** @var array<string,list<array<string,mixed>>> */
    private const SEEDS = [
        'settings' => [
            ['id' => 1, 'key' => 'site_name', 'value' => '我圈', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 2, 'key' => 'site_desc', 'value' => '轻量级多用户社区博客系统', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 3, 'key' => 'site_icp', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 4, 'key' => 'site_keywords', 'value' => '我圈,博客,社区,朋友圈', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 5, 'key' => 'site_description', 'value' => '轻量级多用户社区博客系统，分享生活点滴。', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 6, 'key' => 'site_stats_code', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 7, 'key' => 'allow_register', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 8, 'key' => 'allow_post', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 9, 'key' => 'allow_like', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 10, 'key' => 'allow_comment', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 11, 'key' => 'upload_max_images', 'value' => '9', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 12, 'key' => 'upload_max_size', 'value' => '10', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 13, 'key' => 'upload_compress', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 14, 'key' => 'upload_max_width', 'value' => '1920', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 15, 'key' => 'post_max_length', 'value' => '2000', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 16, 'key' => 'post_collapse_length', 'value' => '300', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 17, 'key' => 'upload_max_attachments', 'value' => '5', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 18, 'key' => 'upload_max_attachment_size', 'value' => '50', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 19, 'key' => 'upload_attachment_exts', 'value' => 'zip,rar,7z,pdf,doc,docx,xls,xlsx,ppt,pptx,txt', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 20, 'key' => 'rate_limit_requests', 'value' => '1500', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 21, 'key' => 'rate_limit_window', 'value' => '60', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 22, 'key' => 'allow_guest_download_attachment', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 23, 'key' => 'upload_max_avatar_size', 'value' => '5', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 24, 'key' => 'post_title_preview_length', 'value' => '150', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 25, 'key' => 'title_required', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 26, 'key' => 'url_rewrite', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 27, 'key' => 'ai_comment_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 28, 'key' => 'ai_comment_provider', 'value' => 'ollama', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 29, 'key' => 'ai_comment_api_url', 'value' => 'http://localhost:11434/v1/chat/completions', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 30, 'key' => 'ai_comment_api_key', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 31, 'key' => 'ai_comment_model', 'value' => 'llama3.2', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 32, 'key' => 'ai_comment_prompt', 'value' => '你是一位热心的网友，正在浏览朋友圈。请根据下面这条动态，用 30-80 字发表一句真诚、有趣或带点幽默的评论。不要使用 emoji 以外的特殊字符，不要解释你在做什么，直接输出评论内容即可。', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 33, 'key' => 'ai_comment_max_length', 'value' => '200', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 34, 'key' => 'ai_comment_timeout', 'value' => '30', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 35, 'key' => 'ai_audit_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 36, 'key' => 'ai_audit_provider', 'value' => 'ollama', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 37, 'key' => 'ai_audit_api_url', 'value' => 'http://localhost:11434/v1/chat/completions', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 38, 'key' => 'ai_audit_api_key', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 39, 'key' => 'ai_audit_model', 'value' => 'llama3.2', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 40, 'key' => 'ai_audit_custom_words', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 41, 'key' => 'smart_summary_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 42, 'key' => 'smart_summary_provider', 'value' => 'deepseek', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 43, 'key' => 'smart_summary_api_url', 'value' => 'https://api.deepseek.com/v1/chat/completions', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 44, 'key' => 'smart_summary_api_key', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 45, 'key' => 'smart_summary_model', 'value' => 'deepseek-chat', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 46, 'key' => 'smart_search_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 47, 'key' => 'smart_search_provider', 'value' => 'deepseek', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 48, 'key' => 'smart_search_api_url', 'value' => 'https://api.deepseek.com/v1/embeddings', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 49, 'key' => 'smart_search_api_key', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 50, 'key' => 'smart_search_model', 'value' => 'text-embedding-v1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 51, 'key' => 'smart_recommend_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 52, 'key' => 'smart_recommend_max_items', 'value' => '20', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 53, 'key' => 'allow_mention', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 54, 'key' => 'allow_location', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 55, 'key' => 'allow_anonymous_post', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 56, 'key' => 'mention_max_count', 'value' => '10', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 57, 'key' => 'watermark_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 58, 'key' => 'watermark_type', 'value' => 'text', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 59, 'key' => 'watermark_text', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 60, 'key' => 'watermark_font_size', 'value' => '16', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 61, 'key' => 'watermark_color', 'value' => '#FFFFFF', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 62, 'key' => 'watermark_opacity', 'value' => '60', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 63, 'key' => 'watermark_position', 'value' => 'bottom-right', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 64, 'key' => 'watermark_margin', 'value' => '16', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 65, 'key' => 'watermark_rotate', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 66, 'key' => 'watermark_shadow', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 67, 'key' => 'watermark_image', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 68, 'key' => 'watermark_image_scale', 'value' => '20', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 69, 'key' => 'watermark_min_size', 'value' => '200', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 70, 'key' => 'watermark_apply_avatar', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 71, 'key' => 'watermark_font_path', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 72, 'key' => 'password_min_length', 'value' => '8', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 73, 'key' => 'password_require_upper', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 74, 'key' => 'password_require_lower', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 75, 'key' => 'password_require_digit', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 76, 'key' => 'password_require_special', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 77, 'key' => 'mail_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 78, 'key' => 'mail_host', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 79, 'key' => 'mail_port', 'value' => '587', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 80, 'key' => 'mail_username', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 81, 'key' => 'mail_password', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 82, 'key' => 'mail_from_name', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 83, 'key' => 'mail_from_email', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 84, 'key' => 'mail_encryption', 'value' => 'tls', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 85, 'key' => 'email_verification_required', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 86, 'key' => 'allow_scheduled_post', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 87, 'key' => 'custom_theme_color', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 88, 'key' => 'site_language', 'value' => 'zh-CN', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 89, 'key' => 'allow_language_switch', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 90, 'key' => 'backup_auto_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 91, 'key' => 'backup_auto_frequency', 'value' => 'daily', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 92, 'key' => 'backup_auto_keep', 'value' => '7', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 93, 'key' => 'report_auto_hide_threshold', 'value' => '5', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 94, 'key' => 'report_auto_notify_admin', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 95, 'key' => 'seo_sitemap_enabled', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 96, 'key' => 'seo_robots_txt', 'value' => 'User-agent: *
Allow: /', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 97, 'key' => 'admin_batch_limit', 'value' => '100', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 98, 'key' => 'export_format', 'value' => 'json', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 99, 'key' => 'plugin_management_enabled', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 100, 'key' => 'license_enabled', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 101, 'key' => 'license_key', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 102, 'key' => 'license_data', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 103, 'key' => 'license_last_check', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 104, 'key' => 'license_verify_mode', 'value' => 'local', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 105, 'key' => 'license_remote_url', 'value' => 'https://woquan.com.cn', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 106, 'key' => 'license_remote_pubkey', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 107, 'key' => 'license_bind_domain', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 108, 'key' => 'license_integrity_check', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 109, 'key' => 'license_integrity_lenient', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 110, 'key' => 'license_unauth_max_users', 'value' => '3', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 111, 'key' => 'license_unauth_max_posts', 'value' => '10', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 112, 'key' => 'license_unauth_allow_ai', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 113, 'key' => 'license_unauth_allow_plugins', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 114, 'key' => 'license_unauth_allow_chat', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 115, 'key' => 'license_unauth_allow_stats', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 116, 'key' => 'license_unauth_allow_export', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 117, 'key' => 'license_unauth_allow_theme', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 118, 'key' => 'license_unauth_allow_scheduled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 119, 'key' => 'license_unauth_show_banner', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 120, 'key' => 'license_public_key', 'value' => '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA0o0/Hw9lhGPcLx7gM8tP
F4iQqPjX8R5d0JnMm8gBk7HqLd+QmJl9U5Lq5JmYjVJ3k5sYzQv3k7C6s1Wq0XtM
uJwRfYjLqJ8V1sY0uE6Xk0n5ZbFk6sXb0hYnWq1TlHqB0l0mG7uK1Y5D8s9Vp6bR
Yl1c1sGmY2Zk3J5fH4w3d2xG6l7D0Qa4jM3s8o9F3r5V2l7j0n3Q6zC1b9k8L5e7
iQ4vN3c1u0j9lHk7G6T0z9o0V5n2J4tK9vN3sM4w8lU3oP5XqL1bD6N0jR8t2v9M
K3vQ7G5n9YpT0Z7XsL3a4Qe7T8v9D1cX5u0jM3sY6fQ2u9Tz8n0L5r1K6fN7w3e9
mQIDAQAB
-----END PUBLIC KEY-----', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 121, 'key' => 'wheel_cost', 'value' => '20', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 122, 'key' => 'wheel_free_daily', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 123, 'key' => 'mall_switch', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 124, 'key' => 'shop_user_post', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 125, 'key' => 'shop_notice', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 126, 'key' => 'fulltext_enabled', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 127, 'key' => 'circle_subscribe_days', 'value' => '365', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 128, 'key' => 'circle_expire_remind_days', 'value' => '7', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 129, 'key' => 'circle_sub_auto_cleanup', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 130, 'key' => 'contentpay_commission_rate', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 131, 'key' => 'contentpay_refund_window_days', 'value' => '7', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 132, 'key' => 'contentpay_settle_reserve_rate', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 133, 'key' => 'contentpay_allow_no_reason_refund', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 134, 'key' => 'contentpay_refund_notice_required', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 135, 'key' => 'contentpay_refund_fee_rate', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 136, 'key' => 'contentpay_refund_fee_bearer', 'value' => 'reader', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 137, 'key' => 'contentpay_direct_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 138, 'key' => 'contentpay_iap_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 139, 'key' => 'contentpay_order_timeout_min', 'value' => '30', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 140, 'key' => 'contentpay_iap_shared_secret', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 141, 'key' => 'contentpay_iap_sandbox', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 142, 'key' => 'contentpay_withdraw_fee_rate', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 143, 'key' => 'contentpay_withdraw_min_cents', 'value' => '1000', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 144, 'key' => 'contentpay_withdraw_daily_limit_cents', 'value' => '500000', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 145, 'key' => 'contentpay_withdraw_realname_required', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 146, 'key' => 'contentpay_withdraw_channel', 'value' => 'manual', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 147, 'key' => 'contentpay_withdraw_tax_voucher_required', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 148, 'key' => 'contentpay_withdraw_wxpay_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 149, 'key' => 'contentpay_withdraw_alipay_enabled', 'value' => '0', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 150, 'key' => 'contentpay_withdraw_wxpay_scene_id', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 151, 'key' => 'contentpay_withdraw_alipay_identity_type', 'value' => 'ALIPAY_LOGON_ID', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 152, 'key' => 'log_retention_days', 'value' => '180', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 153, 'key' => 'personalized_recommend_enabled', 'value' => '1', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 154, 'key' => 'site_police_beian', 'value' => '', 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
        ],
        'badges' => [
            ['id' => 1, 'badge_key' => 'phone_verified', 'name' => '手机已认证', 'desc' => '账号已完成手机号绑定，具备可联系渠道', 'category' => 'auth', 'icon' => 'phone', 'color' => '#3b8cfa', 'rule_type' => 'realtime', 'threshold' => '{"require": "phone"}', 'sort_weight' => 30, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 2, 'badge_key' => 'email_verified', 'name' => '邮箱已认证', 'desc' => '账号已完成邮箱验证，支持密码找回与平台通知', 'category' => 'auth', 'icon' => 'mail', 'color' => '#5aa9e6', 'rule_type' => 'realtime', 'threshold' => '{"require": "email"}', 'sort_weight' => 25, 'hideable' => 1, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 3, 'badge_key' => 'realname_verified', 'name' => '实名认证', 'desc' => '账号已通过实名核验，代表真实身份', 'category' => 'auth', 'icon' => 'realname', 'color' => '#2f6fd6', 'rule_type' => 'realtime', 'threshold' => '{"require": "realname"}', 'sort_weight' => 60, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 4, 'badge_key' => 'profile_complete', 'name' => '资料完整达人', 'desc' => '完善个人基础资料，方便其他圈友认识你', 'category' => 'auth', 'icon' => 'user-check', 'color' => '#7ec8f2', 'rule_type' => 'realtime', 'threshold' => '{"require": "profile"}', 'sort_weight' => 10, 'hideable' => 1, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 5, 'badge_key' => 'vip_monthly', 'name' => 'VIP会员', 'desc' => '付费基础会员，解锁平台基础会员特权', 'category' => 'vip', 'icon' => 'vip', 'color' => '#8e5cf7', 'rule_type' => 'realtime', 'threshold' => '{"max_level": 2, "min_level": 1}', 'sort_weight' => 80, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 6, 'badge_key' => 'vip_yearly', 'name' => '年度VIP会员', 'desc' => '一次性购买整年会员，专属年度标识', 'category' => 'vip', 'icon' => 'crown', 'color' => '#6c3fd1', 'rule_type' => 'realtime', 'threshold' => '{"min_level": 3}', 'sort_weight' => 85, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 7, 'badge_key' => 'newcomer', 'name' => '新人启航', 'desc' => '平台新用户标识，欢迎加入圈子社区', 'category' => 'activity', 'icon' => 'flag', 'color' => '#34a853', 'rule_type' => 'timed', 'threshold' => '{"days": 7}', 'sort_weight' => 5, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 8, 'badge_key' => 'signin_7', 'name' => '连续打卡7天', 'desc' => '连续7天每日登录签到，保持社区活跃', 'category' => 'activity', 'icon' => 'calendar', 'color' => '#43b75d', 'rule_type' => 'count', 'threshold' => '{"streak": 7}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 9, 'badge_key' => 'signin_30', 'name' => '连续打卡30天', 'desc' => '坚持30天每日签到，社区常驻活跃用户', 'category' => 'activity', 'icon' => 'calendar', 'color' => '#2e9e4f', 'rule_type' => 'count', 'threshold' => '{"streak": 30}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 10, 'badge_key' => 'signin_100', 'name' => '连续打卡100天', 'desc' => '百天不间断签到，社区重度常驻用户', 'category' => 'activity', 'icon' => 'calendar', 'color' => '#1e7d3c', 'rule_type' => 'count', 'threshold' => '{"streak": 100}', 'sort_weight' => 40, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 11, 'badge_key' => 'user_1y', 'name' => '一年老用户', 'desc' => '注册满1周年，陪伴社区成长的老圈友', 'category' => 'activity', 'icon' => 'clock', 'color' => '#2e7d32', 'rule_type' => 'count', 'threshold' => '{"days": 365}', 'sort_weight' => 35, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 12, 'badge_key' => 'user_3y', 'name' => '三年老用户', 'desc' => '注册满3周年，社区资深元老用户', 'category' => 'activity', 'icon' => 'clock', 'color' => '#1b5e20', 'rule_type' => 'count', 'threshold' => '{"days": 1095}', 'sort_weight' => 45, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 13, 'badge_key' => 'writer_lv1', 'name' => '多产写手 Lv1', 'desc' => '乐于发帖分享，初级内容创作者（有效帖≥20篇）', 'category' => 'creation', 'icon' => 'pen', 'color' => '#f5a623', 'rule_type' => 'count', 'threshold' => '{"min_posts": 20}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 14, 'badge_key' => 'writer_lv2', 'name' => '多产写手 Lv2', 'desc' => '高频产出帖子，社区内容贡献者（有效帖≥100篇）', 'category' => 'creation', 'icon' => 'pen', 'color' => '#f28c28', 'rule_type' => 'count', 'threshold' => '{"min_posts": 100}', 'sort_weight' => 25, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 15, 'badge_key' => 'writer_lv3', 'name' => '多产写手 Lv3', 'desc' => '高产创作者，持续输出内容（有效帖≥500篇）', 'category' => 'creation', 'icon' => 'pen', 'color' => '#e8720c', 'rule_type' => 'count', 'threshold' => '{"min_posts": 500}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 16, 'badge_key' => 'image_master', 'name' => '图文达人', 'desc' => '擅长图文发帖，图片搭配文字分享内容（图文帖≥30篇）', 'category' => 'creation', 'icon' => 'image', 'color' => '#ff9f43', 'rule_type' => 'count', 'threshold' => '{"min_image_posts": 30}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 17, 'badge_key' => 'video_creator', 'name' => '视频创作者', 'desc' => '以视频形式分享内容（视频帖≥10篇）', 'category' => 'creation', 'icon' => 'video', 'color' => '#ff8c42', 'rule_type' => 'count', 'threshold' => '{"min_video_posts": 10}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 18, 'badge_key' => 'featured_contributor', 'name' => '精华贡献者', 'desc' => '帖子被设为精华帖，内容获得圈子认可（≥3篇）', 'category' => 'creation', 'icon' => 'pin', 'color' => '#e8a020', 'rule_type' => 'count', 'threshold' => '{"min_featured": 3}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 19, 'badge_key' => 'viral_author', 'name' => '爆款作者', 'desc' => '产出过高浏览量热门帖子（单帖浏览≥5000）', 'category' => 'creation', 'icon' => 'fire', 'color' => '#ff7a1a', 'rule_type' => 'count', 'threshold' => '{"min_views": 5000}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 20, 'badge_key' => 'quality_creator', 'name' => '优质创作者', 'desc' => '社区高阶创作者，内容稳定高质量（精华≥5且有效帖≥100）', 'category' => 'creation', 'icon' => 'star', 'color' => '#ffb724', 'rule_type' => 'count', 'threshold' => '{"min_posts": 100, "min_featured": 5}', 'sort_weight' => 50, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 21, 'badge_key' => 'first_comment', 'name' => '初言者', 'desc' => '开始在评论区发言，开启圈子讨论交流（有效评论≥10条）', 'category' => 'comment', 'icon' => 'message', 'color' => '#f7d154', 'rule_type' => 'count', 'threshold' => '{"min_comments": 10}', 'sort_weight' => 10, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 22, 'badge_key' => 'comment_regular', 'name' => '评论常客', 'desc' => '经常参与帖子讨论，活跃在评论区（有效评论≥100条）', 'category' => 'comment', 'icon' => 'comment', 'color' => '#f5c211', 'rule_type' => 'count', 'threshold' => '{"min_comments": 100}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 23, 'badge_key' => 'comment_master', 'name' => '评论达人', 'desc' => '重度评论参与者，热衷于圈友讨论（有效评论≥1000条）', 'category' => 'comment', 'icon' => 'comment', 'color' => '#e0a800', 'rule_type' => 'count', 'threshold' => '{"min_comments": 1000}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 24, 'badge_key' => 'reply_expert', 'name' => '回复能手', 'desc' => '喜欢楼中楼回复他人，参与多层对话（回复≥50条）', 'category' => 'comment', 'icon' => 'reply', 'color' => '#f2c94c', 'rule_type' => 'count', 'threshold' => '{"min_replies": 50}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 25, 'badge_key' => 'answer_helper', 'name' => '热心答主', 'desc' => '常在评论区回答提问，帮助圈友解决疑问（被采纳≥5次）', 'category' => 'comment', 'icon' => 'check-circle', 'color' => '#ffd166', 'rule_type' => 'count', 'threshold' => '{"min_accepts": 5}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 26, 'badge_key' => 'heartfelt_comment', 'name' => '走心评论', 'desc' => '多次发布长篇深度评论，拒绝简短灌水（长评论≥20条）', 'category' => 'comment', 'icon' => 'heart', 'color' => '#ffcf6b', 'rule_type' => 'count', 'threshold' => '{"min_length": 80, "min_long_comments": 20}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 27, 'badge_key' => 'sofa_hunter', 'name' => '沙发达人', 'desc' => '手速快，多次抢到帖子首评（沙发）（≥10次）', 'category' => 'comment', 'icon' => 'sofa', 'color' => '#ffe066', 'rule_type' => 'count', 'threshold' => '{"min_sofa": 10}', 'sort_weight' => 25, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 28, 'badge_key' => 'hot_comment', 'name' => '热评常客', 'desc' => '评论多次进入帖子热评列表，产出热门评论（高赞评论≥15条）', 'category' => 'comment', 'icon' => 'fire', 'color' => '#f4b400', 'rule_type' => 'count', 'threshold' => '{"min_hot_comments": 15, "min_comment_likes": 10}', 'sort_weight' => 30, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 29, 'badge_key' => 'like_giver', 'name' => '暖心点赞手', 'desc' => '乐于给他人帖子、评论点赞，为圈友内容加油（≥500次）', 'category' => 'social', 'icon' => 'heart', 'color' => '#ff8c42', 'rule_type' => 'count', 'threshold' => '{"min_likes_given": 500}', 'sort_weight' => 15, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 30, 'badge_key' => 'favorite_lover', 'name' => '收藏爱好者', 'desc' => '喜欢收藏优质帖子，方便后续回看（≥50篇）', 'category' => 'social', 'icon' => 'bookmark', 'color' => '#ff9f5a', 'rule_type' => 'count', 'threshold' => '{"min_favorites": 50}', 'sort_weight' => 15, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 31, 'badge_key' => 'social_butterfly', 'name' => '社交达人', 'desc' => '在平台结识大量圈友，社交关系丰富（关注≥200人）', 'category' => 'social', 'icon' => 'users', 'color' => '#ffa94d', 'rule_type' => 'count', 'threshold' => '{"min_following": 200}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 32, 'badge_key' => 'circle_owner', 'name' => '圈主', 'desc' => '圈子创建人，拥有圈子最高管理权限', 'category' => 'circle', 'icon' => 'home', 'color' => '#e64340', 'rule_type' => 'realtime', 'threshold' => '{"require": "circle_owner"}', 'sort_weight' => 100, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 33, 'badge_key' => 'circle_admin', 'name' => '圈子管理员', 'desc' => '圈主任命的管理员，负责管理圈子内容与成员', 'category' => 'circle', 'icon' => 'wrench', 'color' => '#c0392b', 'rule_type' => 'realtime', 'threshold' => '{"require": "circle_admin"}', 'sort_weight' => 90, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 34, 'badge_key' => 'platform_admin', 'name' => '平台官方管理员', 'desc' => '平台超级管理员，拥有全站最高管理权限', 'category' => 'circle', 'icon' => 'shield', 'color' => '#8e1f1a', 'rule_type' => 'realtime', 'threshold' => '{"require": "platform_admin"}', 'sort_weight' => 110, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 35, 'badge_key' => 'activity_participant', 'name' => '活动参与者', 'desc' => '参与平台官方主题活动（报名≥1个）', 'category' => 'event', 'icon' => 'gift', 'color' => '#ff6b9d', 'rule_type' => 'count', 'threshold' => '{"min_activities": 1}', 'sort_weight' => 25, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 36, 'badge_key' => 'topic_contributor', 'name' => '话题贡献者', 'desc' => '积极参与官方话题，在话题下产出有效内容（≥5篇）', 'category' => 'event', 'icon' => 'hash', 'color' => '#a29bfe', 'rule_type' => 'count', 'threshold' => '{"min_topic_posts": 5}', 'sort_weight' => 20, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 37, 'badge_key' => 'activity_winner', 'name' => '活动优胜者', 'desc' => '在平台官方活动取得优秀名次，活动奖励徽章', 'category' => 'event', 'icon' => 'trophy', 'color' => '#fd79a8', 'rule_type' => 'manual', 'threshold' => NULL, 'sort_weight' => 60, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 38, 'badge_key' => 'annual_star', 'name' => '年度优秀用户', 'desc' => '平台年度评选，综合贡献、内容质量、文明互动的荣誉用户', 'category' => 'event', 'icon' => 'award', 'color' => '#b2bec3', 'rule_type' => 'manual', 'threshold' => NULL, 'sort_weight' => 70, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 39, 'badge_key' => 'original_author', 'name' => '原创作者', 'desc' => '坚持原创内容创作，标注原创分享独到见解（原创帖≥10篇）', 'category' => 'creation', 'icon' => 'pen', 'color' => '#f5a623', 'rule_type' => 'count', 'threshold' => '{"min_original": 10}', 'sort_weight' => 22, 'hideable' => 1, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 40, 'badge_key' => 'god_rising', 'name' => '新晋神评选手', 'desc' => '评论频获圈友公认的神评，崭露头角（被标神评≥3次）', 'category' => 'comment', 'icon' => 'award', 'color' => '#ffce54', 'rule_type' => 'count', 'threshold' => '{"min_god_comments": 3}', 'sort_weight' => 28, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 41, 'badge_key' => 'god_master', 'name' => '封神评论官', 'desc' => '高产神评制造机，评论区公认的封神存在（被标神评≥20次）', 'category' => 'comment', 'icon' => 'trophy', 'color' => '#ffb300', 'rule_type' => 'count', 'threshold' => '{"min_god_comments": 20}', 'sort_weight' => 40, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 42, 'badge_key' => 'vip_trial', 'name' => '体验VIP', 'desc' => '平台体验会员身份（体验档未开放购买，由后台人工授予）', 'category' => 'vip', 'icon' => 'vip', 'color' => '#b18cff', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 78, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 43, 'badge_key' => 'vip_crown', 'name' => '至尊皇冠会员', 'desc' => '平台最高等级会员身份（至尊档未开放购买，由后台人工授予）', 'category' => 'vip', 'icon' => 'crown', 'color' => '#f5c518', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 88, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 44, 'badge_key' => 'platform_reviewer', 'name' => '全站审核员', 'desc' => '平台内容审核人员，负责全站内容审核', 'category' => 'role', 'icon' => 'eye', 'color' => '#c0392b', 'rule_type' => 'realtime', 'threshold' => '{}', 'sort_weight' => 105, 'hideable' => 0, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 45, 'badge_key' => 'security_guard', 'name' => '账号安全卫士', 'desc' => '开启登录二次保护，账号安全等级提升', 'category' => 'auth', 'icon' => 'shield', 'color' => '#2f7de1', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 40, 'hideable' => 1, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 46, 'badge_key' => 'donor', 'name' => '平台捐助者', 'desc' => '向平台一次性捐赠，支持社区发展的稀有永久纪念徽章', 'category' => 'vip', 'icon' => 'heart', 'color' => '#b87333', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 55, 'hideable' => 1, 'display' => 1, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 47, 'badge_key' => 'resident', 'name' => '常驻用户', 'desc' => '累计有效在线时长≥100小时，长期驻留圈子', 'category' => 'activity', 'icon' => 'clock', 'color' => '#6b8e23', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 42, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 48, 'badge_key' => 'quality_commenter', 'name' => '优质评论官', 'desc' => '多条评论被楼主或圈主标记精选，内容获得认可', 'category' => 'comment', 'icon' => 'check-circle', 'color' => '#f0b400', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 38, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 49, 'badge_key' => 'insight', 'name' => '真知灼见', 'desc' => '评论内容有价值，累计被其他用户收藏≥20次', 'category' => 'comment', 'icon' => 'star', 'color' => '#ffce54', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 36, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 50, 'badge_key' => 'rational_observer', 'name' => '理性观察员', 'desc' => '理性参与讨论，长期无争吵举报，文明发言', 'category' => 'comment', 'icon' => 'search', 'color' => '#ffe066', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 26, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 51, 'badge_key' => 'warm_comforter', 'name' => '暖心安慰者', 'desc' => '评论温暖人心，多次收到其他用户标记感谢', 'category' => 'comment', 'icon' => 'heart', 'color' => '#ffd98a', 'rule_type' => 'manual', 'threshold' => '{}', 'sort_weight' => 24, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 52, 'badge_key' => 'user_2y', 'name' => '二年老用户', 'desc' => '注册满2周年，社区资深老圈友', 'category' => 'activity', 'icon' => 'clock', 'color' => '#388e3c', 'rule_type' => 'count', 'threshold' => '{"days": 730}', 'sort_weight' => 40, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 53, 'badge_key' => 'user_4y', 'name' => '四年老用户', 'desc' => '注册满4周年，与社区长期同行的元老用户', 'category' => 'activity', 'icon' => 'clock', 'color' => '#276749', 'rule_type' => 'count', 'threshold' => '{"days": 1460}', 'sort_weight' => 48, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 54, 'badge_key' => 'user_5y', 'name' => '五年老用户', 'desc' => '注册满5周年，社区五年功勋用户', 'category' => 'activity', 'icon' => 'clock', 'color' => '#1b5e20', 'rule_type' => 'count', 'threshold' => '{"days": 1825}', 'sort_weight' => 52, 'hideable' => 1, 'display' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
        ],
        'exp_rules' => [
            ['id' => 1, 'event' => 'signin', 'name' => '每日签到', 'exp' => 10, 'daily_limit' => 1, 'total_limit' => 0, 'status' => 1, 'sort' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 2, 'event' => 'post', 'name' => '发布内容', 'exp' => 5, 'daily_limit' => 10, 'total_limit' => 0, 'status' => 1, 'sort' => 2, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 3, 'event' => 'comment', 'name' => '发表评论', 'exp' => 2, 'daily_limit' => 20, 'total_limit' => 0, 'status' => 1, 'sort' => 3, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 4, 'event' => 'like_received', 'name' => '获得点赞', 'exp' => 1, 'daily_limit' => 50, 'total_limit' => 0, 'status' => 1, 'sort' => 4, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 5, 'event' => 'join_circle', 'name' => '加入圈子/关注', 'exp' => 3, 'daily_limit' => 5, 'total_limit' => 0, 'status' => 1, 'sort' => 5, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 6, 'event' => 'featured', 'name' => '内容被设精华', 'exp' => 50, 'daily_limit' => 0, 'total_limit' => 0, 'status' => 1, 'sort' => 6, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 7, 'event' => 'adopt', 'name' => '回答被采纳', 'exp' => 20, 'daily_limit' => 0, 'total_limit' => 0, 'status' => 1, 'sort' => 7, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 8, 'event' => 'content_purchase', 'name' => '购买付费内容', 'exp' => 0, 'daily_limit' => 0, 'total_limit' => 0, 'status' => 1, 'sort' => 8, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
        ],
        'user_levels' => [
            ['id' => 1, 'level' => 1, 'name' => '见习', 'exp_required' => 0, 'points_required' => 0, 'balance_required' => '0.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":0,"unlock_circle":0,"discount_percent":0}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 1, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 2, 'level' => 2, 'name' => '进阶', 'exp_required' => 100, 'points_required' => 0, 'balance_required' => '0.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":0,"unlock_circle":0,"discount_percent":0}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 1, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 3, 'level' => 3, 'name' => '骨干', 'exp_required' => 300, 'points_required' => 500, 'balance_required' => '0.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":0,"unlock_circle":1,"discount_percent":0}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 1, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 4, 'level' => 4, 'name' => '精英', 'exp_required' => 600, 'points_required' => 1000, 'balance_required' => '100.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":0,"unlock_circle":1,"discount_percent":5}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 2, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 5, 'level' => 5, 'name' => '领袖', 'exp_required' => 1200, 'points_required' => 2500, 'balance_required' => '300.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":1,"unlock_circle":1,"discount_percent":10}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 2, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
            ['id' => 6, 'level' => 6, 'name' => '元老', 'exp_required' => 2500, 'points_required' => 5000, 'balance_required' => '800.00', 'reward_badge_id' => 0, 'perks_json' => '{"demote_badge_policy":2,"unlock_circle":1,"discount_percent":15}', 'protect_days' => 30, 'degrade_buffer_days' => 7, 'no_degrade_below' => 3, 'level_locked' => 0, 'is_default' => 1, 'public_balance' => 0, 'status' => 1, 'created_at' => '__NOW__', 'updated_at' => '__NOW__'],
        ],
        'wheel_prizes' => [
            ['id' => 1, 'name' => '谢谢参与', 'prize_type' => 'thanks', 'value' => 0, 'probability' => '30.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 0],
            ['id' => 2, 'name' => '10 积分', 'prize_type' => 'points', 'value' => 10, 'probability' => '30.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 1],
            ['id' => 3, 'name' => '50 积分', 'prize_type' => 'points', 'value' => 50, 'probability' => '15.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 2],
            ['id' => 4, 'name' => '100 积分', 'prize_type' => 'points', 'value' => 100, 'probability' => '10.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 3],
            ['id' => 5, 'name' => '1 元余额', 'prize_type' => 'balance', 'value' => 100, 'probability' => '8.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 4],
            ['id' => 6, 'name' => '5 元余额', 'prize_type' => 'balance', 'value' => 500, 'probability' => '5.000', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 5],
            ['id' => 7, 'name' => '会员 7 天', 'prize_type' => 'vip', 'value' => 7, 'probability' => '1.500', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 6],
            ['id' => 8, 'name' => '会员 30 天', 'prize_type' => 'vip', 'value' => 30, 'probability' => '0.500', 'total' => 0, 'used' => 0, 'status' => 1, 'sort' => 7],
        ],
        'users' => [
            ['id' => 2, 'username' => 'ai_assistant', 'password' => '__RANDOM_BCRYPT__', 'email' => 'ai_assistant@hublog.local', 'email_verified' => 0, 'oauth_provider' => NULL, 'oauth_id' => NULL, 'nickname' => 'AI评论家', 'avatar' => '/templates/moments/assets/images/default-avatar.svg', 'avatar_frame' => 'none', 'cover' => '', 'bio' => '我是{site_name}内置的 AI 评论家，会自动对动态发表评论～', 'realname_verified' => 0, 'realname_verified_at' => NULL, 'role' => 'user', 'vip_level' => 0, 'vip_expire_at' => NULL, 'balance' => '0.00', 'points' => 0, 'exp' => 0, 'level' => 1, 'level_at' => NULL, 'below_since' => NULL, 'level_locked' => 0, 'status' => 1, 'account_state' => 0, 'muted_until' => NULL, 'deleted_at' => NULL, 'token_version' => 1, 'last_login' => NULL, 'created_at' => '__NOW__', 'updated_at' => '__NOW__', 'phone' => NULL, 'phone_verified_at' => NULL, 'gender' => 0, 'birthday' => NULL, 'region' => NULL, 'user_tags' => NULL, 'privacy_home' => 'public', 'allow_search' => 1, 'allow_mention' => 1, 'allow_stranger_msg' => 1, 'hide_online' => 0, 'last_active_at' => NULL, 'font_scale' => 'normal', 'msg_sound' => 1, 'frozen' => '0.00', 'personalized_recommend' => 1],
            ['id' => 3, 'username' => 'system_notice', 'password' => '__RANDOM_BCRYPT__', 'email' => NULL, 'email_verified' => 0, 'oauth_provider' => NULL, 'oauth_id' => NULL, 'nickname' => '系统通知', 'avatar' => '/templates/moments/assets/images/default-avatar.svg', 'avatar_frame' => 'none', 'cover' => '', 'bio' => '系统通知', 'realname_verified' => 0, 'realname_verified_at' => NULL, 'role' => 'user', 'vip_level' => 0, 'vip_expire_at' => NULL, 'balance' => '0.00', 'points' => 0, 'exp' => 0, 'level' => 1, 'level_at' => NULL, 'below_since' => NULL, 'level_locked' => 0, 'status' => 1, 'account_state' => 0, 'muted_until' => NULL, 'deleted_at' => NULL, 'token_version' => 1, 'last_login' => NULL, 'created_at' => '__NOW__', 'updated_at' => '__NOW__', 'phone' => NULL, 'phone_verified_at' => NULL, 'gender' => 0, 'birthday' => NULL, 'region' => NULL, 'user_tags' => NULL, 'privacy_home' => 'public', 'allow_search' => 1, 'allow_mention' => 1, 'allow_stranger_msg' => 1, 'hide_online' => 0, 'last_active_at' => NULL, 'font_scale' => 'normal', 'msg_sound' => 1, 'frozen' => '0.00', 'personalized_recommend' => 1],
        ],
    ];

    /**
     * 写入全部种子。所有写入幂等：表非空时跳过，避免重装/重放污染。
     * 调用方需保证处于终态 DDL 已建好的库（runFreshInstall 的 ① 步之后）。
     */
    public static function apply(): void
    {
        $pdo = Database::getInstance();
        $now = date('Y-m-d H:i:s');

        foreach (self::SEEDS as $table => $rows) {
            if ($rows === []) {
                continue;
            }
            // 已有数据则跳过（幂等）；settings 特殊：按 key 逐条补，保证后续新增的默认值能补进老库
            if ($table === 'settings') {
                self::applySettings($pdo, $rows, $now);
                continue;
            }
            if ((int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() > 0) {
                continue;
            }
            self::insertRows($pdo, $table, $rows, $now);
        }

        // 插件状态种子：5 个默认启用的内置插件，installed_at 用当前时间
        self::applyPluginStates($pdo, $now);

        // schema_versions 版本号由 Migration::saveVersion() 统一写入，这里不重复
    }

    /** settings 按 key 逐条补（幂等），不覆盖用户改过的值 */
    private static function applySettings(\PDO $pdo, array $rows, string $now): void
    {
        $stmt = $pdo->prepare('SELECT id FROM settings WHERE `key` = ? LIMIT 1');
        $ins = $pdo->prepare('INSERT INTO settings (`key`, `value`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?)');
        foreach ($rows as $row) {
            $stmt->execute([$row['key']]);
            if ($stmt->fetchColumn() === false) {
                $ins->execute([$row['key'], $row['value'], $now, $now]);
            }
        }
    }

    /** 通用批量插入；__NOW__ 占位符替换为传入时间 */
    private static function insertRows(\PDO $pdo, string $table, array $rows, string $now): void
    {
        foreach ($rows as $row) {
            $cols = array_keys($row);
            $quotedCols = '`' . implode('`, `', $cols) . '`';
            $marks = implode(',', array_fill(0, count($cols), '?'));
            $stmt = $pdo->prepare("INSERT INTO `{$table}` ({$quotedCols}) VALUES ({$marks})");
            $vals = [];
            foreach ($row as $v) {
                if ($v === '__NOW__') {
                    $vals[] = $now;
                } elseif ($v === '__RANDOM_BCRYPT__') {
                    // 机器人账号无人登录，最低 cost 保留合法 bcrypt 格式即可
                    $vals[] = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT, ['cost' => 4]);
                } else {
                    $vals[] = $v;
                }
            }
            $stmt->execute($vals);
        }
    }

    /** 内置插件状态：默认启用，幂等 */
    private static function applyPluginStates(\PDO $pdo, string $now): void
    {
        $plugins = ['AiComment', 'ContentAudit', 'SmartRecommend', 'SmartSearch', 'SmartSummary'];
        $stmt = $pdo->prepare('SELECT plugin_name FROM plugin_states WHERE plugin_name = ? LIMIT 1');
        $ins = $pdo->prepare(
            'INSERT INTO plugin_states (`plugin_name`, `enabled`, `install_status`, `installed_version`, `last_error`, `installed_at`, `updated_at`) '
            . 'VALUES (?, 1, "installed", "1.0.0", "", ?, ?)'
        );
        foreach ($plugins as $name) {
            $stmt->execute([$name]);
            if ($stmt->fetchColumn() === false) {
                $ins->execute([$name, $now, $now]);
            }
        }
    }
}
