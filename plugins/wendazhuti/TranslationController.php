<?php
/**
 * 英文版内容翻译接口（供客户端动态渲染内容调用）
 */

declare(strict_types=1);

namespace Hublog\Plugin\wendazhuti;

use Hublog\Core\Request;
use Hublog\Core\Response;

final class TranslationController
{
    public static function translate(Request $request): Response
    {
        $data = $request->all();
        $texts = $data['texts'] ?? [];
        if (!is_array($texts)) {
            return Response::success(['translations' => []]);
        }
        // 防止滥用：单次最多 30 条，每条最多 2000 字
        $clean = [];
        foreach (array_slice($texts, 0, 30) as $key => $text) {
            if (!is_string($text)) continue;
            $clean[$key] = mb_substr($text, 0, 2000, 'UTF-8');
        }
        if ($clean === []) {
            return Response::success(['translations' => []]);
        }
        return Response::success([
            'translations' => TranslationService::translate($clean, 'en')
        ]);
    }
}
