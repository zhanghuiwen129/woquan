# woquan.top 导航站 SEO 优化升级全案

> 产出：全栈智造专家团（全栈研发师 + 增长运营师并行）
> 日期：2026-12-06（方案） / 2026-12-07（实施）
> 状态：**P0 全部 10 项已实施（SEO 5 项 + 搜索 P0 5 项），本地验证通过，未部署、未推送**。
> 生产站按用户习惯手动传文件；改动的源码清单与验证结果见 `docs/` 本次实施记录与工作日志。

---

## 第一部分：现状诊断（线上实测）

### 五个致命问题

| # | 问题 | 根因（代码级） | 影响 |
|---|---|---|---|
| 1 | 全站 TDK 错位：title 仍是"我圈 - 我的圈子我做主！" | `SeoInjector::inject()`（api/core/SeoInjector.php:193-218）只分 postDetail / categoryDetail / else 三支，导航路由全落 else 用全站默认；且 inject()（index.php:131）早于 SsrRenderer::render()（138行），SSR 无法按站点数据改 TDK | 搜索引擎把站点识别成"社区博客"，主题相关性为零 |
| 2 | sitemap 281 条无任何导航站点 | `Sitemap::urls()` 只收录 posts/users/categories/topics，302 个详情页 + 11 分类页完全缺席 | 核心内容爬虫发现不了 |
| 3 | canonical 丢失 query 参数 | `SeoInjector.php:224-232` 用 `parse_url(REQUEST_URI, PHP_URL_PATH)` 只取 PATH，302 个 `/site?id=N` 的 canonical 全指向 `/site` | **最致命**：等于告诉搜索引擎这些页全是重复的，直接不收录 |
| 4 | 结构化数据错误 + 权重外流 | 站点详情标 `@type=WebSite` 且 url 填外链（ssr.php:312-322）；首页 ItemList 的 60 个 url 也全是外链（ssr.php:760-774）；与 SeoInjector 生成的 WebSite 形成双实体冲突 | 权重导向第三方，结构化数据自相矛盾 |
| 5 | URL 双轨 + 软 404 | `/site?id=6` 与 `/index.php/site?id=6` 都返回 200；无效 id 返回 200 + "站点不存在" | 重复内容稀释权重；无限 URL 空间 |

补充：`renderSites()`（ssr.php:214）写死 `LIMIT 200`，302 条中约 100 条在列表页永远不可达，内链断裂。

### 好消息

底层设施齐全：HeadInjector 一次性占位符注入、Sitemap 权限过滤与上限保护、settings 表 seo_* 字段、FreshInstallSchema SEO 字段——都是增量改造，不需要推倒重来，也不新增数据表/字段。

---

## 第二部分：技术改造方案

### P0 必做项（合计约 4.5 人日，可并行压到 3 天）

| 项 | 涉及文件/函数 | 改法摘要 | 工作量 |
|---|---|---|---|
| P0-1 canonical + 404 + noindex | `SeoInjector.php:224-232,328-332`；`FrontRouter::resolve()` | 参数白名单 canonical（/site 只留 id、/sites 只留 category_id、其余去 query）；无效 id/分类 404；筛选/排序/中转页/软404 noindex | 0.5 人日 |
| P0-2 四类页面 TDK | `FrontRouter.php`（加 navMeta）、`SeoInjector.php:193-218` | 导航分支 + 默认模板常量（首页/分类/详情/用户页）；详情页 description 用完整 description | 1 人日 |
| P0-3 sitemap 纳入 302+11+1 | `Sitemap.php::urls()`、扩展 `SitemapPrivacyBehaviorTest.php` | 三段查询 + 质量闸门（描述≥60字 且 best_for/not_for/price 至少一个非空）+ 独立 try/catch 隔离（老测试库无 nav 表）；**无付费页例外**，全部 status=1 站点按同一标准纳入 | 1 人日 |
| P0-4 结构化数据去重/修正 | `ssr.php::itemList()/renderSite()`、`SeoInjector.php:310-319`、`SsrRenderer.php::injectStructuredData()` | ItemList url 改站内 `/site?id=N`；详情实体改 SoftwareApplication（software/编程类）+ WebSite（资讯类），url 用站内绝对地址、官网放 sameAs；导航页 WebPage + mainEntity；首页加 SearchAction；新增 ld 通用通道 | 0.5 人日 |
| P0-5 内链体系 | `ssr.php::renderSite()/renderSites()/sites()`、`site.html`、`sites.html` | 详情页面包屑（首页→全部工具→分类→站点）、同分类相关推荐 6 条、列表页分页（perPage=24）+ 分类头 H1，替换写死的 LIMIT 200 | 1.5 人日 |

### P1 增强项（合计约 3.5 人日）

