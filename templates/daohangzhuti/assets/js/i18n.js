/**
 * 导航主题 · 中英文双语切换引擎
 * ---------------------------------------------------------------
 * 设计要点：
 *  1. 字典以「中文原文」为 key，翻译界面文案与内置预设分类名；站点名称/描述
 *     等用户数据不进字典，天然保持原样（TreeWalker 精确整节点匹配，不做子串替换）。
 *  2. DOM 扫描（TreeWalker）+ MutationObserver，覆盖 SSR 直出与 JS 动态渲染。
 *  3. 切回中文用 WeakMap 保存的原文节点恢复，无需刷新页面。
 *  4. 语言偏好存 localStorage（nav_lang），刷新后自动沿用。
 *  5. 切换按钮由本脚本动态注入顶栏 .actions，不侵入各模板结构。
 *  6. 纯前端方案：不改框架核心 PHP、不改 SSR 渲染逻辑，站点数据零风险。
 *
 * 用法：作为普通 script 引入（非 module），加载后访问 window.NavI18n。
 */
(function () {
    'use strict';
    if (window.NavI18n) return;
    if (typeof localStorage === 'undefined') return;

    var LANG_KEY = 'nav_lang';
    var DOC_ATTR = 'data-nav-lang';
    var CJK = /[\u4e00-\u9fff]/;

    /* ============================ 字典 ============================
     * key = 页面/SSR/JS 中出现的中文原文（trim 后）
     * value = 对应英文。只收录「界面文案」，绝不收录用户数据。
     */
    var DICT = {
        /* —— 顶栏 / 侧栏 / 全局导航 —— */
        '首页': 'Home',
        '发现': 'Discover',
        '圈子': 'Circles',
        '私信': 'Messages',
        '我的主页': 'My Profile',
        '我的收藏': 'Favorites',
        '管理员': 'Admin',
        '加载中': 'Loading',
        '正在加载': 'Loading',
        '加载失败': 'Failed to load',
        '这个人很懒，什么都没留下': 'This user is lazy and left nothing',
        '已关注': 'Following',
        '写评论': 'Write a comment',
        '功能开发中': 'Feature in development',
        '请先登录': 'Please log in first',
        '展开': 'Expand',
        '评论': 'Comments',
        '收藏': 'Favorite',
        '举报': 'Report',
        '已加入': 'Joined',
        '签到': 'Check in',
        '收入': 'Income',
        '已收藏': 'Favorited',
        '点赞': 'Like',
        '简介': 'Bio',
        '刷新': 'Refresh',
        '分享新鲜事': 'Share something new',
        '全部类型': 'All types',
        '消费': 'Expense',
        '奖励': 'Reward',
        '退款': 'Refund',
        '通知': 'Notifications',
        '管理后台': 'Admin',
        '功能菜单': 'Menu',
        '全部分类': 'All Categories',
        // 内置预设分类名：属于界面文案，英文版需翻译；站长自建分类不进字典，保持原样
        '对话助手': 'Chat Assistant',
        'AI 编程': 'AI Coding',
        '图像生成': 'Image Generation',
        '视频生成': 'Video Generation',
        '搜索与研究': 'Search & Research',
        '效率与办公': 'Productivity',
        '其他 AI 工具': 'Other AI Tools',
        '模型与平台': 'Models & Platforms',
        '音频与语音': 'Audio & Voice',
        '资讯与研究': 'News & Research',
        '全部工具与网站': 'All Tools & Websites',
        '我的分类': 'My Categories',
        '收起': 'Collapse',
        '全部工具': 'All Tools',
        '提交收录': 'Submit Site',
        '登录': 'Log In',
        '注册': 'Sign Up',
        '个人主页': 'Profile',
        '推广中心': 'Promotion',
        '收录进度': 'Submission Status',
        '导航管理': 'Nav Admin',
        '退出登录': 'Log Out',
        '返回导航首页': 'Back to Home',
        '返回首页': 'Back to Home',
        '返回全部工具': 'Back to All Tools',
        '返回站点详情': 'Back to Site',
        '返回': 'Back',
        '导航站菜单': 'Site Menu',
        '进入导航管理': 'Go to Nav Admin',
        '查看主页': 'View Profile',

        /* —— 首页 hero / 搜索 / 分类 —— */
        '搜索': 'Search',
        '搜索工具、网站或适用场景': 'Search tools, sites or use cases',
        '按分类浏览': 'Browse by Category',
        '查看全部': 'View All',
        '最新收录': 'Newly Added',
        '精选工具': 'Featured Tools',
        '分类目录': 'Categories',
        '全部': 'All',
        '最新': 'Newest',
        '最热': 'Most Popular',
        '免费': 'Free',
        '条目筛选': 'Filter',
        '未分类': 'Uncategorized',
        '动态星空首页': 'Starry Home',
        'CURATED DIRECTORY': 'CURATED DIRECTORY',
        '按 / 快速聚焦': 'Press / to focus',
        '站内': 'On-site',
        '默认': 'Default',
        '搜索引擎': 'Search Engine',
        '选择搜索引擎，当前：站内': 'Select search engine, current: On-site',

        /* —— 站点卡片 / 详情 —— */
        '价格': 'Pricing',
        '适合谁': 'Best For',
        '何时别用': 'Not For',
        '网站简介': 'Overview',
        '免费额度': 'Free Tier',
        '价格核对日期': 'Price Checked',
        '信息核实日期': 'Verified On',
        '价格待核实': 'Pricing unverified',
        '暂未填写简介': 'No description yet',
        '暂未填写适用人群': 'No audience specified',
        '暂未填写不适用场景': 'No limitations specified',
        '暂未记录价格': 'No pricing recorded',
        '暂未记录免费额度': 'No free tier recorded',
        '价格核对：': 'Price checked: ',
        '信息核实：': 'Verified: ',
        '未记录': 'Not recorded',
        '访问官网': 'Visit Website',
        '浏览全部工具': 'Browse All Tools',
        '同分类的其他工具': 'More in This Category',
        '站点不存在或尚未通过审核': 'Site not found or not yet approved',
        '站点统计': 'Site Stats',
        '官方网站': 'Official Website',
        '新': 'New',
        '置顶': 'Pinned',
        '付费置顶': 'Paid pin',
        '推广': 'Sponsored',
        '推广标记': 'Sponsored tag',
        '核实': 'Verified ',
        '次访问': 'views',
        '累计访问': 'Total Visits',
        '适合：': 'Best for: ',
        '点击查看完整资料 →': 'View full details →',
        '这个人还没有填写简介，点击查看详情。': 'No bio yet. Tap to view details.',
        '数据归属': 'Data Source',

        /* —— 提交收录 / 申请 —— */
        '提交审核': 'Submit for Review',
        '提交时间': 'Submitted At',
        '提交网址': 'Website URL',
        '网站名称': 'Site Name',
        '建议分类': 'Suggested Category',
        '一句话描述': 'One-line Description',
        '简介（最多 30 字）': 'Description (max 30 chars)',
        '查询申请状态': 'Check Submission Status',
        '查询': 'Check',
        '申请编号': 'Application ID',
        '待审核': 'Pending',
        '已通过': 'Approved',
        '已驳回': 'Rejected',
        '待审核/停用': 'Pending / Disabled',
        '驳回原因': 'Rejection Reason',
        '驳回申请': 'Reject',
        '确认驳回': 'Confirm Rejection',
        '申请审核': 'Review Applications',
        '收录审核': 'Listing Review',
        '当前账号无权管理导航数据。': 'Your account has no permission to manage navigation data.',
        '访客提交的网站进入待审核状态，管理员可在导航管理页完善事实字段并决定公开展示。': 'Visitor submissions enter pending review. Admins can complete fact fields and decide public visibility in Nav Admin.',
        '提交后进入待审核列表，审核通过后公开展示。': 'Submissions enter a pending list and go public once approved.',
        '当前未开放收录申请。': 'Submissions are currently closed.',
        '输入提交时的申请编号与网站地址，即可查看审核进度。': 'Enter your application ID and website URL to check review status.',
        '提交成功，申请编号 #': 'Submitted successfully, application #',
        '提交成功，审核通过后展示。': 'Submitted successfully. It will appear after approval.',
        '审核通过后展示。': 'It will appear after approval.',
        '提交失败，请稍后重试': 'Submission failed, please try again',
        '请输入搜索关键词': 'Please enter a search keyword',
        '搜索引擎地址配置不正确': 'Search engine URL is misconfigured',

        /* —— 导航管理 —— */
        '分类管理': 'Categories',
        '站点管理': 'Sites',
        '站点列表': 'Site List',
        '站点信息': 'Site Info',
        '新增分类': 'Add Category',
        '新增站点': 'Add Site',
        '编辑': 'Edit',
        '删除': 'Delete',
        '保存': 'Save',
        '保存分类': 'Save Category',
        '保存站点': 'Save Site',
        '保存定价': 'Save Pricing',
        '取消': 'Cancel',
        '分类名称': 'Category Name',
        '分类描述': 'Category Description',
        '图标 URL': 'Icon URL',
        '排序值': 'Order',
        '排序': 'Sort',
        '状态': 'Status',
        '全部状态': 'All Status',
        '启用': 'Enabled',
        '停用': 'Disabled',
        '操作': 'Actions',
        '暂无分类': 'No categories yet',
        '暂无符合条件的工具': 'No tools match your filters',
        '换个关键词试试，或清除筛选条件。': 'Try another keyword or clear filters.',
        '清除筛选': 'Clear Filters',
        '（停用）': ' (disabled)',
        '数据导入': 'Data Import',
        '一键更新': 'Quick Update',
        '同步预设数据': 'Sync Presets',
        '立即更新': 'Update Now',
        '立即同步': 'Sync Now',
        '付费位定价': 'Paid Slot Pricing',
        '付费标记': 'Paid Tag',
        '置顶到期': 'Pin Until',
        '置顶竞价分': 'Pin Bid Score',
        '为站点购买置顶或推广标记，获得更多曝光。到期自动下架。': 'Buy a pin or sponsored tag for more exposure. Auto-expires.',
        '站长可在自己的站点详情页购买推广位。这里设置各档位价格（留空=使用默认值）。': 'Site owners can buy promo slots on their detail page. Set tier prices here (blank = default).',
        '查看': 'View',
        '查看前台': 'View Frontend',
        '需要管理员权限': 'Admin permission required',
        '当前可抵扣 ¥': 'Current credit: ¥',
        '（可抵 ¥': '(credit ¥',
        '，当前': ', current ',
        '积分）': ' credits)',
        '积分抵 ¥1，最多抵订单金额一半': '1 credit = ¥1, up to half the order',
        '编辑资料': 'Edit Profile',
        '确认修改': 'Confirm Change',
        '修改密码': 'Change Password',
        '原密码': 'Current Password',
        '新密码': 'New Password',
        '确认新密码': 'Confirm New Password',
        '请输入您的新密码': 'Enter your new password',
        '请输入原密码': 'Enter current password',
        '请再次输入新密码': 'Re-enter new password',
        '至少8位，含大小写字母和数字': 'Min 8 chars, upper & lower case and digits',
        '用户名（不可修改）': 'Username (cannot be changed)',

        /* —— 登录注册 —— */
        '用户名/邮箱': 'Username / Email',
        '用户名': 'Username',
        '密码': 'Password',
        '邮箱': 'Email',
        '确认密码': 'Confirm Password',
        '请输入用户名或邮箱': 'Enter username or email',
        '请输入密码': 'Enter password',
        '请输入邮箱': 'Enter email',
        '请再次输入密码': 'Re-enter password',
        '3-20位字母数字': '3-20 letters or digits',
        '3-20位字母或数字': '3-20 letters or digits',
        '至少6位': 'Min 6 characters',
        '欢迎来到 ': 'Welcome to ',
        '登录成功': 'Logged in',
        '注册成功': 'Registered',
        '退出成功': 'Logged out',

        /* —— 用户页 / 社交遗留 —— */
        '导航用户': 'Nav User',
        '收录站点': 'Sites Listed',
        '公开动态': 'Public Posts',
        '加入时间': 'Joined',
        '加入': 'Joined',
        '用户不存在或尚未公开': 'User not found or not public',
        '还没有收录站点': 'No sites listed yet',
        '提交一个好工具，让更多人发现它。': 'Submit a great tool and let others discover it.',
        '的导航收录主页': "'s navigation homepage",
        ' 收录的站点': "'s sites",
        '个': '',
        '关注': 'Following',
        '粉丝': 'Followers',
        '动态': 'Posts',
        '动态统计': 'Activity',
        '全部动态': 'All Posts',
        '发布动态': 'New Post',
        '发布': 'Post',
        '分享新鲜事...': 'Share something...',
        '标题（选填）': 'Title (optional)',
        '选择分类': 'Select Category',
        '写评论...': 'Write a comment...',
        '发送': 'Send',
        '表情': 'Emoji',
        '取消定时': 'Cancel schedule',
        '定时发布': 'Schedule',
        '匿名发布': 'Post anonymously',
        '原创声明': 'Original',
        '添加图片': 'Add image',
        '添加视频': 'Add video',
        '添加位置': 'Add location',
        '@提及用户': 'Mention user',
        '输入消息...': 'Type a message...',
        '搜索动态内容...': 'Search posts...',
        '搜索圈子名称或简介...': 'Search circles...',
        '输入关键词搜索用户': 'Search users by keyword',
        '这个人很懒，什么都没留下~': 'This user is lazy and left nothing~',
        '一句话介绍自己（最多 20 字）': 'A short intro (max 20 chars)',
        '个性签名': 'Bio',
        '头像': 'Avatar',
        '更换头像': 'Change Avatar',
        '设置昵称': 'Set Nickname',
        '昵称': 'Nickname',
        '查看更多': 'View More',
        '加载更多': 'Load More',
        '加载中...': 'Loading...',
        '加载中…': 'Loading…',
        '没有更多了': 'No more',
        '暂无通知': 'No notifications',
        '全部已读': 'Mark all read',
        '关闭': 'Close',
        '更多': 'More',
        '是': 'Yes',
        '否': 'No',
        '公开': 'Public',
        '一': 'Mo',
        '二': 'Tu',
        '三': 'We',
        '四': 'Th',
        '五': 'Fr',
        '六': 'Sa',
        '日': 'Su',

        /* —— 圈子 —— */
        '创建圈子': 'Create Circle',
        '圈子名称（最多 7 字）': 'Circle name (max 7 chars)',
        '介绍一下这个圈子...': 'Describe this circle...',
        '圈': 'Circle',
        '圈主': 'Owner',
        '成员': 'Members',
        '成员预览': 'Member Preview',
        '可创建圈子': 'Can create circles',
        '自由加入': 'Open to join',
        '需审核': 'Approval required',
        '仅邀请': 'Invite only',
        '所有成员可发': 'All members can post',
        '仅管理员可发': 'Admins only',
        '仅圈主可发': 'Owner only',
        '受保护（内容仅成员）': 'Protected (members only)',
        '私密': 'Private',
        '自由': 'Open',
        '所有成员': 'All members',
        '加入后可见': 'Visible after joining',
        '当前等级': 'Current tier',
        '滚动加载更多': 'Scroll to load more',
        '加载失败：': 'Load failed: ',
        '未知错误': 'Unknown error',
        '发起新会话': 'New conversation',
        '选择一个会话开始聊天': 'Select a conversation to start chatting',
        '聊天': 'Chat',
        '话题': 'Topic',
        '点赞总数': 'Total Likes',
        '评论总数': 'Total Comments',
        '注册用户': 'Registered Users',

        /* —— 会员 / 积分 / 钱包 —— */
        '会员中心': 'Membership',
        '会员权益': 'Benefits',
        '我的会员订单': 'My Orders',
        '开通会员': 'Get Membership',
        '开通会员，解锁更高配额': 'Get membership to unlock higher limits',
        '确认开通': 'Confirm Upgrade',
        '普通用户': 'Free User',
        '账号能力': 'Account Limits',
        '每日可发动态': 'Daily posts',
        '查看余额、积分与会员权益，管理您的会员订单与流水。': 'View balance, credits and membership; manage orders and history.',
        '积分中心': 'Credits',
        '我的积分': 'My Credits',
        '积分': 'Credits',
        '积分任务': 'Credit Tasks',
        '积分流水': 'Credit History',
        '最近积分记录': 'Recent Credit Activity',
        '每日签到、完成任务赚取积分，让每一份活跃都有回报。': 'Earn credits via daily check-ins and tasks.',
        '今日签到': 'Daily Check-in',
        '本月签到': 'This Month',
        '连续签到': 'Streak',
        '今天已签到': 'Checked in today',
        '今天已签': 'Checked in',
        '今天还没签': 'Not checked in today',
        '签到 +': 'Check in +',
        '已签 ': 'Checked ',
        ' 天 / 本月 ': ' days / this month ',
        ' 分': ' pts',
        '钱包余额': 'Balance',
        '钱包流水': 'Transactions',
        '总支出': 'Total Spent',
        '总收入': 'Total Income',
        '累计获得': 'Total Earned',
        '累计消耗': 'Total Spent',
        '暂无订单': 'No orders',
        '应付': 'Payable',
        '原价': 'Original',
        '积分 = ¥1': 'Credits = ¥1',
        '用积分抵扣（最多抵': 'Use credits (up to',
        '在线充值暂未开放': 'Online top-up unavailable',
        '充值': 'Top Up',
        '当前未开放在线购买，如需访问请联系站点管理员。': 'Online purchase unavailable. Contact the site admin.',

        /* —— 推广中心 —— */
        '选择站点': 'Choose a Site',
        '购买曝光位': 'Buy Exposure',
        '曝光位': 'Exposure Slot',
        '购买': 'Buy',
        '支付': 'Pay',
        '订单': 'Order',
        'CPS 推广链接': 'CPS Referral Link',

        /* —— 应用 / 其他 —— */
        '应用中心': 'Apps',
        '站内应用': 'Site Apps',
        '应用列表': 'App List',
        '打开应用': 'Open App',
        '即将离开本站': 'Leaving this site',
        '即将离开本站 - woquan': 'Leaving this site - woquan',
        '你即将访问外部网站，请注意账号与财产安全。': 'You are about to visit an external site. Please protect your account and property.',
        '外链统一经过安全提示页，只有用户确认继续访问时才记录一次真实点击。': 'All external links pass a safety page; a click is counted only after confirmation.',
        '继续访问': 'Continue',
        '安全提示': 'Safety Notice',
        '安全跳转': 'Safe Redirect',
        '关于': 'About',
        '友情链接': 'Links',
        '帮助中心': 'Help',
        '反馈建议': 'Feedback',
        '了解更多': 'Learn More',
        '消息中心': 'Messages',
        '用户': 'User',
        '用户主页': 'User Profile',
        '用户排行': 'Top Users',
        '推荐关注': 'Suggested',
        '站点': 'Site',
        '分类': 'Category',
        '条': '',
        'woquan 用户': 'woquan user',
        '执行时间 0ms': 'Rendered in 0ms',
        '尚未': 'Not yet',
        '该站点资料需解锁后访问': 'This site requires unlocking to view',
        '重置密码': 'Reset Password',
        '版本 1.0.0 · woquan': 'Version 1.0.0 · woquan',
        '事实密度': 'Fact-dense',
        '多引擎搜索、事实密集型目录、收录审核与分类管理': 'Multi-engine search, fact-dense directory, review & category management',
        '直接复用我圈用户、会员、积分、钱包与后台，不引入独立账号或支付体系。': 'Reuses Woquan users, membership, credits, wallet and admin — no separate account or payment system.',
        '围绕同一套用户、会员与钱包体系扩展站点能力': 'Extends site capabilities on one unified user / membership / wallet system',
        '推荐真正好用、信息透明的工具与网站。本站不承诺收录，也没有付费插队。': 'Recommending genuinely useful, transparent tools. No guaranteed listing, no paid queue-jumping.',
        'Toolify 式规模页头、多引擎搜索与 TAAFT 式单列密集条目，兼顾发现效率与可扫读性。': 'Toolify-style header, multi-engine search and TAAFT-style dense list for fast discovery and scanning.',
        '简洁导航站': 'Clean Directory',
        '主题 daohangzhuti + 插件 daohangzhuti': 'Theme daohangzhuti + Plugin daohangzhuti',
        'daohangzhuti 插件 + daohangzhuti 主题': 'daohangzhuti plugin + daohangzhuti theme',
        '一行': 'One line',
        '例如：': 'e.g. ',
        '图片': 'Image',
        '视频': 'Video',
        '话题 - woquan': 'Topic - woquan',
        '置顶动态': 'Pinned Post',
        '置顶动态 - woquan': 'Pinned Post - woquan',
        'Powered by 我圈': 'Powered by Woquan',
        '面包屑': 'Breadcrumb',
        '正在加载…': 'Loading...',
        '加载失败，请稍后重试': 'Failed to load, please retry',
        '付费内容': 'Paid content',
        '目录与搜索': 'Directory & Search',
        '已安装': 'Installed',
        '导航工具': 'Navigation Tools',
        '上一张': 'Previous',
        '下一张': 'Next',
        '筛选状态': 'Filter status',
        '筛选申请状态': 'Filter application status',
        '申请站点': 'Apply for site',
        '站点数': 'Sites',
        '是（赞助）': 'Yes (Sponsored)',
        '是（前台显示付费墙）': 'Yes (Show paywall)',
        '开启后：列表显示「付费」标记，详情页与 /go 跳转页显示付费墙；当前未开放在线购买。': 'When enabled: lists show a Paid badge, detail and /go pages show a paywall; online purchase is not available.',
        'Emoji 图标': 'Emoji icon',
        '一句话介绍': 'One-line intro',
        '封面图 URL（可选）': 'Cover image URL (optional)',
        '创建': 'Create',
        '收起分类菜单': 'Collapse category menu',
        '收起/展开分类': 'Collapse / Expand categories',
        '站点与分类数据由 daohangzhuti 插件提供，所有写接口均进行服务端管理员鉴权。': 'Sites and categories are provided by the daohangzhuti plugin; all write APIs are server-side admin guarded.',
        '价格、适合谁、何时别用、免费额度与核实日期均由真实数据驱动，不展示虚假的评分或排名。': 'Pricing, best-for, not-for, free tier and verification date are all real data; no fake ratings or rankings.',
        '站点和分类保存在 daohangzhuti 插件自己的数据表中，卸载插件默认保留数据。': 'Sites and categories live in the daohangzhuti plugin tables; uninstall keeps data by default.',
        'woquan 是一个轻量级的社交系统，致力于为用户提供简洁、高效的沟通平台。': 'woquan is a lightweight social system for simple, efficient communication.',
        '连续签到 —': 'Daily check-in —',
        '再次输入新密码': 'Confirm new password',
        '例如：12': 'e.g. 12',
        '例如：技术分享圈': 'e.g. Tech Sharing Circle',
        '例如：每月 100 次': 'e.g. 100 / month',
        '例如：网址无法访问 / 与现有站点重复': 'e.g. site unreachable / duplicate',
        '例如：🤖': 'e.g. 🤖',
        '例如：Example AI': 'e.g. Example AI',
        '例如：需要整理研究资料的学生': 'e.g. students organizing research',
        '它解决什么问题？有什么核心特点？': 'What problem does it solve? Key features?',
        '例如：免费 / Pro $20 每月': 'e.g. Free / Pro $20 per month',
        '例如：免费版有少量额度': 'e.g. free tier has limited quota',
        '例如：不适合需要离线使用的场景': 'e.g. not for offline use',
        '例如：北京市朝阳区': 'e.g. Chaoyang, Beijing',
        '留空使用首字母头像': 'Leave blank to use initials avatar',
        '留空则跳转原始网址': 'Leave blank to redirect to original URL',
        '· 付费圈子可直接凭等级进入': '· Paid circles accessible by membership level',
        '· 专属头像框 + 青铜 / 白银 / 黄金会员标识，全站头像与昵称处展示': '· Exclusive avatar frame + Bronze / Silver / Gold badges shown site-wide',
        '请填写完整': 'Please complete all fields',
        '自己': 'You',
        '图片压缩失败': 'Image compression failed',
        '图片加载失败': 'Image load failed',
        '未知会话': 'Unknown conversation',
        '暂无消息': 'No messages',
        '已开启免打扰': 'Do Not Disturb on',
        '已置顶': 'Pinned',
        '请先选择一个会话': 'Please select a conversation first',
        '发送中...': 'Sending...',
        '发送成功': 'Sent',
        '刚刚': 'Just now',
        '已拉黑': 'Blocked',
        '拉黑': 'Block',
        '操作失败': 'Operation failed',
        '当前禁止点赞': 'Liking is disabled',
        '当前禁止评论': 'Commenting is disabled',
        '评论图片': 'Comment image',
        '删除成功': 'Deleted',
        '每日打卡': 'Daily check-in',
        '青铜会员': 'Bronze member',
        '白银会员': 'Silver member',
        '黄金会员': 'Gold member',
        '下单失败，请稍后重试': 'Order failed, please retry',
        '服务器未返回数据': 'No data from server',
        '服务器返回了非 JSON 数据': 'Server returned non-JSON data',
        '两次输入的密码不一致': 'Passwords do not match',
        '两次输入的新密码不一致': 'New passwords do not match',
        '已退出': 'Left',
        '昵称不能为空': 'Nickname is required',
        '这个人很懒，什么都没写~': 'This user is lazy and wrote nothing~',
        '保存成功': 'Saved',
        '密码修改成功，请重新登录': 'Password changed, please log in again',
        '上传后未得到头像 URL': 'No avatar URL returned',
        '上传后未得到封面 URL': 'No cover URL returned',
        '上传后未得到 URL': 'No URL returned',
        '视频不能超过30MB': 'Video cannot exceed 30MB',
        '视频不能超过100MB': 'Video cannot exceed 100MB',
        '图片不能超过5MB': 'Image cannot exceed 5MB',
        '上传中...': 'Uploading...',
        '上传成功': 'Uploaded',
        '上传失败': 'Upload failed',
        '上传超时': 'Upload timed out',
        '上传已取消': 'Upload cancelled',
        '封面更新成功': 'Cover updated',
        '登录已失效，请重新登录': 'Session expired, please log in again',
        '请先登录后再进行操作': 'Please log in first',
        '暂无数据': 'No data',
        '暂无会话，去用户主页发起私聊吧': 'No conversations yet, visit a profile to start a chat',
        '暂无会话': 'No conversations',
        '未找到该用户': 'User not found',
        '创建会话失败': 'Failed to create conversation',
        '发起私信失败': 'Failed to send message',
        '请输入要私信的用户名：': 'Enter username to message:',
        '取消置顶': 'Unpin',
        '置顶会话': 'Pin conversation',
        '关闭免打扰': 'Turn off Do Not Disturb',
        '开启免打扰': 'Turn on Do Not Disturb',
        '已取消置顶': 'Unpinned',
        '已关闭免打扰': 'Do Not Disturb off',
        '设置失败': 'Settings update failed',
        '已取消收藏': 'Removed from favorites',
        '关注成功': 'Followed',
        '已取消关注': 'Unfollowed',
        '关注列表': 'Following',
        '粉丝列表': 'Followers',
        '用户信息缺失': 'User info missing',
        '已解除拉黑': 'Unblocked',
        '确认将该用户加入黑名单？将自动解除双方关注关系。': 'Block this user? Mutual follows will be removed.',
        '已加入黑名单': 'Blocked',
        '正在回复 @': 'Replying to @',
        '回复 @': 'Reply to @',
        '点赞成功': 'Liked',
        '已取消点赞': 'Unliked',
        '回复评论...': 'Reply to comment...',
        '文章 ID 缺失，请刷新页面后重试': 'Post ID missing, refresh and retry',
        '评论成功': 'Comment posted',
        '查看全部点赞用户': 'View all likes',
        'AI评论家': 'AI Commentator',
        '更多操作': 'More actions',
        '系统版本过旧，暂不支持评论点赞': 'System too old for comment likes',
        '评论 ·': 'Comments ·',
        'woquan 动态': 'woquan posts',
        '打开分享面板失败：': 'Failed to open share panel:',
        '微博': 'Weibo',
        '邮件': 'Email',
        '微信': 'WeChat',
        '请使用微信扫一扫或手动复制链接分享': 'Scan with WeChat or copy the link',
        '链接已复制，快去微信粘贴分享吧！': 'Link copied, paste it in WeChat!',
        '链接已复制到剪贴板': 'Link copied',
        '文本已复制到剪贴板': 'Text copied',
        '复制失败，请手动复制': 'Copy failed, please copy manually',
        '确定要删除这条评论吗？删除后不可恢复。': 'Delete this comment? This cannot be undone.',
        '删除中...': 'Deleting...',
        '删除失败': 'Delete failed',
        '有人': 'Someone',
        '标为已读': 'Mark as read',
        '已全部标记为已读': 'All marked as read',
        '请填写标题': 'Please enter a title',
        '请选择分类': 'Please select a category',
        '发布成功': 'Published',
        '@提及功能已关闭': 'Mentions are disabled',
        '定位功能已关闭': 'Location is disabled',
        '正在获取位置...': 'Getting location...',
        '位置获取成功（IP定位）': 'Location found (IP)',
        'IP定位失败：': 'IP location failed:',
        '位置获取成功（GPS定位）': 'Location found (GPS)',
        '定位失败': 'Location failed',
        '您拒绝了定位权限': 'Location permission denied',
        '位置信息不可用': 'Location unavailable',
        '定位请求超时': 'Location request timed out',
        '请手动输入位置名称：': 'Please enter a location name:',
        '当前非 HTTPS 环境，浏览器定位不可用。': 'Browser location requires HTTPS.',
        '浏览器不支持自动定位。': 'Browser does not support geolocation.',
        '位置已设置：': 'Location set:',
        '当前禁止发布动态': 'Posting is disabled',
        '不支持的文件类型': 'Unsupported file type',
        '已达到最大附件数量': 'Attachment limit reached',
        '移除': 'Remove',
        '分享新鲜事… 支持 Markdown 语法': 'Share something... Markdown supported',
        '垃圾广告': 'Spam',
        '色情低俗': 'Pornography',
        '辱骂攻击': 'Abuse',
        '其他违规': 'Other violation',
        '补充说明（选填，最多500字）': 'Additional details (optional, 500 chars max)',
        '请选择举报原因': 'Please select a reason',
        '提交中...': 'Submitting...',
        '举报已提交': 'Report submitted',
        '提交举报': 'Submit report',
        '搜索中...': 'Searching...',
        '未找到相关用户': 'No users found',
        '评论最多': 'Most commented',
        '点赞最多': 'Most liked',
        '收藏最多': 'Most favorited',
        '没有更多结果了': 'No more results',
        '切换主题': 'Switch theme',
        '切换到日间模式': 'Switch to light mode',
        '切换到夜间模式': 'Switch to dark mode',
        '没有更多动态了': 'No more posts',
        '加载失败，点击重试': 'Failed to load, tap to retry',
        '问答': 'Q&A',
        '投票': 'Poll',
        '组队': 'Team',
        '打卡': 'Check-in',
        '查看详情 ›': 'View details ›',
        '回答': 'Answer',
        '写下你的回答…': 'Write your answer...',
        '已解决': 'Solved',
        '待解答': 'Unanswered',
        '可多选': 'Multiple choices',
        '已结束': 'Ended',
        '截止': 'Deadline',
        '已满员': 'Full',
        '退出': 'Leave',
        '还差': 'Need',
        '人数不限': 'No limit',
        '找人组队': 'Find teammates',
        '今日已打卡': 'Checked in today',
        '目标': 'Goal',
        '投票失败': 'Vote failed',
        '请先填写回答': 'Please write an answer first',
        '提交失败': 'Submit failed',
        '打卡失败': 'Check-in failed',
        '匿名': 'Anonymous',
        '动态图片': 'Post image',
        '视频已失效，无法播放': 'Video expired, cannot play',
        '附件': 'Attachment',
        '附件已失效，无法下载': 'Attachment expired, cannot download',
        '请登录后下载附件': 'Log in to download',
        '取消赞': 'Unlike',
        '赞': 'Like',
        '分享': 'Share',
        '专栏': 'Column',
        '单篇': 'Single post',
        '剩余内容需付费解锁': 'Remaining content requires payment',
        '解锁': 'Unlock',
        '全文': 'Full text',
        '处理中…': 'Processing...',
        '解锁成功': 'Unlocked',
        '解锁失败，请重试': 'Unlock failed, please retry',
        '动态不存在或已被删除': 'Post not found or deleted',
        '确定要删除这条动态吗？': 'Delete this post?',
        '该动态不在当前列表中': 'Post is not in this list',
        '* 请选择分类': '* Please select a category',
        '选择分类（可选）': 'Select category (optional)',
        '标题（必填）': 'Title (required)',
        '登录后查看更多精彩内容': 'Log in to see more',
        '暂无友情链接': 'No friend links',
        '上传失败：网络错误或跨域（CORS）被拦截。请检查对象存储控制台 CORS 配置是否允许本站域名': 'Upload failed: network error or CORS blocked. Check object storage CORS settings.',
        '响应：': 'Response:',
        '正在提交…': 'Submitting...',
        '定价已保存': 'Pricing saved',
        '已通过并上架': 'Approved and published',
        '确定删除这个站点？此操作不可撤销。': 'Delete this site? This cannot be undone.',
        '站点已删除': 'Site deleted',
        '确定删除这个空分类？': 'Delete this empty category?',
        '分类已删除': 'Category deleted',
        '站点已保存': 'Site saved',
        '分类已保存': 'Category saved',
        '查询中…': 'Checking...',
        '查询失败，请稍后重试': 'Lookup failed, please retry',
        '驳回原因：': 'Rejection reason:',
        '已上架，感谢你的推荐！': 'Published, thanks for recommending!',
        '充值配置加载失败，请稍后重试。': 'Recharge config failed, please retry.',
        '站长尚未开启在线充值，当前无法自助充值。': 'The site owner has not enabled online recharge.',
        '如需充值，请联系站长手动入账。': 'To recharge, contact the site owner.',
        '支付完成后余额自动到账。': 'Balance is credited after payment.',
        '充值金额需在': 'Recharge amount must be between',
        '元之间': 'and CNY',
        '生成二维码…': 'Generating QR code...',
        '未获取到支付二维码': 'No payment QR code returned',
        '支付宝': 'Alipay',
        '二维码组件未加载': 'QR component not loaded',
        '等待支付中': 'Awaiting payment',
        '立即充值': 'Recharge now',
        '支付成功，余额已到账': 'Payment successful, balance credited',
        '充值成功': 'Recharge successful',
        '充值成功，余额已到账': 'Recharge successful, balance credited',
        '等待支付…（': 'Awaiting payment (',
        '登录后即可为站点购买推广位。': 'Log in to buy promotion slots.',
        '推广位暂未开放': 'Promotion slots unavailable',
        '请联系站长配置定价。': 'Contact the site owner to set pricing.',
        '搜索站点名称或网址': 'Search site name or URL',
        '没有匹配的站点': 'No matching sites',
        '已选择：': 'Selected:',
        '站点列表加载失败，请重试': 'Site list failed, please retry',
        '暂无生效中的推广': 'No active promotions',
        '推广记录加载失败': 'Promotion history failed to load',
        '请先选择要推广的站点': 'Select a site to promote first',
        '请选择推广档位': 'Select a promotion plan',
        '下单中…': 'Placing order...',
        '可用积分': 'Available credits',
        '站点#': 'Site #',
        'qrcode-lib.js 未加载': 'qrcode-lib.js not loaded',
        '#导航工具': '#Navigation Tools',
        '展开 ▾': 'Expand ▾',
        '的粉丝': '\'s followers',
        '的关注': '\'s following',
        '·　汇率 $': '· Exchange rate $',
        '· 积分抵扣：每': '· Credits offset: each ',

    };

    /* —— 动态拼接模式：处理「数值 + 中文」等 SSR/JS 片段 —— */
    var PATTERNS = [
        /* —— 复合模式优先：先匹配长串，避免被通用「数字+单位」抢先替换 —— */
        { re: /提交成功，申请编号\s*#(\d+)/g, to: 'Submitted successfully, application #$1' },
        { re: /欢迎来到\s*([^\s<]+)/g, to: 'Welcome to $1' },
        { re: /执行时间\s*(\S+)/g, to: 'Rendered in $1' },
        { re: /积分\s*=\s*¥1/g, to: 'Credits = ¥1' },
        { re: /¥\s*(\d+)\s*每月/g, to: '¥$1 / month' },
        { re: /Lv(\d+)\s*会员\s*·\s*(\d+)\s*天/g, to: 'Lv$1 member · $2 days' },
        { re: /已签\s*(\d+)\s*天\s*\/\s*本月\s*(\d+)\s*分/g, to: 'Checked $1 days / $2 pts this month' },
        { re: /连续签到\s*(\d+)\s*天/g, to: '$1-day streak' },
        { re: /（今天已签，\+(\d+)）/g, to: '(checked today, +$1)' },
        { re: /（今天还没签）/g, to: '(not checked today)' },
        { re: /(\d{4}-\d{2})\s*加入/g, to: '$1 joined' },
        { re: /©\s*(\d{4})\s*简洁导航/g, to: '© $1 Clean Directory' },
        { re: /(\d+)\s*年\s*(\d+)\s*月/g, to: '$1/$2' },
        { re: /(\d+)\s*次访问/g, to: '$1 views' },
        { re: /(\d+)\s*个/g, to: '$1' },
        { re: /(\d+)\s*笔/g, to: '$1 records' },
        { re: /(\d+)\s*分/g, to: '$1 pts' },
        { re: /(\d+)\s*天/g, to: '$1 days' },
        { re: /(\d+)\s*成员/g, to: '$1 members' },
        { re: /(\d+)\s*动态/g, to: '$1 posts' },
        /* —— SSR「界面标签 + 用户数据」拼接节点：只翻标签，数据原样保留 —— */
        { re: /价格核对：/g, to: 'Price checked: ' },
        { re: /信息核实：/g, to: 'Verified: ' },
        { re: /适合：/g, to: 'Best for: ' },
        { re: /核实\s*(?=\d{4}-\d{2}-\d{2})/g, to: 'Verified ' },
        /* —— 2026-12-07 补充：动态拼接的时间/数量/状态串 —— */
        { re: /(\d+)\s*分钟前/g, to: '$1 min ago' },
        { re: /(\d+)\s*小时前/g, to: '$1 h ago' },
        { re: /(\d+)\s*天前/g, to: '$1 d ago' },
        { re: /(\d+)\s*人觉得很赞/g, to: '$1 found this helpful' },
        { re: /(\d+)\s*人/g, to: '$1 people' },
        { re: /粉丝\s*(\d+)/g, to: '$1 followers' },
        { re: /动态\s*(\d+)/g, to: '$1 posts' },
        { re: /连续签到\s*(\d+)\s*天/g, to: '$1-day streak' },
        { re: /内容不能超过\s*(\d+)\s*字/g, to: 'Content cannot exceed $1 chars' },
        { re: /最多只能上传\s*(\d+)\s*张/g, to: 'Up to $1 images' },
        { re: /最多只能上传\s*(\d+)\s*个/g, to: 'Up to $1 items' },
        { re: /头像文件不能超过\s*(\d+)MB/g, to: 'Avatar cannot exceed $1MB' },
        { re: /单张图片不能超过\s*(\d+)MB/g, to: 'Each image cannot exceed $1MB' },
        { re: /视频不能超过\s*(\d+)MB/g, to: 'Video cannot exceed $1MB' },
        { re: /图片不能超过\s*(\d+)MB/g, to: 'Image cannot exceed $1MB' },
        { re: /文件大小不能超过\s*(\d+)MB/g, to: 'File cannot exceed $1MB' },
        { re: /上传失败：HTTP\s*(\d+)/g, to: 'Upload failed: HTTP $1' },
        { re: /执行时间\s*(\d+)ms/g, to: 'Rendered in $1ms' },
        { re: /(\d+)\s*天/g, to: '$1 days' },
    ];

    /**
     * 后台可配文案：中文默认值 → settings.json 里的 _en 字段名。
     * 管理员改过值时，DOM 文本 ≠ 默认值，此时用「当前值是否等于某配置项的中文值」匹配，
     * 命中则改用对应 _en 值；未改过则走 DICT 默认值即可。
     */
    var THEME_TEXT_MAP = {
        'CURATED AI DIRECTORY': 'dyn_eyebrow_en',
        '让 AI 为你': 'dyn_title1_en',
        '一键提效': 'dyn_title2_en',
        '精选收录 · 持续更新 · 一个入口找到好用的 AI 工具': 'dyn_desc_en',
        '开始探索': 'dyn_btn1_en',
        '提交收录': 'dyn_btn2_en',
        '简洁导航': 'brand_name_en',
        '发现好用的工具与网站': 'hero_title_en',
        '精选收录，持续更新': 'hero_subtitle_en',
        '请输入用户名或邮箱': 'login_user_ph_en',
        '请输入密码': 'login_pwd_ph_en',
        '3-20位字母数字': 'reg_user_ph_en',
        '请输入邮箱': 'reg_email_ph_en',
        '至少6位': 'reg_pwd_ph_en',
        '请再次输入密码': 'reg_confirm_ph_en'
    };

    // 合并服务端注入的后台分类中英映射（自建分类名不在静态字典里，靠这里补齐）。
    // 服务端英文版已直出翻译，此处保证前端动态渲染（搜索/筛选等）的分类名也能翻译。
    (function mergeCategoryI18n() {
        var map = (typeof window !== 'undefined' && window.NAV_CAT_I18N) || {};
        if (!map || typeof map !== 'object') return;
        Object.keys(map).forEach(function (zh) {
            var en = map[zh];
            if (typeof zh === 'string' && typeof en === 'string' && zh.trim() !== '' && en.trim() !== '') {
                DICT[zh] = en;
            }
        });
    })();

    function themeOpt(key) {
        var o = (typeof window !== 'undefined' && window.__THEME_OPTIONS__) || {};
        var v = o[key];
        return (typeof v === 'string' && v.trim() !== '') ? v : null;
    }

    /** 精确翻译一段文本；命中字典或模式才替换。 */
    function translateRaw(raw) {
        if (!raw || !CJK.test(raw)) return raw;
        var lead = /^\s*/.exec(raw)[0];
        var trail = /\s*$/.exec(raw)[0];
        var key = raw.trim();
        // 剥离「· 」「•」「#」等前缀标点后再查字典（保留前缀原样输出）
        // # 供站点卡片上的分类标签（如 #对话助手）复用同一条分类名映射
        var prefix = '';
        var m = /^([·•#]+[\s]*)/.exec(key);
        if (m) { prefix = m[1]; key = key.slice(prefix.length).trim(); }
        // 优先：后台可配文案的英文版（管理员自定义值也能翻译）
        if (Object.prototype.hasOwnProperty.call(THEME_TEXT_MAP, key)) {
            var enVal = themeOpt(THEME_TEXT_MAP[key]);
            if (enVal !== null) return lead + prefix + enVal + trail;
        }
        if (Object.prototype.hasOwnProperty.call(DICT, key)) {
            return lead + prefix + DICT[key] + trail;
        }
        // 整节点未命中：走动态拼接模式（「N 次访问」等），绝不翻译用户数据
        var out = raw;
        for (var i = 0; i < PATTERNS.length; i++) {
            out = out.replace(PATTERNS[i].re, PATTERNS[i].to);
        }
        return out;
    }

    var textOriginal = new WeakMap();   // TextNode -> 原文
    var attrOriginal = new WeakMap();   // Element -> {name: 原文}
    var ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];
    var SKIP_TAGS = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEXTAREA: 1 };
    var observer = null;
    var applying = false;

    function walkText(root, fn) {
        if (!root || !root.ownerDocument) return;
        var doc = root.ownerDocument;
        var walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                if (!node.nodeValue || !CJK.test(node.nodeValue)) return NodeFilter.FILTER_REJECT;
                var p = node.parentElement;
                if (!p) return NodeFilter.FILTER_REJECT;
                // 跳过脚本/样式，避免翻译代码里的中文
                var q = p;
                while (q) {
                    if (SKIP_TAGS[q.tagName]) return NodeFilter.FILTER_REJECT;
                    if (q.hasAttribute && q.hasAttribute('data-i18n-skip')) return NodeFilter.FILTER_REJECT;
                    q = q.parentElement;
                }
                return NodeFilter.FILTER_ACCEPT;
            }
        });
        var n;
        while ((n = walker.nextNode())) fn(n);
    }

    function applyTo(node) {
        if (!textOriginal.has(node)) textOriginal.set(node, node.nodeValue);
        var out = translateRaw(node.nodeValue);
        if (out !== node.nodeValue) node.nodeValue = out;
    }

    function restoreText(node) {
        if (textOriginal.has(node)) node.nodeValue = textOriginal.get(node);
    }

    function applyAttrs(root) {
        if (!root || !root.querySelectorAll) return;
        var els = root.querySelectorAll('[' + ATTRS.join('],[') + ']');
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            var store = attrOriginal.get(el);
            if (!store) { store = {}; attrOriginal.set(el, store); }
            for (var j = 0; j < ATTRS.length; j++) {
                var a = ATTRS[j];
                if (!el.hasAttribute(a)) continue;
                var v = el.getAttribute(a);
                if (!CJK.test(v)) continue;
                if (!(a in store)) store[a] = v;
                var out = translateRaw(store[a]);
                if (out !== v) el.setAttribute(a, out);
            }
        }
    }

    function restoreAttrs(root) {
        if (!root || !root.querySelectorAll) return;
        var els = root.querySelectorAll('[' + ATTRS.join('],[') + ']');
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            var store = attrOriginal.get(el);
            if (!store) continue;
            for (var a in store) {
                if (Object.prototype.hasOwnProperty.call(store, a)) el.setAttribute(a, store[a]);
            }
        }
    }

    function applyRoot(root) {
        applying = true;
        walkText(root, applyTo);
        applyAttrs(root);
        applying = false;
    }

    function restoreRoot(root) {
        applying = true;
        walkText(root, restoreText);
        restoreAttrs(root);
        applying = false;
    }

    /* —— /en/ 独立路径：语言由 URL 决定，服务端已直出对应语言 HTML —— */
    function pageBase() {
        var b = window.HUBLOG_BASE_URL;
        return (typeof b === 'string' && b && b !== '/') ? b.replace(/\/$/, '') : '';
    }

    /** 把当前路径拆成 {prefix, rest}；prefix 含部署前缀与 /index.php（PATH_INFO 模式） */
    function splitPath(path) {
        var prefix = '';
        var base = pageBase();
        if (base && path.indexOf(base) === 0) { prefix = base; path = path.slice(base.length); }
        if (path.indexOf('/index.php') === 0) { prefix += '/index.php'; path = path.slice('/index.php'.length); }
        return { prefix: prefix, rest: path || '/' };
    }

    /** /en/ 页面？服务端已直出英文，客户端只翻译 JS 动态注入的中文。 */
    function isServerEn() {
        var s = splitPath(window.location.pathname || '/');
        return s.rest === '/en' || s.rest.indexOf('/en/') === 0;
    }

    /** 生成目标语言 URL（保留 query/hash），两种 URL 模式自动适配。 */
    function languageUrl(target) {
        var s = splitPath(window.location.pathname || '/');
        var isEn = s.rest === '/en' || s.rest.indexOf('/en/') === 0;
        var rest = s.rest;
        if (target === 'en' && !isEn) {
            rest = '/en' + (rest === '/' ? '/' : rest);
        } else if (target === 'zh' && isEn) {
            rest = rest === '/en' || rest === '/en/' ? '/' : rest.slice('/en'.length);
        }
        return s.prefix + rest + (window.location.search || '') + (window.location.hash || '');
    }

    function currentLang() {
        return isServerEn() ? 'en' : 'zh';
    }

    function persist(lang) {
        try { localStorage.setItem(LANG_KEY, lang); } catch (e) { /* 隐私模式忽略 */ }
        document.documentElement.setAttribute(DOC_ATTR, lang);
        document.documentElement.lang = (lang === 'en') ? 'en' : 'zh-CN';
    }

    function setLang(lang) {
        lang = (lang === 'en') ? 'en' : 'zh';
        if (lang === currentLang()) return;
        // /en/ 是独立 URL：切换走页面跳转，让服务端直出对应语言（SEO 关键）。
        window.location.href = languageUrl(lang);
    }

    function toggle() { setLang(currentLang() === 'en' ? 'zh' : 'en'); }

    /* —— 切换按钮：动态注入顶栏 .actions，真实 <a> 链接（爬虫可发现语言版本） —— */
    function updateSwitcher() {
        var btn = document.getElementById('nav-lang-switch');
        if (!btn) return;
        var en = currentLang() === 'en';
        btn.textContent = en ? '中' : 'EN';
        btn.setAttribute('title', en ? 'Switch to Chinese' : 'Switch to English');
        btn.setAttribute('aria-label', en ? 'Switch to Chinese' : 'Switch to English');
        btn.setAttribute('href', languageUrl(en ? 'zh' : 'en'));
        btn.setAttribute('hreflang', en ? 'zh-CN' : 'en');
        btn.classList.toggle('is-en', en);
    }

    function injectSwitcher() {
        if (document.getElementById('nav-lang-switch')) return;
        var anchors = [
            '.nav-topbar .actions',
            '.nav-topbar__links',
            '.nav-topbar',
            '.page-header',
            'body'
        ];
        var host = null;
        for (var i = 0; i < anchors.length; i++) {
            host = document.querySelector(anchors[i]);
            if (host) break;
        }
        if (!host) return;
        var btn = document.createElement('a');
        btn.id = 'nav-lang-switch';
        btn.className = 'nav-lang-switch';
        btn.setAttribute('aria-label', 'Switch language');
        btn.addEventListener('click', function (e) {
            e.preventDefault(); e.stopPropagation(); toggle();
        });
        host.appendChild(btn);
        updateSwitcher();
    }

    function initObserver() {
        if (typeof MutationObserver === 'undefined') return;
        observer = new MutationObserver(function (records) {
            if (applying) return;
            var en = currentLang() === 'en';
            if (!en) return;
            for (var i = 0; i < records.length; i++) {
                var r = records[i];
                for (var j = 0; j < r.addedNodes.length; j++) {
                    var n = r.addedNodes[j];
                    if (n.nodeType === 1) applyRoot(n);
                    else if (n.nodeType === 3 && CJK.test(n.nodeValue || '')) applyTo(n);
                }
                if (r.type === 'characterData' && r.target.nodeType === 3) {
                    applyTo(r.target);
                }
            }
        });
        observer.observe(document.body, { childList: true, subtree: true, characterData: true });
    }

    function boot() {
        if (!document.body) return;
        var en = isServerEn();
        if (en) {
            // 服务端已直出英文：不重复扫描静态 DOM，只同步状态。
            persist('en');
            // 内链留在英文版：PAGE_BASE / BASE_URL 注入 /en 前缀（API 基准不变）。
            if (typeof window.HUBLOG_PAGE_BASE === 'string') {
                var pb = window.HUBLOG_PAGE_BASE.replace(/\/$/, '');
                if (!/\/en$/.test(pb)) window.HUBLOG_PAGE_BASE = pb + '/en';
            }
        } else {
            persist('zh');
        }
        injectSwitcher();
        initObserver();
    }

    window.NavI18n = {
        t: function (s) { return currentLang() === 'en' ? translateRaw(s) : s; },
        setLang: setLang,
        toggle: toggle,
        getLang: currentLang,
        dict: DICT
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
