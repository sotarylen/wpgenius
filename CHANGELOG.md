# Changelog

所有重要变更都会记录在此文件中。

格式基于 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，版本号遵循 [Semantic Versioning](https://semver.org/lang/zh-CN/)。

## [Unreleased]

### 修复 (Fixed)

- **album-importer：目录名里没写发布日期不再挡住导入**。原先解析器把「没找到日期」计入 `warnings`，前端 `rowStatus()` 只要见到 `warnings` 非空就判为「Warnings / 需复核」，`isImportable()` 随即返回 false ⇒ 该行复选框被 `disabled`，连「Select only new」也勾不上（实测「新MYGIRL美媛馆+白金[4640p]1-86」整个文件夹 84 套全部卡死无法导入）。现在日期缺失改为结构化标记 `date_missing`（`W2P_Album_Name_Parser::parse()` 返回值新增该键），**不参与告警判定**；界面只在发布日期输入框留一个 `Optional` 占位提示，留空或手填都行。服务端 `apply_album_acf_fields()` 对空日期一直是跳过写入，不会落脏值；图片目标文件名用的是导入当天日期、不依赖 `album-pub`，所以空日期导入没有副作用。
- **album-importer：缺编号也不再挡住导入，且「发布日期 / 编号至少有一个」才作为排序依据**（2026-10-21 定）。原先「No serial number found.」同样进 `warnings` 把整行锁死，导致 `[KeLaGirls] 2018.01.06《学姐的黑丝》姜璐` 这种「有日期没编号」的图集也导不进。现在编号缺失对称地降级为结构化标记 `number_missing`（不进 `warnings`）；前端新增「排序依据」硬规则：`no_sort_key`（日期与编号**同时**缺失）才判 `nosort` 并禁用勾选框，其余软告警（工作室缺失、标题兜底、单独的日期/编号缺失）一律放行——既允许导入，又保证每本图集至少有一个可排序的字段。`rowStatus()` 不再用「warnings 非空＝不可勾」一刀切，改由 `isImportable()` 显式允许 `new/resume/warning` 可勾、`noimage/review/nosort` 禁用；默认勾选仍只勾 `new/resume`，软告警行留给用户手动确认。

- **album-importer：移动源目录前必须先校验导入完整性**（`finalize_album()`）。此前是无条件 `state=done` + 移进 `_已导入/`，实测出现「源目录 50 张、附件 50 个、正文只有 25 个 `<img>`」也照样移走；另有 76 篇附件数少于建篇时记录的源图数（`album-count`）同样被移走，源图一走就再也补不回来。现在收尾顺序为：**对齐正文 → 取封面 → 校验（源图集合 ⊆ 附件集合、每张图都在正文里）→ 通过才标记完成并移动**；不通过记 `state=incomplete`、源目录原地保留，重新扫描时该行显示 Resume 可续跑。
- **正文整批丢失的根治**（新增 `sync_content()`）。旧写法是「读正文 → 拼本批 25 行 → `wp_update_post()` 覆盖」，两个请求同时在飞时（客户端 240s 超时重发同一 offset）后到者拿旧基线整段覆盖，先到者那批就凭空消失 —— 全站 16 篇图集少的永远是**第一批** 25 张。现在：① `GET_LOCK` 串行化「读-改-写」（随连接释放，不会像 `add_option` 锁那样残留）；② 正文以**附件**为准反推，每批全量对齐，任何一批丢失都会在下一批自动补回；③ 写后回读复核，缺就如实上报。正文是纯 `<img>`（未被人工改过）时按 `menu_order` 重建以修正顺序，否则只追加、不删任何已有内容。
- **重复附件不再误判为缺图**（新增 `album_images()`）。同名 stem 分处两层目录会落到同一目标文件名，产生多条指向同一文件的附件；按附件行数对正文会把它们算成「正文缺图」，重建后还会让同一张图在页面出现两次。现按落盘文件去重后再比对。

### 新增 (Added)

- **`wp w2p album-audit`**：导入完整性体检。分三类报告——正文缺图（可自动修）、附件数少于 `album-count`（需重新导入/抓取）、正文图片多于附件（人工复核）。`--repair` 会改已发布文章，因此**必须**配 `--studio=<词条名>` 或 `--all` 明确范围。
- **`docs/verify-album-import-integrity.php`**：上述闸门的自检脚本（24 条断言，覆盖正常导入、正文丢失自愈、缺源图拦截、本批失败拦截），逻辑改坏会直接变红。
- 存量数据已按上述工具处理：46 篇「附件齐全但正文缺图」修复完成；76 篇「附件少于源图数」因源目录已被清理，本地无从补，保留报告待重新抓取。

- **CI 的 `phpcs` job 恢复绿灯（WordPress-Extra）**：该 job 上一次通过已是 2026-09-08，红是既有技术债、不是某次改动引入。按三类处理，不搞「关掉报警」：
  - **真修**：`LIKE` 通配符改走 `%s` + `esc_like()`（media-engine url-fixer）；`postmeta` 计数改 `%d` 占位符列表（不再字符串拼 ID）；`prepare()` 内联进查询调用，消掉 WPCS 追不到的 `$sql` 中转变量（actor-scanner）；去掉嵌套的 `prepare()`（smart-aui orphan-bind）；两处 `else { if }` 摊平为 `elseif`；`count()` 移出 `for` 判断条件；17 处 i18n 补 `translators` 注释。
  - **收敛而非豁免**：`actor-scanner` 的全局函数 `w2p_actor_detect_post()` 收敛为类方法 `detect_post()`（全站唯一调用方本就在类内）；3 个 0 字节的 `index.php` 补上哨兵内容。
  - **带理由豁免**：动态占位符列表（WP 的数组实参只接受「占位符个数 == 实参个数」，WPCS 静态看不穿）、由布尔开关选中的硬编码 SQL 片段、以及跑在核心 `wp_ajax_find_posts` 下游的表单读取（核心该处理函数首行即 `check_ajax_referer( 'find-posts' )`）。
- **`phpcs.xml.dist` 不再把 JS/CSS 当 PHP 扫描**：此前 `docs/verify-*.js` 被当作 PHP 解析，单独贡献了 91% 的报错（529 个 error）。

### 变更 (Changed)

- `phpcbf` 自动修正 33 个文件的代码格式（等号对齐、空格等），无逻辑改动。

### 移除 (Removed)

- **album-importer：整体移除「套图补齐（Fetch Missing Images）」功能**。该功能在 albums 编辑页挂一个侧栏元框按钮，把套图编号转发给 n8n webhook 取回 xiuren.biz 的图集 URL，再由前端把 `<img>` 追加进正文并回填 ACF 字段。现整体删除：`W2P_Album_Fetcher` 类、`w2p-album-fetch` 元框、`w2p_album_fetch_images` AJAX 动作、配套的 `album-fetcher.js` / `fetcher.css`，以及设置页的 `Fetch` 标签页（含 `album_fetch_webhook` / `album_fetch_prefix` 两项设置，下次保存设置页时随 `album_importer_tabs` 一并清空，无需手动改库）。顺带修掉一个既有 bug：`W2P_Album_Fetcher::setting()` 读的是 `w2p_settings` 顶层，而实际值嵌套在 `album_importer_tabs` 下，导致设置页里改 n8n webhook 地址与编号前缀从未生效过、一直在用硬编码默认值——bug 随代码一并消失。
- **album-importer：移除从未接线的源站采集实验代码**（`W2P_Album_Source` / `W2P_Album_Grabber` / `data/sources/xiuren.json`）。该链路从未被任何入口调用、从未发布过，删除不影响任何现有功能。

## [2.1.0] - 2026-10-03

### 新增 (Added)

- **Novel Manager 书籍统计（章节数 / 字数）**：新增 `W2P_Novel_Stats`，按 `related_novel_id` 聚合 chapter 并把结果回写到 novel 的 `count-chapters` / `count-words`（书籍字段组 `group_6045c262f41f5`）——
  - chapter 新增只读自定义字段 `word-count`（local field group `group_w2p_chapter_stats`），单章字数在看版可见且不可手改
  - 三种触发方式：chapter 保存/回收/删除/改挂时自动刷新（脏队列 + shutdown 统一汇总，避免批量导入逐章重算）、文档导入自然覆盖、后台「Statistics」页签手动校准
  - 后台「Statistics」页签：全站分批回填（游标深分页、进度条、日志、可中断续跑）、单本搜索重算、覆盖率概览
  - 每小时计划任务兜底刷新未完成的脏队列；模组停用时自动补跑并清理调度
- **Novel Manager 修复交互升级**：新增「按小说检索/预览/单本应用」流程 ——
  - 小说搜索（支持 ID 精准定位 + 标题模糊匹配，附章节数与完成状态）
  - 单书章节预览（防 OOM，不读取正文仅统计字数）与新老索引对比
  - 单本应用（支持前端微调章节 new_index / new_volume 后保存）
  - 未处理小说队列 + 分步自动修复（书粒度无状态循环，替代旧有状态批量扫描）
  - 一键重建章节索引端点（import/fix 双 nonce 白名单，供两个页签复用）
- **Novel Manager 单篇触发统计**：小说编辑页发布框新增「Recalculate Stats」入口 ——
  - 打开一本从未统计过的小说会自动算一次（`data-needs-sync` 标记），字段为空时不再需要跑去设置页
  - 按钮走 `recount_novel()`：先补这本书自己的章节字数缓存，再聚合回写，避免使用陈旧缓存算出偏小的字数
  - 小说保存（`save_post_novel`，优先级 99）亦会汇总一次，且排在 ACF 表单写库之后，防止表单里的空值把统计结果覆盖掉
  - 单本 AJAX 权限由「仅 manage_options」放宽到「能编辑这本书即可」
  - 结果由 JS 直接写回 ACF 的 count-chapters / count-words 输入框，无需刷新页面

- **Album Importer 图集导入模组（`album-importer`，新增）**：把本地磁盘上的套图目录批量导入为 `albums` 图集，走 **WordPress 标准入库管道**（`wp_insert_attachment` + `wp_generate_attachment_metadata`，绕开 smart-aui），使新导入的图集与站上存量 8473 篇的附件形态完全一致。
  - 三段式流程：浏览源目录 → 扫描并解析套图名（`W2P_Album_Name_Parser`）→ 分批导入（默认 5 张/批，适配 `php_wp` 仅 6 个 FPM 子进程的池容量）。
  - **幂等键 = 源图绝对路径**（`post_parent` + meta 联合查，入口第一步、早于任何磁盘/DB 写）：重跑同一批不产生重复附件；前端重发靠「源路径幂等 + 正文 `wp-image-{id}` 去重」双保险兜底。
  - 附件的 `menu_order` 写为篇内序号（0 起），保证封面与顺序确定；导入完成 `finalize_album()` 设封面、标记 `state=done`、移源目录到 `_已导入/`。
  - **批次 AJAX 参数一律 `w2p_` 前缀**（游标用 `w2p_offset`）：站上 us-core（Impreza）的 `US_Filter_Indexer` 挂在 `save_post` 上并无条件读全局 `$_POST['offset']`，用通用名会让每次 `wp_update_post()` 触发全站 35.6 万篇的过滤器索引重建（单批 32.7 万条 SQL、90s+、撞内存上限）。
  - **路径净化走 `sanitize_abs_path()` 而非 `sanitize_text_field()`**：后者会折叠连续空白，含双空格的目录名会被判为不可读；标识符（路径/文件名）不能套用面向人类文本的净化函数。

### 变更 (Changed)

- **Novel Manager Fixer 重构为「聚合根 + 权威计算」**：全面复用 W2P_Novel_Helper 权威算法（含「卷/部/回」「卷部集册」新规则），删除旧 scan_batch/execute_batch 有状态上下文循环；JS 统一扩至约 1300 行并移除旧扫描控件 ID。
- **chapter 字数批量写库改为拼批 SQL**：原来逐条 `update_post_meta` 实测 6.59 ms/条（30 万章 ≈ 34 分钟），改为「已存在行按 meta_id 批量 UPDATE + 不存在行批量 INSERT」后降到 0.077 ms/条（约 86 倍）。全站回填 Phase 1 估算从约 25 分钟降到约 3 分钟。
- **书籍聚合查询重新定型**：`meta_value` 是 LONGTEXT，原先按整型比较导致索引失效；改为字符串比较并 `STRAIGHT_JOIN` 从 postmeta 驱动。单本聚合 1.93 s → 0.18 ms。
- **架构图重绘**：docs/wpgenius-architecture.html 节点 15→16，Novel Manager 独立上主图并标注 ACF / novel+chapter CPT 依赖；Archify showcase 9/9 校验 + 四视口视觉检查通过（5 处源码证据均核实行号）。

### 修复 (Fixed)

- **Lightbox「设为封面」被文章保存覆盖（Frontend-Enhancement × Smart AUI）**：前台 Lightbox 的 "Set Featured" 按钮用 `set_post_thumbnail()` 设的封面，会在下一次文章更新时被 Smart AUI 的 `auto_set_featured_image`（挂在 `save_post@20`）覆盖回正文第一张图 —— 因为该函数只比较「找到的图 ≠ 当前封面」就重设，**完全没考虑文章是否已经手动设过封面**。修法是在函数入口加一行 `has_post_thumbnail()` 守卫：**文章已有封面则直接返回**。
  - 守卫加在 5 个调用方（`save_post` 钩子 + 3 处 AJAX + 模块壳方法）共享的函数内部，一次修复覆盖全部路径；album-importer / novel-manager 走 `set_post_thumbnail` 直接设封面、post-duplicator 在复制瞬间封面仍为空，均不经此守卫，行为不变。
  - 后台「Remove featured image」清空封面后，自动补第一张图的原行为保留。
  - 经 A/B 验证：去掉守卫时封面确实被覆盖（复现 bug），装上后保持不变；phpcs / php -l 通过。

- **图片瀑布流顺序错乱（前端增强 · Lightbox · Enable Masonry Layout）**：原实现把连续图片包进 `columns: N` 的 CSS 多列容器，而多列布局是**列优先**填充 —— 6 张图会被均衡切成「列1=1,2｜列2=3,4｜列3=5,6」，视觉顺序变成 1,3,5 / 2,4,6，而不是期望的 1,2,3 / 4,5,6。填充方向是多列布局的固有语义，改列数、改间距都修正不了，因此换为实现「最短列优先」：
  - 新增 `assets/js/masonry.js`（约 40 行，无依赖）：按 DOM 顺序把每张图放进当前最矮的列，顶行即 1,2,3，且横竖图混排不留行内空白
  - `class-masonry-handler.php` 改为输出 `--w2p-cols` 内联 CSS 变量（不再写死 `columns`）；`masonry.css` 在 JS 接管前保留多列作为无 JS 降级，JS 生效后（`data-masonry="on"`）切换为绝对定位
  - 窄屏自动减列：可用宽度不足 180px/列时自动减少列数（容器 500px → 2 列，350px → 1 列）
  - 图片异步加载完成后自动重排一次，窗口缩放 150ms 防抖后重排
  - 原生 CSS `grid-template-rows: masonry` 实测在 Chrome 154 全部返回 `false`（`lanes` / `grid-lanes` / `item-pack` 亦然），caniuse 显示仅 Safari 26.4+ 稳定支持，故不能作为方案
  - 新增 `docs/masonry-layout-check.html`：内置 10 项断言的自检页，双击即可运行，布局回归时直接变红

- **统计概览慢查询泄漏到全后台**：`W2P_Novel_Stats::get_overview()`（30 万章聚合）原本随 `options.php` 在每个后台请求（含 Dashboard）被 include 时即时执行，Query Monitor 报 4 条慢查询。改为三层收敛：① `tab-stats.php` 增加页面门禁，非 `wp-genius-settings` 页一律输出空字符串、零 SQL；② 设置页上概览改为占位骨架（`—`），不再随页面渲染实时计算；③ 新增 `w2p_novel_stats_overview` AJAX 端点 + JS 懒加载，统计 Tab 第一次真正可见时才拉取一次，回填按钮开跑前先确保 totals 就绪。

- **postmeta 上的 `meta_value = %d` 索引失效**：`get_novel_chapter_ids()` / `count_novel_chapters()`（级联删除与删除弹窗计数依赖）改用字符串比较，实测 1.6 s → 1.6 ms。
- **数据完整性**（Ponytail 强制审核闭环产出）：
  - save_novel_chapters_custom 空 new_index 不再覆盖已有章节索引（与 new_volume 守卫对称）
  - fix_single_novel 无章节时不再误标「已完成」，避免数据缺失的小说被永久跳过
  - 自定义章节写入前校验 post_type === 'chapter'，补回旧 execute_batch 的归属检查
- 级联删除弹窗样式随 enqueue 覆盖 edit-novel 屏一并修正（上一版本遗留的裸奔问题）。

### 工程 (Engineering)

- PHP lint / phpcs（WPCS）全部通过；JS node --check 通过；phpcbf 自动修复对齐。
- masonry 布局改动经 headless Chrome 实测：600px 容器顶行 3 张、500px 2 张、350px 1 张，坐标与手算逐像素吻合；无 JS 时确认降级为多列（容器高 408px，而非竖排堆叠的 1092px）。
- **项目规则强化：四步强制交付流程**（`.agent/rules/wpgenius-rules.md`）—— 把原有"前置审查 + 后置评估"骨架补成可执行闭环：`① Ponytail 前置审查（审查子代理 Reviewer） → ② 执行改动 → ③ QA 子代理校验（编码 + 执行结果双维度） → ④ 交付`。明确子代理启动方式（`Agent` + `general-purpose`，只读为提示词级约束）、QA 输入三要素（文件路径 + 校验命令 + 需求原文）、PASS/FAIL 产出格式与 FAIL 回环重跑；补齐 Ponytail 输出格式与"不许偷懒"清单；新增纯问答 / 单行微改等豁免条款。规则收敛为**单一权威源**，`AGENTS.md` / `CLAUDE.md` 降为指针，避免两套规则互相矛盾。

- **仓库瘦身 · 忽略规则整理**：审查全项目后把两个不该入库的大文件移出版本控制 ——
  - `composer.phar`（3.6 MB，依赖管理器二进制）→ 用系统 / CI（`setup-php`）提供的 composer，代码零引用；
  - `includes/modules/actor-scanner/data/gfriends-index.json`（22 MB）→ 运行时缓存，由 gfriends Filetree 下载后规范化生成（`class-gfriends-client.php`），代码已处理文件缺失（走空数组、不 fatal），可从后台强制刷新重建。
  - 两者写入 `.gitignore` 并 `git rm --cached`：**磁盘文件保留**，只是不再跟踪。
  - 另将含明文数据库凭据的一次性运维手册 `w2p-cleanup-rollback.md`、翻译模板备份 `*.pot~` 加入忽略。
  - ⚠️ 注意：本次只是「不再跟踪」，历史提交里的对象仍在 —— 要真正缩小仓库体积需重写历史（`git filter-repo`），因属破坏性操作未执行。

- **版本号体系归位为 SemVer**：`2.0.20260903`（主版本.年.日期）→ `2.1.0`，与 CHANGELOG 既有 `[1.2.0]` / Keep a Changelog 约定统一。同步更新 `wp-genius.php`（Version 头 + `W2P_VERSION` 常量）、`readme.txt`（Stable tag）、`package.json`、`README.md` 徽章共 5 处。

## [2.0.20260903] - 2026-09-03

### 新增 (Added)

- **Novel Manager（小说管理）整体重写**：新增 `W2P_Novel_Importer`（DOCX/TXT 批量导入、两阶段预览微调、断点续传）、`W2P_Novel_Fixer`（章节索引重构、分卷自动识别）、`W2P_Novel_Helper`（中文数字/分卷/章节号解析工具），统一前端脚本 `novel-manager.js`。
- **Smart AUI**：新增文章外链媒体筛选与批量移动；扫描日志集成进度模态框；线程图片预览（no-referrer）；编辑器/批量编辑进度弹窗恢复。
- **Actor Scanner（演员扫描）**：新增完整模块 —— gfriends 索引同步、演员匹配（`W2P_Actor_Matcher`）、批量检测与同步（`W2P_Actor_Sync`）、CLI 工具（`W2P_Actor_Scanner_CLI`），及针对 ACF 与 `humans` 分类法的防御性依赖检查。
- **Media Engine**：内容 URL 与格式修复器（MinIO WebP 探测）、批量工作流整合（共享控制台/日志/前置安全检查）、残留媒体审计。

### 变更 (Changed)

- **Novel Manager 精简重构**：移除旧版 `class-fix-chapter-index.php` / `class-word-to-posts.php` / `class-docx-importer.php` / `class-upload-handler.php` 与两套旧 JS（净删约 2100 行），收敛为 Importer / Fixer / Helper 三件套；TXT 与 DOCX 解析共享章节切分状态机；级联删除弹窗从 PHP 内联迁移至统一 JS 并按需注入。
- **Smart AUI**：设置页合并为 2 个标签页；根目录 PHP/视图文件移入 `includes/` 与 `views/`；ImageProcessor 直接继承扩展（消除 ReflectionClass）；CSS 复用 `core.css` 组件变量（-148 行）。
- **模块瘦身（God class 拆分）**：accelerate 989→247、smart-aui 1312→416、ai-engine 770→400、auto-publish 600→242、word-to-post 727→486 行；frontend-enhancement 资源入队方法 152→23 行。
- **System Health**：自绘 tab 迁移至 CSF tabbed 原生选项卡。
- **CMS Migrator**：移除已弃用模块及关联代码。

### 性能 (Performance)

- Smart AUI 外链筛选：全文扫描改为两阶段覆盖索引查询 + transient 缓存；批处理改为单批插入 + 内存缓存 + 降低批上限。
- Media Engine：批次容量失控修复（20→42/80 膨胀）。

### 修复 (Fixed)

- 安全：移除全局 `sslverify` 绕过并封装 ImageDownloader 请求参数；AJAX 处理器强制对象级权限校验；统一 i18n textdomain 至 `wp-genius`。
- 稳定性：Media Engine admin-ajax 502 根治（QM header 输出禁用 + 前端批次重试容错）、`clean_post_cache` 改 `wp_cache_delete` 精准失效、原子锁 + Throwable + 幂等语义、失败附件防死循环；移除未定义的 `ajax_scanner` 死代码方法。
- 其他：小说列表页级联删除弹窗样式丢失修复（enqueue 覆盖 edit-novel 屏）；移除已删除 `display_admin_notices()` 后遗留的僵尸 transient 写入（`w2p_admin_settings_errors`）。

### 工程 (Engineering)

- GitHub Actions CI 质量门禁；目录 `index.php` 哨兵 + ABSPATH 守卫补齐；`W2P_VERSION` 常量统一版本号；激活/停用生命周期（G2/G3）+ 自定义表 schema 版本控制（`w2p_db_version`）；WP.org 兼容 `readme.txt`。
- 新增项目级 `ponytail` 技能与强制审核员工作流（`.agent/rules/wpgenius-rules.md`）。
- 新增 `docs/wpgenius-architecture.html` 高层架构图（Archify showcase，9/9 视觉校验通过）。

## [1.2.0] - 2025-12

安全加固与架构重构（详见 readme.txt / 上一版本记录）。

[Unreleased]: https://github.com/sotarylen/wpgenius/compare/v2.1.0...HEAD
[2.1.0]: https://github.com/sotarylen/wpgenius/compare/v2.0.20260903...v2.1.0
[2.0.20260903]: https://github.com/sotarylen/wpgenius/compare/bdea482...a6c4011