- **P1-1 后台 SEO 配置项**（1 人日）：`AdminSettingsController.php:98` 白名单加 `seo_nav_home_title/desc/keywords/title_tpl/desc_tpl`；settings 页加输入框
- **P1-2 Core Web Vitals**（1.5 人日）：首屏前 12 张 favicon 改 `eager + fetchpriority=high`（远程 favicon 四源是 LCP 最大风险）、所有 img 补 width/height 防 CLS、星空视频 `preload=none` + poster + 仅桌面加载、静态资源长缓存
- **P1-3 回归与验收**（1 人日）：新增 `SeoInjectorNavTdkBehaviorTest`，扩展 sitemap 测试，GSC 提交 sitemap

### P2 暂不做

伪静态 `/site/{id}` 路径化 URL（2 人日）、每站点自定义 SEO 字段（1 人日）。

### 关键保护约束（改代码时必须遵守）

1. 所有新逻辑用 `$theme === 'daohangzhuti'` 守卫——SeoInjector 被 5+ 主题共用，不能影响其他主题
2. HeadInjector 注入片段绝不出现 `</head>`（会被 fail-safe 丢弃）
3. 新增 sitemap 查询必须独立 try/catch——老测试 SQLite 内存库没有 `plugin_nav_*` 表
4. `{{PAGE_*}}` 目前无残留兜底，建议在 `SsrRenderer.php:228` 加一条清空正则做双保险
5. canonical 必须与 sitemap 的 loc 完全一致，否则两处打架。**【2026-12-07 修订】** 两者必须共用同一套 URL 推导（由 `pageBase` + 参数白名单生成），严禁一处读 `REQUEST_URI` 的 PATH、另一处硬编码 `/site?id=N`——`url_rewrite=0`（PATH_INFO）模式下两者必然不一致，详见第五部分决策 2 修订。

---

## 第三部分：运营增长方案

### 核心打法（顺序不能反）

1. 让内容"值得收录"（内容改造） → 2. 让搜索引擎"能发现能理解"（提交+结构化+内链） → 3. 让搜索引擎"愿意给流量"（关键词+外链） → 4. 让用户"来了还来"（留存） → 5. 放大（渠道导流）

**明确反对**：在内容还是桥页时先花钱投流——漏桶注水。60 天节点前不做大规模付费导流。

### 内容策略（全案成败关键）

搜索引擎判桥页的核心信号：外链+极短描述、无原创、模板雷同、无维护痕迹。

- **头部优先**：先做 60 个精品详情页（按 clicks 热度 + 11 分类各取头部），正文 800-1200 字；其余 242 个用差异化模板分批升级。切忌一次性批量套壳。
- **四类内容模板**：工具评测页（实测截图+适合/不适合+FAQ）、对比榜单页（X vs Y）、场景专题页（自媒体工作流）、新手指南（图文教程）
- **用现有字段做独特价值**：`best_for/not_for` 展示"适合谁/不适合谁"、`price/price_checked_at` 做价格变动日志、`last_verified_at` 展示"最近核实于X"作 Trust 信号、接入评论做真实 UGC
- **原创度红线**：每篇必须有一条"本站实测/本站判断"，重复率 >30% 退回重写

### 关键词布局

| 页面 | 承接词 | 示例 |
|---|---|---|
| 首页 | 核心大词+品牌词 | AI工具、AI工具导航、人工智能工具大全 |
| 11 栏目页 | 品类词 | AI写作/绘画/编程/视频生成工具 |
| 302 详情页 | 工具品牌词+长尾 | Midjourney 官网/价格/教程/怎么样/替代 |
| 专题文章 | 场景词+对比词+疑问词 | 自媒体AI工具、免费AI工具推荐、Cursor和Copilot哪个好 |

一页一词主攻，先用长尾词拿量，新站不硬碰大词。

### 冷启动收录（第 1-2 周）

- **主战场**：百度搜索资源平台（ziyuan.baidu.com）+ Google Search Console。其余搜狗/360/神马/Bing 各提交 sitemap 后低频维护
- **动作**：百度普通收录 API 提交（每日配额用满，优先 60 精品页+11 栏目页）、GSC 网址检查手动请求索引 20 页
- **外链三渠道**：GitHub awesome-ai-tools 仓库（302 工具分类清单链回详情页）、知乎每周 2 篇+少数派月 1 篇、ProductHunt 首发
- 站点提交到 114啦/hao123/2345 网址导航（导航站天然对口）

### 90 天目标（基线第 1 周接入平台后实测回填，不拍脑袋）

| 指标 | 30 天 | 60 天 | 90 天 |
|---|---|---|---|
| 详情页收录 | ≥150/302 | ≥280/302 | ≥300/302 |
| 索引总量 | ≥200 | ≥400 | ≥600 |
| 日均自然 UV | ≥50 | ≥300 | ≥800 |
| 外链引荐域名 | ≥30 | ≥80 | ≥150 |

### 留存机制（先于导流落地）

每周三固定发布榜单、我的工具箱沉淀个人清单、关注工具调价提醒——三个钩子回答"用户为什么来第二次"。触频率红线：站内通知每日≤1、邮件周报每周≤1、免打扰 22:00-8:00。

