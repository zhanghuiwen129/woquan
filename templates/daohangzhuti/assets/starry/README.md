# 星空背景 · 真实银河视频（woquan-starry-sky）

首页 `.dyn-home` 的动态星空背景，用真实天文摄影视频替代旧的 Canvas 画星点。纯前端、零依赖、不改数据库。

## 四种模式

右下角切换器（游客可见）可实时切换：

| 模式 | 说明 | 流量 |
|---|---|---|
| `galaxy` 银河 | 默认，真实银河核心延时视频 | PC ≈3.9MB / 移动 ≈0.6MB |
| `trails` 星轨 | 紫调星轨延时，切换才加载 | PC ≈4.1MB（`preload=none`） |
| `photo` 照片 | 银河海报 + 缓慢 Ken Burns 推拉 | ≈132KB / 移动 ≈48KB |
| `still` 静帧 | 静态海报，最省流量 / 无障碍 | ≈132KB / 移动 ≈48KB |

默认 `galaxy`，配置在 `index.html` 的星空 JS 引入之前：

```html
<script>window.WQ_STARRY_CONFIG = { mode: 'galaxy', switcher: true };</script>
```

`switcher: true` 是刻意保留的——游客也能切换四种模式。

## 文件结构（相对位置不可打乱）

```
assets/starry/
├── woquan-starry-sky.css       遮罩/动效/响应式/降级
├── woquan-starry-sky.js        原生 JS 引擎（按端选源 / 视差 / 回退 / API）
└── assets/                     4 段 mp4 + 3 张海报
```

CSS 的 `url("assets/poster-galaxy.jpg")` 与 JS 的 base 自动推导都依赖这个结构。

## 关键实现

- **按端选源**：JS 用 `isMobile()` 直接设置 `<video src>`，不用 `<source media>`（iOS Safari 对 media 选源支持差）。移动端自动走 0.6MB 小码率源 + 移动海报；旋转屏幕/缩放窗口跨断点时自动换源并恢复播放。
- **PC 视差**：`pointermove` 绑在 `document`（不是 `.wq-sky`，它有 `pointer-events:none` 收不到事件），幅度读 CSS 变量 `--wq-parallax`，移动端与"减少动态效果"下自动关闭。
- **容错**：视频 `error` → 自动切 `still` 静帧；切到后台暂停视频；无 JS 时 CSS 自带海报背景。
- **隔离**：所有类名 `wq-sky` 前缀，只作用于背景层；旧 `dynamic-sky.js` 在 `index.html` 中已注释停用。

## 调整遮罩

改 CSS 顶部 `.wq-sky` 变量即可，无需动 JS：

```css
.wq-sky{
  --wq-mask-center: rgba(4,7,14,.80);  /* 越大中央越暗，标题更清晰 */
  --wq-vignette: rgba(0,0,0,.55);
  --wq-parallax: 14px;                 /* 鼠标视差最大位移 */
}
```

## 运行时 API（控制台调试用）

```js
WQStarrySky.setMode('trails');  // 切换模式
WQStarrySky.getMode();          // 当前模式
WQStarrySky.destroy();          // 移除背景
```

## 回滚

1. 删掉 `index.html` 中的星空 `<link>` / `<script>` / 配置行；
2. 取消旧 `dynamic-sky.js` 那行的注释；
3. 删除 `assets/starry/` 目录。

## 素材来源

Mixkit 免费可商用素材（银河：`night-sky-covered-with-stars-39768`，星轨：`starry-sky-of-the-milky-way-time-lapse-34793`）。正式商用前建议到 mixkit.co 复核最新授权，或替换为 Pexels / NASA 公共领域素材（保持文件名不变直接覆盖即可）。
