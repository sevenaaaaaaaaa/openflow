<?php
declare(strict_types=1);
/**
 * FamilyRegistry — 林下 Understory 家族注册表(v1,2026-11-29)
 *
 * 接口层事实源:12 件家族产品的层级/命名/入口类型/链接统一登记于此,
 * 当前消费方是 lib/MatrixTicket.php 的播种(消除硬编码清单的两处维护)。
 *
 * 方向背景(2026-11-29 决策,记录于 docs/FACTBASE-2026-11.md §1.8):OpenFlow 作为
 * 「基座 + 家族总控」,全部家族产品(含 UserLoop)在 OpenFlow 里以增强开关 + 入口的形式
 * 呈现;后台呈现层**尚未实现**,本注册表先行。基座打透与各产品深耕细分市场不冲突;
 * 拔掉任何一个,其余照常运行(矩阵原则,口径见 docs/NAMING.md)。
 *
 * 诚实边界(GTM §2「可以说/不能说」优先):
 *   - enhance_planned = 规划中的数据打通(情报回填、状态回流等),对外必须标「规划中」,
 *     不把远景写成现状。
 *
 * 字段:
 *   id             拉丁名小写(注册表主键;开放给 API/插件引用)
 *   zh / latin     品牌中文名 / 拉丁名(命名口径见 docs/NAMING.md)
 *   tier           entry(基座) | flow(进阶层 Flow 家族) | studio(工作台层 Studio)
 *   tagline        一句话(与 README 产品矩阵逐字同源)
 *   entry          self | sso(可短票互通进入) | download(桌面/扩展,下载进入) | link(经其他产品进入)
 *   sso_client     MatrixTicket 的 client_id;null = 不参与账号互通
 *   product/live/github/download  各入口链接(站内相对路径或绝对 URL;null = 无)
 *   enhance_planned 该产品接入后 OpenFlow 哪些能力被增强(规划中,逐条独立可砍)
 */

