<?php
/**
 * 导航搜索轻量词典（2026-12-07 搜索专项 A3）
 *
 * 纯 PHP 数组，零依赖。覆盖导航库实际会搜到的中文词汇拼音 + AI 工具常见同义词。
 * 不追求通用汉语拼音完整性——只为让 "huihua / tuxiang / 画图" 能命中"图像生成"类目。
 */

declare(strict_types=1);

// 词 → 全拼（小写，无分隔）；用于中文词/分类名的拼音检索
return [
    'pinyin' => [
        '对话助手' => 'duihua zhushou duihuazhushou',
        '图像生成' => 'tuxiangshengcheng tuxiang shengcheng huihua huitu',
        '视频生成' => 'shipinshengcheng shipin shengcheng',
        '搜索与研究' => 'sousuoyuyanjiu sousuo yanjiu',
        '效率与办公' => 'xiaolvyubangong xiaolv bangong',
        '模型与平台' => 'moxingyupingtai moxing pingtai',
        '音频与语音' => 'yinpin yuyin yinpingyuyin',
        '资讯与研究' => 'zixun yanjiu',
        '编程' => 'biancheng daima kaifa',
        '写作' => 'xiezuo',
        '绘画' => 'huihua huitu tuxiang',
        '剪辑' => 'jianji shipin',
        '翻译' => 'fanyi',
        '助手' => 'zhushou',
        '工具' => 'gongju',
        '免费' => 'mianfei',
        '智能' => 'zhineng',
        '生成' => 'shengcheng',
    ],
    // 同义词/别名：键是规范词，值是等价词数组；搜索时任一词命中即视为命中规范词
    'synonyms' => [
        'chatgpt' => ['gpt', 'openai', 'chat gpt'],
        'claude' => ['anthropic'],
        'midjourney' => ['mj', '绘画', '文生图'],
        'cursor' => ['代码助手', 'ai编程'],
        'github copilot' => ['copilot', '代码助手'],
        '图像生成' => ['绘画', '文生图', '画图', 'ai绘画', '生图'],
        '视频生成' => ['剪辑', '短视频', '文生视频'],
        '对话助手' => ['聊天', 'chat', '问答'],
        '翻译' => ['translate', '译'],
        '写作' => ['文案', 'content'],
    ],
];
