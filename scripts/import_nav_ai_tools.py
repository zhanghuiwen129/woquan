#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
导航站 AI 工具数据导入脚本
通过管理 API 写入，走后端字段校验，不直接操作数据库。
用法：python scripts/import_nav_ai_tools.py
"""
import json
import urllib.request
import urllib.error
import http.cookiejar
import time

BASE = "http://127.0.0.1/api/index.php"
ADMIN = {"username": "admin", "password": "admin123"}
VERIFIED = "2026-12-06"

# 分类：(名称, 描述, icon, sort_order)
CATEGORIES = [
    ("对话助手", "通用大模型对话与写作", "chat", 10),
    ("AI 编程", "代码补全、Agent 与 IDE", "code", 20),
    ("图像生成", "文生图与视觉创作", "image", 30),
    ("视频生成", "文生视频与数字人", "video", 40),
    ("搜索与研究", "带引用的 AI 搜索与文献", "search", 50),
    ("效率与办公", "文档、写作与自动化", "tool", 60),
]

# 站点：(分类名, 名称, url, 描述, 价格, 免费额度, 适合谁, 何时别用, sort_order)
SITES = [
    # ── 对话助手 ──
    ("对话助手", "ChatGPT", "https://chatgpt.com",
     "OpenAI 通用对话助手，支持推理、图像生成、语音与数据分析，生态最全。",
     "免费 / Go $8 / Plus $20 / Pro $100 起（月付）", "免费版有额度限制",
     "需要覆盖多种任务类型的通用用户", "只做单一写作任务，轻量工具更划算", 10),
    ("对话助手", "Claude", "https://claude.ai",
     "Anthropic 出品的对话模型，长文写作、深度分析与代码能力突出。",
     "免费 / Pro $20（年付$17）/ Max $100 / Ultra $200", "免费版有限额",
     "长文档分析、专业写作与开发者", "需要海量图片生成，能力不在此", 20),
    ("对话助手", "Gemini", "https://gemini.google.com",
     "Google 多模态助手，深度整合 Gmail、Docs 与 Google 云盘。",
     "免费 / Google AI Plus $4.99 / Pro $19.99 / Ultra $99.99", "免费版含 15GB 存储",
     "已深度使用 Google 生态的用户", "不用 Google 服务，优势发挥不出来", 30),
    ("对话助手", "Grok", "https://grok.com",
     "xAI 对话助手，与 X 平台整合，擅长实时热点与轻松幽默的对话风格。",
     "随 X 订阅：Plus $8 / Premium $30 / Ultra $200", "免费版有限额",
     "关注实时资讯与 X 平台用户", "严肃商务文档场景", 40),
    ("对话助手", "DeepSeek", "https://chat.deepseek.com",
     "国产开源大模型对话产品，推理能力强，API 价格低。",
     "网页免费 / API 按量计费", "网页端免费使用",
     "预算敏感、需要推理能力的用户", "需要稳定 SLA 的企业生产环境", 50),
    ("对话助手", "豆包", "https://www.doubao.com",
     "字节跳动旗下 AI 助手，中文体验好，支持语音、图片与多模态交互。",
     "核心功能免费", "永久免费",
     "国内日常使用、中文场景用户", "专业级复杂推理任务", 60),
    ("对话助手", "通义千问", "https://tongyi.aliyun.com",
     "阿里旗下大模型助手，中文理解强，支持文档阅读与多轮对话。",
     "免费 / API 按量计费", "网页端免费使用",
     "国内办公与中文内容创作", "海外模型生态需求", 70),
    ("对话助手", "Kimi", "https://kimi.moonshot.cn",
     "月之暗面出品，主打超长上下文，适合阅读长文档与资料整理。",
     "免费 / 会员制（以官网为准）", "免费额度可用",
     "需要读长文、整理资料的用户", "追求最新多模态能力", 80),
    ("对话助手", "智谱清言", "https://chatglm.cn",
     "智谱 AI 对话助手，中文能力强，支持文件解析与多模态。",
     "免费 / API 按量计费", "免费额度可用",
     "中文办公与学术研究", "纯英文深度写作", 90),

    # ── AI 编程 ──
    ("AI 编程", "Cursor", "https://cursor.com",
     "基于 VS Code 的 AI 编辑器，多行补全、跨文件 Agent 与代码库索引体验一流。",
     "Free / Plus $8（仅Grok）/ Premium $30 / Super $100 / Ultra $200", "免费版有限额",
     "每天写代码的专业开发者", "只偶尔改几行代码", 10),
    ("AI 编程", "Claude Code", "https://claude.com/product/claude-code",
     "终端里的 AI 编程 Agent，擅长跨文件规划与执行、运行测试并自主迭代。",
     "随 Claude Pro $20 / Max $100 / Ultra $200", "不含在免费版",
     "需要代理完成大型任务的开发者", "只想做简单补全", 20),
    ("AI 编程", "GitHub Copilot", "https://github.com/features/copilot",
     "GitHub 官方编程助手，覆盖 VS Code、JetBrains 等主流 IDE 与 CLI。",
     "Free / Pro $10 / Pro+ $39 / Max $100", "每月 2000 次免费补全",
     "GitHub 重度用户与团队", "完全离线开发场景", 30),
    ("AI 编程", "OpenAI Codex", "https://chatgpt.com/codex",
     "OpenAI 编程 Agent，已内含在 ChatGPT 各档位中，支持云端任务。",
     "随 ChatGPT Free / Go $8 / Plus $20 / Pro $100 起", "免费版含少量额度",
     "已订阅 ChatGPT 的开发者", "需要完全独立编程工具", 40),
    ("AI 编程", "Windsurf", "https://windsurf.com",
     "Agent 优先的 AI IDE，Tab 补全无限量，支持流式协作编辑。",
     "Free / Pro $20 / Max $200 / Teams $80 起", "免费版有轻量 Agent 额度",
     "偏好 IDE 内流畅协作的开发者", "需要最强单模型能力", 50),
    ("AI 编程", "Bolt.new", "https://bolt.new",
     "浏览器里的全栈 AI 开发环境，自然语言生成并运行完整应用。",
     "Free / Pro $25 / Teams $30 每人每月", "每天 30 万 token",
     "快速做原型与demo的人", "大型生产级项目", 60),
    ("AI 编程", "Lovable", "https://lovable.dev",
     "对话式全栈应用生成工具，适合非程序员快速做出可部署产品。",
     "Free / Pro $25 / Business $50", "免费版无需信用卡",
     "不会写代码但想做产品的人", "需要精细控制代码的工程师", 70),
    ("AI 编程", "Zed", "https://zed.dev",
     "Rust 编写的高性能编辑器，内置 AI 补全，可接入多种模型。",
     "免费 / 按模型用量计费", "编辑器免费",
     "追求极致性能的开发者", "不想配置模型密钥的新手", 80),
    ("AI 编程", "Cline", "https://cline.bot",
     "开源 VS Code 编程 Agent，可自由接入各家模型 API。",
     "开源免费 / 模型 API 自付", "完全免费",
     "想自主掌控模型与成本的开发者", "零配置开箱即用需求", 90),

    # ── 图像生成 ──
    ("图像生成", "Midjourney", "https://www.midjourney.com",
     "以画面质感与艺术风格见长的 AI 绘图工具，风格化能力突出。",
     "Basic $10 / Standard $30 / Pro $60 / Mega $120（月付）", "无免费版（部分活动体验）",
     "设计师、插画师与视觉创作者", "需要精准文字排版的商用海报", 10),
    ("图像生成", "Flux", "https://flux1.ai",
     "Black Forest Labs 图像模型，写实与细节表现优秀，支持开源部署。",
     "网页按量 / 开源模型免费自部署", "开源权重可免费使用",
     "追求写实质感与技术玩家", "零门槛开箱即用", 20),
    ("图像生成", "Ideogram", "https://ideogram.ai",
     "擅长图中文字渲染的 AI 绘图工具，适合海报与带字创意。",
     "Free / Plus $20 / Pro $60 / Team $30 每人", "免费版有额度",
     "需要图中文字准确的设计场景", "纯艺术风格插画", 30),
    ("图像生成", "Adobe Firefly", "https://firefly.adobe.com",
     "Adobe 生成式 AI 平台，深度集成 Photoshop，商用版权更清晰。",
     "Free / 随 Creative Cloud $59.99 起", "免费版有额度",
     "Adobe 用户与注重商用授权的设计师", "完全免费的创作需求", 40),
    ("图像生成", "即梦 AI", "https://jimeng.jianying.com",
     "字节旗下创作平台，文生图、图生视频一体，与剪映抖音生态打通。",
     "基础会员 69 元/月 / 进阶 199 元/月", "每日签到领免费积分",
     "国内短视频与自媒体创作者", "海外商业交付场景", 50),
    ("图像生成", "通义万相", "https://tongyi.aliyun.com/wanxiang",
     "阿里 AI 绘画工具，中文语义理解好，支持国风等多种风格。",
     "网页以官网为准 / API 按量计费", "网页端有免费额度",
     "中文语境创作与国风设计", "追求极致写实摄影感", 60),
    ("图像生成", "Stable Diffusion", "https://stability.ai",
     "开源图像生成模型，可本地部署、自由训练 LoRA，生态极其丰富。",
     "开源免费 / 在线版按量计费", "模型开源免费",
     "技术玩家与需要深度定制的团队", "没有显卡或不愿折腾的用户", 70),

    # ── 视频生成 ──
    ("视频生成", "可灵 AI", "https://klingai.com",
     "快手旗下视频生成工具，写实感突出，支持最长 5 分钟视频。",
     "黄金 66 元 / 铂金 268 元 / 钻石 666 元每月", "每日登录送 66 灵感值",
     "真人风格短剧与写实创作者", "需要电影级运镜的专业团队", 10),
    ("视频生成", "Runway", "https://runwayml.com",
     "海外专业 AI 视频工具，Gen-4.5 支持帧级创意控制与 VFX 能力。",
     "Standard $15 / Pro $35 / Max $95 每月", "有限免费额度",
     "专业创作者与特效制作", "国内稳定访问需求", 20),
    ("视频生成", "Sora", "https://sora.com",
     "OpenAI 视频生成模型，画面连贯性与叙事表现优秀。",
     "随 ChatGPT Plus $20 / Pro $100 起", "包含在订阅内（有额度）",
     "已订阅 ChatGPT 的视频创作者", "高频量产短视频", 30),
    ("视频生成", "海螺 AI", "https://hailuoai.com",
     "MiniMax 旗下视频工具，文案到视频全流程内置素材与配音。",
     "连续包月 49 元起，每月赠 5000 积分", "新模型期有每日免费积分",
     "知识口播与书单视频新手", "对画面精度要求高的场景", 40),
    ("视频生成", "HeyGen", "https://www.heygen.com",
     "AI 数字人视频平台，多语言口播与虚拟形象，适合批量出海内容。",
     "Creator $29 / Pro $49 每月", "免费版有导出限制",
     "做数字人口播与跨境营销", "需要实拍质感的视频", 50),
    ("视频生成", "Google Flow", "https://labs.google/flow",
     "Google 基于 Veo 模型的影视级创作工具，支持多镜头一致性。",
     "随 Google AI Pro $19.99 / Ultra $99.99", "积分随 Google AI 套餐赠送",
     "Google 生态用户与影视创作", "需要本地化中文支持", 60),

    # ── 搜索与研究 ──
    ("搜索与研究", "Perplexity", "https://www.perplexity.ai",
     "带引用来源的 AI 搜索引擎，答案可溯源，支持深度研究模式。",
     "Free / Pro $20（年付$17）/ Max $200", "每天少量免费 Pro 搜索",
     "需要查资料并要引用的研究者", "纯创意写作场景", 10),
    ("搜索与研究", "秘塔 AI 搜索", "https://metaso.cn",
     "国内 AI 搜索引擎，无广告、结构化输出，学术搜索能力强。",
     "免费 / 会员制（以官网为准）", "基础搜索免费",
     "中文资料检索与学术研究", "需要英文实时资讯", 20),
    ("搜索与研究", "Google Deep Research", "https://one.google.com/about/google-ai-plans",
     "Gemini 内置的深度研究能力，自动多轮检索并生成带引用的报告。",
     "含在 Google AI Pro $19.99 中", "免费版有少量额度",
     "需要系统性调研的用户", "简单事实查询", 30),
    ("搜索与研究", "Elicit", "https://elicit.com",
     "AI 文献综述工具，自动筛选论文、提取关键信息并做对比。",
     "免费 / Pro $10 每月（以官网为准）", "免费版有额度",
     "做文献综述的研究人员", "通用网页搜索", 40),

    # ── 效率与办公 ──
    ("效率与办公", "Notion AI", "https://www.notion.com/product/ai",
     "Notion 内置 AI，可在文档内直接写作、总结与问答。",
     "随 Notion 套餐，AI 附加 $8-10 每人每月", "免费版有少量 AI 额度",
     "Notion 重度用户与团队协作", "不用 Notion 的人", 10),
    ("效率与办公", "Grammarly", "https://www.grammarly.com",
     "英文写作辅助工具，语法检查、润色与语气调整。",
     "Free / Pro $30 / Business $65 每月", "免费版含基础语法检查",
     "英文写作与商务邮件场景", "中文写作", 20),
    ("效率与办公", "Gamma", "https://gamma.app",
     "AI 一键生成演示文稿与文档，排版美观，快速出稿。",
     "Free / Plus $10 / Pro $20 每月", "免费版有额度",
     "需要快速做 PPT 的人", "需要精细自定义排版", 30),
    ("效率与办公", "秘塔写作猫", "https://xiezuocat.com",
     "中文写作辅助，纠错、润色、改写与 AI 续写一体。",
     "免费 / 会员制（以官网为准）", "基础功能免费",
     "中文内容创作者", "英文专业润色", 40),
    ("效率与办公", "WPS AI", "https://www.wps.cn",
     "集成在 WPS 里的 AI，写文档、做表格、生成 PPT 零门槛。",
     "约 25 元/月（以官网为准）", "部分功能免费",
     "重度办公用户与 WPS 使用者", "追求专业设计级排版", 50),
    ("效率与办公", "Coze", "https://www.coze.cn",
     "字节旗下 AI Bot 搭建平台，零代码创建智能体并发布到多渠道。",
     "免费 / 按资源用量计费", "免费额度可用",
     "想快速搭建 AI 应用的人", "需要私有化部署的企业", 60),
    ("效率与办公", "Dify", "https://dify.ai",
     "开源 LLM 应用开发平台，支持 RAG、Agent 与工作流编排。",
     "开源免费 / 云服务按量计费", "开源版可自部署",
     "开发者与企业 AI 应用落地", "零技术背景的个人用户", 70),
]


class Session:
    def __init__(self):
        jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(jar))
        self.csrf = ""

    def call(self, path, method="GET", body=None, allow_error=False):
        data = json.dumps(body).encode("utf-8") if body is not None else None
        req = urllib.request.Request(
            BASE + path, data=data, method=method,
            headers={"Content-Type": "application/json",
                     "X-CSRF-Token": self.csrf})
        try:
            with self.opener.open(req, timeout=30) as r:
                result = json.loads(r.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            result = json.loads(e.read().decode("utf-8"))
        if result.get("code") != 200:
            if allow_error:
                return None
            raise RuntimeError(f"{method} {path} -> {result}")
        return result.get("data")

    def refresh_csrf(self):
        self.csrf = self.call("/csrf")["token"]

    def login(self):
        self.refresh_csrf()
        self.call("/auth/login", "POST", ADMIN)
        # 登录换发了会话身份，旧的 CSRF 绑定失效，必须重新取一次
        self.refresh_csrf()


def main():
    s = Session()
    s.login()
    print("管理员登录成功")

    # 建分类（已存在的复用，保证可断点续跑）
    name_to_id = {}
    existing = {c["name"]: c["id"] for c in s.call("/nav/admin/categories")}
    for name, desc, icon, order in CATEGORIES:
        if name in existing:
            name_to_id[name] = existing[name]
            print(f"  分类 [{existing[name]}] {name}（已存在，复用）")
            continue
        data = s.call("/nav/admin/category", "POST", {
            "name": name, "description": desc, "icon": icon,
            "sort_order": order, "status": 1})
        name_to_id[name] = data["id"]
        print(f"  分类 [{data['id']}] {name}")

    # 建站点（已存在的跳过）
    ok = 0
    for cat, name, url, desc, price, free, best, not_for, order in SITES:
        result = s.call("/nav/admin/site", "POST", {
            "name": name, "url": url, "category_id": name_to_id[cat],
            "description": desc, "price": price, "free_tier": free,
            "best_for": best, "not_for": not_for, "sort_order": order,
            "price_checked_at": VERIFIED, "last_verified_at": VERIFIED,
            "status": 1}, allow_error=True)
        if result is None:
            print(f"  站点 跳过 {name}（网址已存在）")
            continue
        ok += 1
        print(f"  站点 [{ok:02d}] {name}")
        time.sleep(0.05)

    print(f"\n完成：{len(CATEGORIES)} 个分类，{ok} 个站点，核实日期 {VERIFIED}")

    # 前台验证
    cats = s.call("/nav/categories")
    sites = s.call("/nav/sites?limit=100")
    print(f"前台验证：分类 {len(cats)} 个，站点 {sites['pagination']['total']} 条")


if __name__ == "__main__":
    main()