### 90 天执行节奏（摘要）

- **W1-2（P0）**：站长平台验证+基线回填；技术侧 TDK/sitemap/canonical 修正；sitemap 全量提交+百度 API 提交 300 条
- **W3-4（P0/P1）**：首批 15 个精品详情页；启动 A/B 实验（加入"适合谁/FAQ/实测截图"后外链点击率 15%→22%）；UGC 风控上线
- **W5-8（P1）**：详情页累计精修 40 个；每周产出评测/对比/专题/入门各 1 篇；30 天复盘校准目标
- **W9-13（P1/P2）**：头部 60 精品页完成；价格变动提醒上线；剩余 242 页分批升级；90 天总复盘

---

## 第四部分：后台 SEO 配置建议值（可直接抄）

线上 `site_name/site_desc/site_description` 至今仍是框架默认值（AdminSettingsController.php:507-511 从未改过）。以下为针对 AI 工具导航站的建议值：

| 设置键 | 建议值 |
|---|---|
| `site_name` | `我圈AI工具导航` |
| `site_desc` | `收录302个优质AI工具与网站，覆盖写作/绘画/编程/搜索等11个分类` |
| `site_url` | `https://woquan.top`（必须填，canonical/sitemap 全靠它） |
| `site_description` | `woquan 是专业的 AI 工具导航站，收录 302 个值得关注的 AI 工具与网站，按 11 个分类整理，提供工具简介、适用场景、价格与免费额度信息，帮你快速找到合适的 AI 工具。` |
| `site_keywords` | `AI工具,AI导航,人工智能工具,AI排行榜,AI软件推荐,ChatGPT,AI写作,AI绘画,AI编程` |
| `seo_nav_home_title`（新增） | `AI工具导航 - 302个精选AI工具与网站 \| 我圈` |
| `seo_nav_home_desc`（新增） | `woquan 收录 302 个 AI 工具与网站，涵盖聊天、绘画、编程、搜索、办公等 11 类，附适用场景与价格信息，持续更新。` |
| `seo_nav_title_tpl`（新增） | `{name} - {category}AI工具推荐 \| 我圈` |
| `seo_nav_desc_tpl`（新增） | `{name}：{desc}。适合{best_for}。查看功能介绍、价格与免费额度。` |
| `seo_robots_txt` | 保持默认 `User-agent: *` / `Allow: /`，现状正常不要乱加 Disallow |

新增键需加进 `AdminSettingsController.php:98` 白名单、settings 表单与 JS 读写。**P0 先用代码内置默认值跑起来，不要因为等后台 UI 阻塞上线。**

---

## 第五部分：关键实现决策（技术侧收敛结论）

1. **TDK 时序选方案 (b)**：不动 index.php 的注入顺序，在 `FrontRouter::resolve()` 新增 `navMeta` 键（约 40 行），`SeoInjector::inject()` 在 `$postDetail` 分支**之前**插入导航分支。选它而非"重排注入管线"，是因为后者要拆 SeoInjector 的 prepare/inject、牵动 HeadInjector 占位符契约与 5+ 主题回归，风险收益不成正比。OG 标签自动复用 `$pageTitle/$pageDescription`，无需额外改。
2. **canonical 参数白名单**：`/site` 只留正整数 `id`、`/sites` 只留 `category_id` 与 `page≥2`，其余（q/sort/utm/from/spm）全丢；首页 `rtrim('/') ?: '/'` 兜底。og:url 与 canonical 自动复用同一值。sitemap loc 必须与此完全一致。
   > **【2026-12-07 修订 · PATH_INFO 一致性】**：这是全案最易踩坑处。`SeoInjector.php:224-232` 的 canonical/og:url 取自 `$requestPath = parse_url(REQUEST_URI, PHP_URL_PATH)`，在伪静态关闭（`url_rewrite=0`，即 PATH_INFO 模式、也是本站当前部署形态）时其值为 `/index.php/site?id=N`；而 `Sitemap::urls()` 的 loc 由 `PathResolver::origin()` 拼硬编码路径 `/site?id=N`，两者**必然不一致**，直接违反本节"canonical 必须与 sitemap loc 完全一致"的约束，决策 3 的 301 双轨统一也落空。修法：canonical / og:url / sitemap loc **统一走同一个 URL 构造函数**（建议新建 `PathResolver::pageUrl($path, $params)`，内部按 `url_rewrite` 决定加不加 `/index.php`），三处都调用它；实施前必须先确认生产站 `url_rewrite` 实际值（`SELECT value FROM settings WHERE key='url_rewrite'`），并分别验证两种部署模式下的输出。