function family_registry(): array {
    static $reg = null;
    if ($reg !== null) return $reg;
    $G = 'https://github.com/sevenaaaaaaaaa/';
    $reg = [
        // ── 基座 ──
        ['id' => 'openflow', 'zh' => '开务', 'latin' => 'OpenFlow', 'tier' => 'entry',
         'tagline' => '内容、访客数据、自动触达、在线成交,一个人跑得完的增长系统',
         'entry' => 'self', 'sso_client' => null,
         'product' => '/product/openflow', 'live' => null, 'github' => $G . 'openflow', 'download' => null,
         'enhance_planned' => []],
        // ── 进阶层 · Flow 家族 ──
        ['id' => 'mflow', 'zh' => '风媒', 'latin' => 'MFlow', 'tier' => 'flow',
         'tagline' => 'AI 生成、多平台分发、轻触达;不换 CMS,不锁模型',
         'entry' => 'sso', 'sso_client' => 'mflow',
         'product' => '/product/mflow', 'live' => '/mflow/', 'github' => $G . 'mflow', 'download' => null,
         'enhance_planned' => ['AI 岗位草稿移交 MFlow 生产与多平台分发', '发布状态回流 OpenFlow 内容日历']],
        ['id' => 'websflow', 'zh' => '魔块', 'latin' => 'WebsFlow', 'tier' => 'flow',
         'tagline' => '面向投放的落地页工场:出页、上线、看数据、放量,当天闭环',
         'entry' => 'sso', 'sso_client' => 'websflow',
         'product' => '/product/webs-flow', 'live' => '/webflow/', 'github' => $G . 'websflow', 'download' => null,
         'enhance_planned' => ['落地页转化事件并入 OpenFlow 转化目标与归因']],
        ['id' => 'userloop', 'zh' => '触级', 'latin' => 'UserLoop', 'tier' => 'flow',
         'tagline' => '埋点、身份合并、分群,对接任何 MA 的全域数据中枢',
         'entry' => 'sso', 'sso_client' => 'userloop',
         'product' => '/product/userloop', 'live' => null, 'github' => $G . 'userloop', 'download' => null,
         'enhance_planned' => ['跨端身份合并与分群回流 OpenFlow 个性化与触达']],
        ['id' => 'inflow', 'zh' => '洞澜', 'latin' => 'inFlow', 'tier' => 'flow',
         'tagline' => '替你盯外部世界:趋势、舆情、竞品,每天给出情报',
         'entry' => 'sso', 'sso_client' => 'inflow',
         'product' => '/product/inflow', 'live' => null, 'github' => $G . 'inflow', 'download' => null,
         'enhance_planned' => ['趋势/竞品情报回填 OpenFlow 选题库与内容日历']],
        ['id' => 'payflow', 'zh' => '芭乐 Pay', 'latin' => 'PayFlow', 'tier' => 'flow',
         'tagline' => '一行代码嵌进任何页面:收款、订阅、老带新返佣',
         'entry' => 'sso', 'sso_client' => 'payflow',
         'product' => '/product/payflow', 'live' => null, 'github' => $G . 'payflow', 'download' => null,
         'enhance_planned' => ['PayFlow 订单/订阅并入经营驾驶舱与转化目标']],
        ['id' => 'learnflow', 'zh' => '林下学院', 'latin' => 'LearnFlow', 'tier' => 'flow',
         'tagline' => '上课、进度、测验、证书,课程交付一个后台管完',
         'entry' => 'sso', 'sso_client' => 'learnflow',
         'product' => '/product/learnflow', 'live' => null, 'github' => $G . 'learnflow', 'download' => null,
         'enhance_planned' => ['课程进度/证书与会员、订单、触达联动']],
        // ── 工作台层 · Studio ──
        ['id' => 'litmus', 'zh' => '鹿蕊', 'latin' => 'Litmus', 'tier' => 'studio',
         'tagline' => '知识 OS:人随手记、AI 帮你建,知识是磁盘上的普通 Markdown',
         // client_id 沿用历史值 thirdc:改名会作废已签发的 client_secret,故保留
         'entry' => 'sso', 'sso_client' => 'thirdc',
         'product' => '/product/litmus', 'live' => '/litmus/', 'github' => $G . 'litmus',
         'download' => 'https://github.com/sevenaaaaaaaaa/litmus/releases/latest',
         'enhance_planned' => ['知识库 Markdown 供稿 OpenFlow 内容日历与文章草稿']],
        ['id' => 'conflow', 'zh' => '成章', 'latin' => 'ConFlow', 'tier' => 'studio',
         'tagline' => '看完一条视频,得到可发布的文章和可放映的幻灯片(引擎已并入 Litmus)',
         'entry' => 'link', 'sso_client' => null,
         'product' => '/product/conflow', 'live' => '/litmus/', 'github' => $G . 'V2HTML', 'download' => null,
         'enhance_planned' => ['视频→文章/幻灯片加工产物直落 OpenFlow 草稿箱']],
        ['id' => 'liana', 'zh' => '松萝', 'latin' => 'Liana', 'tier' => 'studio',
         'tagline' => '隐私输入法:按键不离开设备,零遥测,P2P 端到端同步',
         'entry' => 'download', 'sso_client' => null,
         'product' => '/product/liana', 'live' => null, 'github' => $G . 'liana',
         'download' => 'https://github.com/sevenaaaaaaaaa/liana/releases/latest',
         'enhance_planned' => ['随手记经端到端同步沉淀进知识库(经 Litmus)']],
        ['id' => 'linkto', 'zh' => '林可兔', 'latin' => 'LinkTo', 'tier' => 'studio',
         'tagline' => '邮件工作台:AI 分类降噪、摘要起草,数据全在本地',
         'entry' => 'download', 'sso_client' => null,
         'product' => '/product/linkto', 'live' => null, 'github' => $G . 'linkto',
         'download' => 'https://github.com/sevenaaaaaaaaa/linkto/releases/latest',
         'enhance_planned' => ['邮件往来与 OpenFlow CRM 联系人互相呼应']],
        ['id' => 'zerozen', 'zh' => '零真', 'latin' => 'ZeroZen', 'tier' => 'studio',
         'tagline' => '浏览器扩展:本地规则拦广告和弹窗,规则管不到的交给 AI',
         'entry' => 'download', 'sso_client' => null,
         'product' => '/product/zerozen', 'live' => null, 'github' => $G . 'zerozen',
         'download' => 'https://github.com/sevenaaaaaaaaa/zerozen/releases/latest',
         'enhance_planned' => []],
    ];
    return $reg;
}

/** 取单个产品(按注册表 id) */
function family_product(string $id): ?array {
    foreach (family_registry() as $p) if ($p['id'] === $id) return $p;
    return null;
}

/** 按层级过滤(entry 基座单独渲染,这里通常取 flow / studio) */
function family_products_by_tier(string $tier): array {
    return array_values(array_filter(family_registry(), fn(array $p) => $p['tier'] === $tier));
}

/** 层级展示元数据(家族总控台分组标题用) */
function family_tier_meta(string $tier): array {
    return [
        'flow'   => ['label' => '进阶层 · Flow 家族', 'desc' => '单点更深:每件专注一个细分市场,单独跑、单独见效'],
        'studio' => ['label' => '工作台层 · Studio',  'desc' => '长在桌面上的知识/输入/邮件/浏览工具,下载即用'],
    ][$tier] ?? ['label' => $tier, 'desc' => ''];
}