3. **URL 双轨**：应用入口 301（`/index.php/...` ↔ 伪静态路径，按 `url_rewrite` 方向）+ Web 服务器层强制单一主机 HTTPS；不改 FrontRouter 分发逻辑。
4. **结构化数据实体**：软件/编程/AI 生成类用 `SoftwareApplication`，`offers.price` 必须是数字字符串（解析失败填 "0"，真实价格文案放 description），官方外链放 `sameAs`，站内详情页放 `url`；导航页用 `WebPage + mainEntity`，只在首页保留 WebSite + SearchAction。
5. **FAQPage schema 建议不做**：Google 2023-08 起 FAQ 富摘要只给权威政府/健康站，百度也未普遍支持。FAQ 内容照写抢长尾词，但不必挂 FAQPage schema（P2 可选）。
6. **sitemap 不拆文件**：约 595 条远低于 5 万上限，单文件即可；按类型分组注释，拆 index 是过度设计（+0.5 人日无收益）。
7. **详情页 800 字折中**：现有表无 faq/update_log/review 字段，P0 用 `description/best_for/not_for/price/free_tier/price_checked_at/last_verified_at` 在 `renderSite()` 组合出 600-800 字 SSR 正文，不加字段；真正要独立字段是 P2（约 2 人日）。

---

## 第六部分：决策记录

**决策 1 · 付费查看站点功能 —— 已定：仅导航主题内移除（2026-12-07）**

用户明确："这个也只是在导航主题里面不使用付费查看站点这个功能，游客来看个网站还需要收费，有这么想钱吗？会被人唾弃的。"范围严格限定在**导航主题（daohangzhuti）**：

- 移除范围：`templates/daohangzhuti/ssr.php` 的 `paywall` 分支、`plugins/daohangzhuti/Plugin.php::sites()` 的 paywall 调用，以及导航主题卡片/详情页上的"付费"标记。游客浏览站点信息完全免费
- **不动框架层，不动其他主题**：`NavPayService` 类本身、`is_paid_content` 字段与其他主题（如有）的付费逻辑原样保留，不全局删除
- SEO 侧：导航站 302 个站点一视同仁、完整公开索引，无 noindex / 补 120 字 / 质量闸门例外；详情页 description 用完整文本，`isAccessibleForFree=true`
- 变现走站点推广位（PromotionService），与"内容付费墙"是两回事

**决策 2 · 搜索优化 —— 专项展开（见第八部分）**

搜索不是只在"搜索词日志降级/完整"二选一里打转。经核查，导航站的站点搜索与全站动态搜索是两套独立实现，均有优化空间，已单列专项方案。

**决策 3 · 搜索按主题差异化（2026-12-07 用户提出）**

用户明确："不同主题下，搜索功能也就应该不一样才行。"设计原则：

- 框架层提供主题搜索契约，各主题按 `$theme` 分派到自己的搜索实现，不搞全站一刀切
- 现状问题证据：5 套主题（daohangzhuti / moments / shaiboblog / zhishifufei / zixunfeed）各有 `search.html`，但全站 `/api/search` 写死搜 posts；导航主题另用 `/sites?q=` 做工具搜索，且 `templates/daohangzhuti/search.html` 仍是旧的"搜索动态"社区页——导航主题下挂着两套搜索，其中一套与定位不符
- 新增主题应能低成本接入搜索（声明式注册优先于硬编码 switch）
- **用户追加硬约束（2026-12-07）**："不光是这几个主题，以后还会出现各种各样的主题，都要考虑到，现在就一次性解决。"即搜索框架必须面向**任意未来主题**通用——框架层定义统一搜索契约，主题/插件声明式注册 provider，禁止针对现有 5 套主题硬编码；目标新增主题接入成本 = 1 个声明文件 + 0 框架改动。未声明 provider 的主题自动回退到现有动态搜索，保证老主题与未来临时主题不崩。

### 现状搜索命中实测（2026-12-07，302 站点数据模拟 LIKE 匹配）

| 查询词 | 命中数 | 说明 |
|---|---|---|
| 绘画 | 1 | 分类里有大量绘画工具，但描述字段未含"绘画"二字 → 搜不到 |
| 剪辑 / 翻译 | 0 | 站内有对应工具，字段没写这个词 → 零结果 |
| huihua / 画图 / 代码助手 | 0 | 无拼音、无同义词支持 |
| AI | 187 | 过于宽泛，无权重区分 |
| ChatGPT | 3 | 仅字面包含，大小写靠数据库排序规则 |

根因：`filters()` 只用 `LIKE '%词%'` 匹配 name/description/best_for，无分词、无同义词、无别名、无分类名参与、无权重排序。数据侧 302 个站点 **0 个有 tags/alias/keywords 字段**，best_for 仅 42 个有值——搜索增强需同步规划"轻量关键词字段"补齐。

---

## 第七部分：实施建议

1. 付费决策已定（仅导航主题内移除付费查看），P0 五项一次性同步上线（TDK + canonical + sitemap 必须同批发，不能只发其中一个——发中间态会触发重复判定）
2. 搜索优化按第八部分专项分级推进，P0 与 SEO 主体改造同批上线
3. 上线后 48h 核对清单：抽检 5 个详情页 title/description、canonical 带 id、sitemap 含 ≥302 详情页、结构化数据 GSC 零错误
4. 部署需要你手动传文件（按你的习惯，我不动生产站）；改完源码后我负责推送仓库

---

## 第八部分：站内搜索优化专项（技术侧方案，2026-12-07）

### 现状盘点（代码级核实）

| 项 | 真实实现 | 文件:函数 |
|---|---|---|
| 站点搜索入口 | `/sites?q=` SSR 直出；`/api/nav/sites?q=` API | `ssr.php::__invoke()` L38、`Plugin.php::sites()` L67 |
| SSR 算法 | `LIKE '%q%' ESCAPE '!'` 平权匹配 name/description/best_for；无分类名/price/url；无加权/拼音/同义词/容错 | `ssr.php::filters()` L826-843 |
| API 算法 | 只匹配 name/description 两字段——**与 SSR 口径不一致** | `Plugin.php::sites()` L78-85 |
| 排序 | 置顶优先后按 sort_order/new/hot/free，**与相关性无关** | `ssr.php::sites()` L777-814 |
| 分页 | 硬编码 `sites($query, 200)`，无分页控件，302 条静默截断 | `ssr.php::renderSites()` L214 |
| 高亮/补全 | 均无 | `rows()` L465-530、`nav.js::initNavSearch()` L41-157 |
| noindex | 只对 `/search?q=` 生效，**漏了 `/sites?q=`** | `SeoInjector.php` L328-332 |
| sitemap | 完全没收录 `/site`、`/sites`、`/sites?category_id=` | `Sitemap.php` L28-154 |

**结论**：源码根部三层欠账——架构层无搜索抽象（主题不参与）、算法层纯 LIKE、数据层无 tags/alias/keywords 字段。

### 技术选型

选 **A：LIKE 增强 + PHP 加权打分 + 轻量同义词/拼音表**（纯 PHP、零新依赖、302 条 <10ms）。排除：站点表 FULLTEXT（MariaDB 兼容问题，留 P2）、Meilisearch/Elasticsearch（302 条严重过杀、违反零运行时依赖）、前端全量 JS 过滤（与 SSR 可抓取性冲突）。

### A0 · 按主题分派的搜索架构（面向未来任意主题，一次性解决）

**三条代码级纠正**（原假设有误，架构据此落点）：
1. `SeoInjector` 无 `$theme==='daohangzhuti'` 守卫；theme 权威判定在 `index.php` L85 `Theme::resolve(active_theme)`。API 无上下文时用 `Theme::current()`（读 settings 缓存，零额外查库）
2. **SSR 层已天然按主题分派**：`SsrRenderer.php` L65 加载当前主题自己的 `ssr.php`，改导航主题 `filters()` 天然只影响导航主题
3. **真正割裂在 API 层**：`/api/search`（固定 posts）、`/api/nav/sites?q=`（导航私有）、SmartSearch 语义搜索三套并存，前端统一打 `/api/search`

**核心取舍（T0）**：**维持两套 URL 入口并列，统一的是"契约 + 注册表"，不是 URL。** 理由：5 套主题前端 `modules/search.js` 全部写死打 `/api/search` 并期望 posts 结构，合并 URL 要改 5 套 JS、回归面远大于收益；导航搜索是 SSR 表单 GET，本质是"目录浏览+筛选"，与"动态全文搜索"语义不同；强行单一入口属于为抽象而抽象。

**契约（新建 `api/core/SearchProviderInterface.php`）**：
```php
interface SearchProviderInterface {
    /**
     * @param array $filters 额外上下文：uid(当前用户id,游客=0) / category_id / date_range /
     *                      media_type / before_id / sort / facets；可见性由 uid 派生
     * @return array{items:array,total:int,facets:array,pagination:array}
     */
    public function search(string $q, int $page, int $limit, array $filters = []): array;
    /** @return array<int,array{label:string,value:string,entity:string}> */
    public function suggest(string $q, int $limit): array;
    /** @return array{facets:array,sorts:array,pinyin:bool,suggest:bool} */
    public function capabilities(): array;
}
```
返回结构全主题统一；`pagination` 兼容 `next_before_id/has_more`。provider 放各自业务目录不进 core：

> **【2026-12-07 修订 · 用户上下文必须进契约】**：原签名只有 `q/page/limit/filters`，但 `PostSearchProvider` 要"逐字等价"搬运 `SearchController::search()`，而后者强依赖 `$userId`（`SearchController.php:29-30,62-63`：缓存键含 uid、`VisibilityPolicy::where($userId)`、`loadPostsBatch` 可见性）。**不把 uid 传进 provider，就做不到等价，且会泄露越权内容**——这是原方案的实质漏洞。修法：`filters` 首位注入 `uid`（游客=0），provider 内部用 `VisibilityPolicy::where($uid)` 自行派生可见性；`NavSiteSearchProvider` 数据全公开、忽略 uid 即可。配套两条硬约束：① 缓存键 v2 必须保留 uid 维度（`search_v2_{md5(q)}_{page}_{limit}_{uid}_...`），provider 化时**不得**为了统一而删掉 uid；② golden 测试必须覆盖"登录用户搜 private 帖"和"游客搜同样词"两种身份，断言结果集不同，防止搬运中丢失可见性。
- `PostSearchProvider`（core 内置兜底）：`SearchController::search()` L27-110 原样搬入，包装 `SearchRepository`，保留 FULLTEXT 降级、可见性、60s 缓存、游标——**行为逐字等价**
- `NavSiteSearchProvider`（`plugins/daohangzhuti/`）：加权/拼音/同义词/`buildQuery()`/`suggest()` 全落这里，且**无 paywall 分支**（全字段公开）

**入口边界（T2）**：
| 入口 | 重构后定位 | 内部动作 |
|---|---|---|
| `/api/search?q=&scope=` | URL 与响应契约**不变**，服务社区主题动态搜索 | `SearchController::search()` L27 开头 `ThemeSearchRegistry::resolve(Theme::current(), $scope)` 再委托；缺省→主题声明→兜底，默认路径与现状一致 |
| `/sites?q=`（SSR） | 导航工具搜索**主入口**，form GET + 服务端直出 | `renderSites()` 经 registry 取 provider，`filters()` 改调 `buildQuery()` 统一口径 |
| `/api/nav/sites?q=` | **保留**，降级为 provider 数据源/列表接口（推广中心 `nav.js:674` 与后台依赖，删会坏） | 算法职责上移到 provider，接口壳留着 |
| `/api/search/semantic` | SmartSearch 插件独立不动 | 与 provider 体系并行 |

> **【2026-12-07 修订 · scope 缺省契约，防串味】**：上表"缺省→主题声明→兜底"有歧义，会导致响应结构漂移。明确为：`/api/search` 是**社区动态搜索的公开契约**，5 套主题 `modules/search.js` 全部按 posts 结构渲染。因此 **不传 scope 时一律走 `PostSearchProvider`（posts 结构），绝不因当前主题声明了 nav provider 就改吐站点结构**；只有请求**显式**带 `scope=nav`（或主题自定义 scope）才委托对应 provider，且调用方须能消费其结构。导航工具的站点搜索固定走 SSR `/sites?q=`（本就返回站点结构），两条入口井水不犯河水。`ThemeSearchRegistry::resolve()` 据此调整为：`$scope` 显式→该 scope 的 provider；`$scope` 为空→**直接返回 `PostSearchProvider`，跳过主题/插件声明查找**（主题/插件声明仍用于 suggest/capabilities 与 SSR 入口，不参与缺省搜索）。缓存键必须拼入最终 provider key，防止 scope 切换命中同一缓存串味。

**导航主题 search.html 错位的根治（已代码核实）**：该文件确是旧社区动态页——`<meta description="搜索动态">`、三栏 sidebar、grep 不到 `/sites?q=`。修法：`search.json` 声明 `"landing": "/sites"`，`FrontRouter::resolve()` 命中 `/search`（现 L173）前先查 `ThemeSearchRegistry::landing($theme)`，非 `/search` 则 302 到 `/sites?q=...`（保留 q/category_id/sort）。**不删不改旧 search.html**（避免触发 `Theme::validate()` 的 18 页契约红线，见 `Theme.php` L183-186）。未来任何主题声明 landing 即自动生效。

**注册与发现（T3，一次性解决未来主题的核心）**：**声明式文件注册**（否掉后台配置——要加管理界面与 DB 表；否掉硬编码 switch——每加主题改 core）。
- 文件：`templates/{theme}/search.json` + `plugins/{plugin}/search.json`；新增主题只加这一个文件
- 格式：`{"provider":"Hublog\\Plugin\\daohangzhuti\\NavSiteSearchProvider","landing":"/sites","capabilities":{"facets":["category_id","price"],"sorts":["new","hot","free"],"pinyin":true,"suggest":true}}`；`provider` 省略即用 posts 兜底
- 扫描复用 `Theme::discover()` L128 的 `glob($root.'*/theme.json')` 范式；`json_decode` + `class_exists` + `is_subclass_of` 校验，坏文件记 warning 跳过不抛异常
- **惰性首次调用 + 缓存**：不在 index.php 启动扫；首次由 SearchController/SSR 触发 `Cache::remember('theme_search_registry_v1', fn()=>self::scan(), 3600)`；失效点挂到切主题/插件启用禁用/部署更新；单请求内 static 数组避免二次读缓存

**降级兜底（T4）**：`resolve(theme, scope)` 顺序：scope 显式 > 主题 search.json provider > 插件通配 > **默认 `PostSearchProvider`**。moments/shaiboblog/zhishifufei/zixunfeed 及未来临时主题全走兜底，行为逐字一致。JSON 损坏/class 不存在/未实现接口/实例化抛错统一 warning + 回退，**绝不 500**；`q===''` 在 L33-35 已短路返回（原样保留），空查询零回归。搜索日志在 provider 层统一埋 key，热搜词按主题隔离。

**页面层（T5）**：推荐声明式 landing + 各主题自有模板，不做"通用 search.html + SSR 统一注入"（要改 5 套 DOM 且搜索页本就 noindex，收益为零破坏面极大）。社区主题零改动；导航主题靠 landing 重定向；未来主题二选一（search.html 走 API 或 search.json 声明 landing 走自有 SSR）。框架只认 registry 不认主题名，错位不再重复。

**未来成本量化（T6）**：

| 场景 | 新增文件 | 改框架代码 |
|---|---|---|
| 社区类主题（搜 posts） | **0**（自动兜底） | **0** |
| 目录类主题复用现有 provider | **1 个** `search.json` | **0** |
| 全新实体主题（搜商品/课程） | 1 个 search.json + 1 个 provider 类（业务实现，非框架改动） | **0** |

**回归风险与测试（T7）**：现有 0 个搜索单测，需新建 `SearchProviderContractBehaviorTest.php`（5 主题 × 空 q/中文/英文/page=2/before_id，q 空断言 total=0 且 provider 未实例化）、`ThemeSearchRegistryTest.php`（四级优先级/非法回退/landing/缓存命中）、`SearchGoldenBehaviorTest.php`（PostSearchProvider 与重构前输出 golden file 逐字一致）、`SearchNoindexBehaviorTest.php`（5 主题 meta robots）、`scripts/smoke_search_themes.php`（切主题跑 5 次 + 导航主题 `/search?q=AI` 应 302）。缓存键强制拼 provider key 防串味。

### A · 搜索质量具体改法

- **A1 统一口径**：新建 `plugins/daohangzhuti/NavSiteSearchProvider.php`（即 A0 的 provider，实现 `SearchProviderInterface`）的 `buildQuery()/buildWhere()`，合并 SSR/API 两套 LIKE；字段从 3 扩到 5（加 LEFT JOIN 分类表取 `c.name`、加 `s.url`）；q 按空白分词，term 间 AND、字段间 OR，保留 `ESCAPE '!'` 写法
- **A2 加权排序**（核心）：`ssr.php::sites()` 仅 q 非空时启用 `_score`：name 全等 +100 / 前缀 +40 / 含 +20、同义词 +15、拼音首字母 +10、best_for +8、分类名 +6、description +3；`usort` 按 `_score DESC → clicks DESC → sort_order ASC`；q 为空走原分支零回归
- **A3 拼音/同义词**：新建 `data/pinyin_map.php`（仅 302 站点名涉及的汉字，离线脚本生成）与 `data/synonyms.php`（GPT↔ChatGPT↔OpenAI、绘图↔文生图↔AI绘画等），不引 composer 包
- **A4 容错**：`levenshtein()` ≤2 二次打分（仅 2-8 字符 query）
- **A5 高亮**：`ssr.php::highlight()` 先 `htmlspecialchars` 再 `preg_replace_callback` 包 `<mark class="nav-hl">`（顺序不可反，防 XSS）；`nav.css` 加样式
- **A6 无结果引导**：空态展示 Top5 热搜词链接 + 同义词建议 + 清除筛选 + 提交收录 CTA
- **A7 补全**：新增 `GET /api/nav/search-suggest?q=`，`nav.js` debounce 200ms 下拉，保留原生 form submit 作爬虫兜底

### B · 体验与可抓取性

保持 SSR 直出，补全只做增强不替代。**必修补 bug**：`SeoInjector.php` L328 的 noindex 条件扩展为同时判 `/sites`/`/apps` 且 `q !== ''`——搜索词页无限 URL 组合必须 noindex；热搜词要收录走 D 节独立专题页，绝不走 `/sites?q=`。补分页解决 200 条截断。

### C · 搜索词日志（降级版，约 0.5 人日）

- 新建 `plugins/daohangzhuti/SearchLogger.php`：`cache/search_terms_YYYYMMDD.jsonl`、`FILE_APPEND | LOCK_EX`、static 防重复、try/catch 吞异常（日志失败不影响搜索）
- 字段：`ts/q_raw/q_norm/result_count/category_id/sort/page/engine/uid_hash/ip_hash`（IP/UID 均 sha256，不存明文）
- 隐私：写前正则脱敏手机号/邮箱/连续 ≥11 位数字；nginx 禁 HTTP 直访 `/cache/`；仅管理员接口读取
- 聚合：`SearchTermAggregator::top()` 按 q_norm 聚合，`Cache::remember` 缓存 3600s；`scripts/cleanup_search_terms.php` 每日清 30 天前
- 喂 SEO：Top20 导出 `deliverables/hot_terms_YYYYMMDD.json`；高 result_count 低搜索次数 = 未被满足需求 → 选品信号

### D · 搜索词反哺 SEO（防 thin page）

仅对人工审核通过、有 ≥5 个相关站点的热搜词生成独立专题页（`/best/ai-writing`，新建 `best.html` + Plugin 数据），总数上限 20-30 个，绝不自动生成 `/sites?q=词` 落地页。sitemap 补 `/site?id=N`（302）、分类页（11）、审核通过的专题页；`/sites?q=` 永不进 sitemap。

### E · 性能

保持现有单 SELECT + 单 COUNT 结构无 N+1；搜索片段 `Cache::remember('nav_search_'.md5(q|cat|sort|page), 60)`（游客公开数据 key 不含 user_id），站点变更 `Cache::bumpNsVersion('nav_search')` 失效。P95 ≤200ms；不上 FULLTEXT（302 行全表 <5ms）。

### F · 实施优先级（合计 P0 1.7 / P1 3.3 / P2 4 人日）

**P0**：① SearchProvider 契约 + 搬运 PostSearchProvider（0.5，**必须先做**）② `/sites?q=` noindex 按 theme 分支（0.1）③ 统一 SSR/API 口径 + 去 200 截断 + 分页（0.5）④ 搜索词日志 jsonl（0.5）⑤ 无结果引导（0.1）
**P1**：⑥ 注册 daohangzhuti provider + SSR 改调 buildQuery（0.5）⑦ 加权 + 分类名/url + 热度混合排序（1）⑧ 高亮（0.5）⑨ 拼音+同义词（0.8）⑩ 补全 API + 下拉（0.8）⑪ 搜索缓存（0.3）
**P2**：⑫ 热搜专题页 + sitemap 补全（2）⑬ 完整版日志建表导出（1.5）⑭ 站点表 FULLTEXT（0.5）

**新增 API**：`GET /api/nav/search-suggest`（公开）、`GET /api/admin/stats/search-terms`（管理员）、`POST /api/admin/search-topics`（管理员，P2）

### 风险与兜底

① jsonl 隐私泄露 → 写前脱敏 + 禁 HTTP 直访 + 后台二次过滤；② noindex 误判 → 复用 `$base` 拼接、两种部署模式各验一次；③ 加权影响首页/分类页 → `_score` 严格包在 `if ($q !== '')` 内 + 单测覆盖两条路径。

**冲突确认**：`ssr.php` 的 `NavPayService::paywall()` 分支与 `Plugin.php::sites()` 的 paywall 调用，按"仅导航主题内移除付费查看"决策移除；`NavPayService` 类与其他主题逻辑保留不动。

---

## 第九部分：中英双语 SEO（2026-12-07 已实施）

### 方案选型

用户拍板采用**独立 `/en/` 路径**，而非 `?lang=en` 参数或纯前端切换：搜索引擎看到两个独立 URL，无需猜主版本；分享链接能保留语言。纯前端 i18n 方案因 `<head>` 的 TDK 无法翻译、`lang` 硬编码、无 hreflang、语言只存 localStorage 无法传播英文链接等硬伤被否决。

### 实现结构

- **核心层只提供扩展点**：`front_path_alias` / `front_html` / `sitemap_urls` 三个 filter（契约见 `docs/插件开发说明书.md` §10.1），前台 `index.php` 调用 `Plugin::loadAll()` 让插件注册回调。核心无任何语言/主题硬编码。
- **双语逻辑在插件层**：`plugins/daohangzhuti/I18nHooks.php` 注册三个回调；`I18nServer.php` 在最终 HTML 产出后做一次性后处理。
- **URL 映射**：中文 `/xxx` ↔ 英文 `/en/xxx`，自动适配伪静态与 PATH_INFO（`url_rewrite=0` 时英文版为 `/index.php/en/xxx`），子目录部署同样兼容。

### SEO 输出

| 项 | 中文版 | 英文版 |
| --- | --- | --- |
| `<html lang>` | `zh-CN` | `en` |
| title / description / keywords | 中文 | 服务端直出英文（TDK_MAP 长短语优先） |
| canonical | 中文 URL 自指 | 英文 URL 自指 |
| hreflang | `en` + `zh-CN` + `x-default` 互指 | 同左 |
| sitemap | 中文 URL | `/en/` 英文 URL，priority 低 0.1 避免争权 |

站点数据（工具名 / 描述 / 分类名 / 用户名）不在字典中，天然保持原文不误翻；字典与客户端共用 `i18n-dict.json`（374 条 + 24 条动态拼装规则 + 15 项可配文案映射）。

### 验收清单

- [ ] `/en/` 能被 rewrite 送入 index.php（生产环境复核兜底规则）
- [ ] 中英两版 canonical 各自自指、hreflang 三向互指
- [ ] sitemap 英文条目数与中文对等
- [ ] 后台 15 个 `_en` 英文字段按站点语境校对
