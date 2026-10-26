# album-importer 现状清单

> 生成时间：2026-10-02 20:5x ｜ 生成原因：老雷要求「先停下别改，给我一份现状清单」
> 本文件只陈述事实与账目，不含任何改动建议的承诺。

---

## 一、一句话结论

功能是通的，**但我在实现路径上绕了几个不该绕的弯**，而且五轮下来是「打补丁式推进」——每一步单看有理由，合起来就是没有退一步看整体。下面是完整账目。

---

## 二、五轮都改了什么

| 轮次 | 起因 | 改了什么 |
|---|---|---|
| 1 | 你最初的需求 | 新建 `album-importer` 模组：扫目录 → 解析目录名 → 待导入列表 → 建 `albums` + 图片入媒体库 |
| 2 | 你说「我选择哪个就是哪个」 | 把「设置页配一个固定扫描根」改成**目录下钻选择**；加层级自动判断；浏览根硬编码为 `/mnt/pictures` |
| 3 | 你说标签要能删、工作室要能编辑、日期要带点 | 模特标签加 `×`；工作室改成可编辑（带既有词条候选）；日期显示 `2019.12.20`／底库存 `20191220` |
| 4 | 你实测的 7 条反馈 | 提速、源图移入 `_已导入/`、补封面、模特「识别到就建」、加停止按钮、改进度口径、丢弃按钮、文件名加日期 |
| 5 | 你反馈「全显示失败」 | 查明是 FPM 池被打满（我第 4 轮开并发造成的）→ 退回单路；并按你的建议**把管道改成复用 smart-aui 抓图** |

---

## 三、现在的真实状态（实测数据，非估计）

### 数据库

| 项 | 数值 |
|---|---|
| 本模组导入的图集 | **107** 篇 |
| 其中未收尾（state ≠ done） | **1** 篇 |
| 有封面 | **107** 篇 |
| 源图已归档移动（`_已导入/`） | **1** 次 |
| 导入的图片总数 | **7061** 张 |
| 其中没有缩略图的附件 | **5** 张 |

> 注：7061 张里绝大多数**是有缩略图的**——那是我第 1～4 轮的旧管道产物。第 5 轮换成 smart-aui 后新导入的才没有缩略图（它刻意跳过缩略图生成）。

### 磁盘

| 项 | 状态 |
|---|---|
| `wp-content/uploads/albums/w2p-*`（我建的暂存目录） | **残留 1 个** ← 中断遗留，我的收尾没兜住 |
| 源目录里的 `_已导入/` | **1 个**：`Processing/YouWu尤物馆[8500p]174套/_已导入` |

### 代码与环境

| 项 | 状态 |
|---|---|
| `wpgenius` 的改动 | **只新增** `includes/modules/album-importer/`，**没有修改任何既有文件** |
| 模组规模 | 17 个文件；核心 `class-album-importer.php` **1614 行**、`album-importer.js` **974 行** |
| 环境改动 | `docker-compose.yml` 只多 1 行挂载（`:ro` 已改为可写） |
| 备份 | `docker-compose.yml.bak-pictures-20261002101318`（加挂载前）、`.bak-rwmount-20261002194534`（改可写前） |

---

## 四、我人为绕的弯（认账）

**① 中转目录：把源图先拷进 `uploads/albums/w2p-<id>/` 再让 smart-aui 读进去**
- 为什么这么写：smart-aui 的本地直读判断在源码里**写死了 6 处** `strpos($url, '/wp-content/uploads/albums/')`，URL 不落在那个路径下它就一律走 HTTP 抓取；而 `/mnt/pictures` 没有 HTTP 地址。
- **弯在哪**：源图本来就在本地，我却让同一份数据**搬了两次**（源 → 暂存 → 媒体库）。而且我**没照它现有的命名**（站上 5151 个现成目录是 `albums/<编号>/webp/`），自己发明了 `w2p-<id>/`。

**② 文件名日期后缀我自己也加了一遍**
- smart-aui 按 `%filename%-%post_date%` 自己会加，我又加了一遍，实测撞成 `a-1-2026-10-02-2026-10-02.webp`。已删掉自建的那段。

**③ 封面我自己 `set_post_thumbnail`，而 smart-aui 本来有 `auto_set_featured_image`**
- 你在反馈里就点出来了。它的问题是**在 AJAX 上下文里钩子会提前 return**，所以不能只靠"更新文章自动生效"，必须显式调——但这是可以做到的。

**④ 第 4 轮开并发是明确的判断失误**
- 我读配置时已经看到 `pm.max_children = 6` 和那条 OOM 告警注释，仍然开了 2 路并发，直接导致池子被打满、你看到"每行都失败"。

**⑤ 进度游标（`META_OFFSET`）我从头到尾没做完整**
- 它是用来做中断续跑的，但没有覆盖「中断后暂存残留」这条路径 —— 这就是磁盘上那个残留目录的来源。

---

## 五、回滚路径（三种粒度，都干净）

| 粒度 | 做法 | 影响 |
|---|---|---|
| **只退交互/某轮改动** | 逐项改回去（比如把管道切回「直读直写」） | 保留模块与已导入数据 |
| **退整个功能** | **删除 `includes/modules/album-importer/` 整个目录** | 模组消失，**其它文件一个都没动过**，站点不受影响 |
| **连环境一起退** | 上面的 ＋ 删掉 `docker-compose.yml` 里那 1 行挂载（或换回 `.bak-rwmount-20261002194534`），重建 php 容器 | 挂载恢复只读 |

**已导入的数据**：107 篇图集 + 7061 张图，可以用模块自带的「丢弃」按钮逐条清，也可以我写一次性脚本批量回收（会连 MinIO 上的对象一起删）。

---

## 六、待你定的三件事（我不擅自动手）

1. **图片管道走哪条** —— ① 回退到「源图读一次、直接落媒体库」（一次拷贝、有缩略图、自动卸载，约 1s/张）；② 保留 smart-aui 抓图（快、但不生成缩略图也不自动卸载），只把中转目录命名改成跟 n8n 一致的 `albums/<编号>/webp/`。
2. **眼下这 1 个残留暂存目录 + 1 篇未收尾** —— 要不要我清掉/补齐。
3. **模块的整体去留** —— 如果你觉得这轮把复杂度推得太高，删掉整个目录即可回到零影响状态；源图我一张都没删过（只移动过一次，在 `YouWu尤物馆[8500p]174套/_已导入` 下）。

---

## 附：我这边没有动过的东西（明确声明）

- 站上**既有 8473 篇图集**：我没有修改过任何一篇的内容、字段或词条关联。
- 你的**源图片文件**：只发生过 1 次移动（`YouWu尤物馆[8500p]174套` 下的某一套，移进了同级的 `_已导入/`），**从未删除过任何文件**。
- **其它插件/主题**：代码上零改动（`git status` 只有新增目录）。

---

## 七、L2 落地与本轮修复（2026-10-02 晚）

> 上面第六节的三问已定：**①走标准入库路径（L2）**；②残留与未收尾那篇**不动**；
> ③模块保留。本节记录落地后再修掉的东西。

### 7.1 L2 是什么

把图片管道从「复用 smart-aui 抓图」换回 **WP 标准入库**：
`copy()` → `wp_insert_attachment()` → `wp_generate_attachment_metadata()`。
理由：smart-aui 的 `add_to_media_library()` **刻意跳过** `wp_generate_attachment_metadata()`，
而 advmo 的自动卸载只挂在这个 filter 上 —— 跳过它既没有缩略图、也永远不会卸载到 MinIO，
与站上既有图集形态不符（实测：1,095,832 个附件里 240,247 个带 `-scaled`，标准路径的产物）。

### 7.2 修掉的三条根因

| # | 症状 | 根因 | 修法 |
|---|---|---|---|
| **A** | 第二/三批**重复内容** | 幂等键用**目标文件名**。它要过 `wp_unique_filename()`，而后者读磁盘现状 —— 重跑时上一轮文件还在，返回 `xxx-1.webp`，键就变了、查不中 → 重复入库。实测重现出同一张图三份：`a-1-…`、`a-1-…-1`、`a-1-…-1-1` | 幂等键改为**源图绝对路径**（`META_SRC_FILE`），与磁盘状态无关；写入时机提前到生成缩略图之前 |
| **B** | 排序/封面**不确定** | `import_one_image()` 没写 `menu_order`，全部为 0 → `orderby=menu_order` 退化成 MySQL 隐式顺序 | 写入篇内绝对序号（`$offset + $i`）。已查证站点既有 8473 篇的约定就是 **0 起递增** |
| **C** | UI **卡死** | jQuery `$.ajax` **默认不超时**；FPM 子进程被占满时请求挂在池里，前端永久停在 importing（导航被冻结） | 批次请求加 240s 客户端超时 + 退避重试（服务端已幂等，重发安全） |

附带清掉：`module.php` 里每批调一次的 `wp_cache_flush()`。
它是 `flushDB`，会打掉**整个共享 Redis**（波及其它后台请求）；而且一批图要跑 30~40s，
期间 Redis 连接被判闲置，这里正好是那之后的第一次缓存操作 → 每批稳定踩中
`RedisException: read error on connection`。请求末尾本来就会随进程回收，无需手清。

### 7.3 验证（三档）

> ⚠️ 本节用的自检脚本 `tests/run-import-check.php` 已于 2026-10-03 从代码库移除（见 8.8），下表为当时的留档结果。

| 档位 | 命令 | 结果 |
|---|---|---|
| 默认（已修） | `wp eval-file .../tests/run-import-check.php` | **77 / 77 PASS** |
| 已禁用（临时装回旧逻辑） | 同上 | **9 FAIL**，重复如实复现（`before 1 → after 2`，三份同名图） |
| 已还原 | 同上 | **77 / 77 PASS** |

`phpcs --standard=phpcs.xml.dist includes/modules/album-importer/` → **0 errors, 0 warnings**。

### 7.4 自检为什么上次没抓到

旧自检的幂等断言**是空转的**：整篇导完后源目录已被移进 `_已导入/`，
再调 `import_image_batch()` 会走「源目录不存在 → 早退收尾」那条捷径，一次入库都没跑。
现在改成**趁源目录还在**时重发同一批，并新增一条针对性断言：
人为在磁盘上放同名文件制造 `wp_unique_filename()` 碰撞，验证幂等键不受其影响。

### 7.5 未解决 / 留给下一轮

- **单张耗时**：实测 4.5MB 的 GIF 走完标准路径 **1750ms**（该图只生成 2 个尺寸）。
  真图更大 → 一批 5 张 30~40s。这是**真实工作量**（缩略图编码 + MinIO 上传），不是重试风暴。
  可选杠杆（本轮**未**动，需你拍板）：导入期间临时关掉 `big_image_size_threshold`，
  省掉大图那次整幅重编码，代价是新导入与站上 22% 的 `-scaled` 形态不一致。
- **进度条细粒度 + ETA**：`import_image_batch()` 已返回 `timing.elapsed_ms` / `per_image_ms`，UI 直接用即可。
- **存量 7061 张补齐**：按你的决定不做。

### 7.6 动过的文件

| 文件 | 改动 |
|---|---|
| `includes/class-album-importer.php` | 新增 `META_SRC_FILE`；`find_existing_attachment()` → `find_attachment_by_source()`；`import_one_image()` 重写（幂等键前置 + `menu_order`）；`import_image_batch()` 传序号；`finalize_album()` 兜底排序 |
| `module.php` | 移除 `wp_cache_flush()`；新增 `importTimeout` 文案 |
| `assets/js/album-importer.js` | `request()` 支持超时；批次请求 240s 超时 + 退避重试；`BATCH_RETRY` 1→2 |
| `tests/run-import-check.php`（**已移除**） | 幂等断言改为「趁源目录还在」；新增文件名碰撞、`menu_order`、源路径键三条断言 |

---

## 八、导入速度为什么是半小时（2026-10-03）

### 8.1 结论先讲

**不是图片处理慢，是参数名撞车。** 每批 5 张图真正的工作量只有 5~14s，
但第 2 批起每批会额外背上一场**全站重建索引**，53 万条 SQL、PHP 堆撞 **256M** 上限直接 fatal。
~100 张图 = 21 批，所以是「第一批正常，之后每批 60~95s」→ 半小时。

> **修正第七节 7.5 的判断。** 那里写「一批 5 张 30~40s 是真实工作量，不是重试风暴」——**错了**。
> 那 30~40s 里绝大部分是下面这个第三方索引器，不是编码和上传。

### 8.2 撞车点

| 侧 | 代码 | 读的是 |
|---|---|---|
| 本模组 | `module.php` 批次 handler | `$_POST['offset']` = 图片游标（**第二批起必然 > 0**） |
| us-core（Impreza） | `us-core/admin/functions/filter-indexer.php:596` | `$offset = (int) ( $_POST['offset'] ?? 0 );` |

`US_Filter_Indexer` 挂在 `save_post` 上（`enable_auto_filter_reindex` 为真时）。
它的 `index()` 第 599 行：`if ( 0 < $offset )` → 载入 option `us_filter_indexer_indexing`
（本站是 9 天前中断遗留的 **2.5MB / 35.6 万条 post ID 列表**）→ 从 `$offset` 开始**遍历全站文章重建索引**。

而我们的批次在第 4 步（写正文）调 `wp_update_post()` → 触发 `save_post` → 撞上它。
于是「我们只是追加几行 `<img>`」变成了「顺带把全站 35 万篇文章重建一遍索引」。

`$_POST['offset'] = 0`（第一批）时 `index()` 走的是 `is_int($post_id)` 分支，只索引这一篇 → 正常。
**这就是「第一批永远正常、后面每批都卡」的机制。**

### 8.3 实测证据

一次 5 张全新大图的批次（`wp-admin/admin-ajax.php` 真实 HTTPS 请求）：

| 指标 | 修复前 | 修复后 |
|---|---|---|
| `$_POST` 字段 | `offset=4644` | `{"offset": null, "w2p_offset": "1000"}` |
| 单批耗时 | 60~95s 后 fatal | **14.2s**（含 0.48s 引导） |
| SQL 条数 | **327,313** | **310** |
| 峰值内存(cgroup) | 46MB → 510MB → 崩（PHP 堆 256M fatal） | **86.5MB** |
| `wp_us_filter_index_temp` 上的 DELETE | 恰好 **50 次**（= us-core 的 `chunk_size`） | 0 |

补测：第二批（offset=1005，5 张新图）**5.3s / 304 条 SQL / 78.5MB**；
重发已导入的批次 → `generated: 0`、`advmo_files: 0`、769ms、9 条 SQL（幂等未被改坏）；
附件数 84 → 94 = 精确 +10，零重复。

### 8.4 修法

改 `$_POST['offset']` → `$_POST['w2p_offset']`（`module.php` + `album-importer.js` 两处）。

**为什么是改名，而不是在 `wp_update_post()` 前后摘掉 us-core 的钩子**：
摘钩子要按类名去操作第三方插件的全局状态、还得处理它挂在两个 action 上的两份回调，
而且以后 us-core 改了内部结构就静默失效。改名是**我们自己的接口约定**，
自洽、不依赖第三方实现、也不会顺手把该做的索引更新一起干掉。

⚠️ **这个字段名不许再改回 `offset`。** `module.php` 与 `album-importer.js` 里都留了原因注释，
原先 `run-import-check.php` 里有 4 条契约断言盯着它（脚本 2026-10-03 已移除，防回归改由 `module.php` / `album-importer.js` 里的醒目注释承担）。

### 8.5 分阶段验证（三档）

| 档位 | 命令 | 结果 |
|---|---|---|
| 默认（已修） | `wp eval-file .../tests/run-import-check.php` | **81 / 81 PASS** |
| 已禁用（装回裸 `offset`） | 同上 | **77 / 81，4 条契约断言 FAIL**（证明断言能判红） |
| 已还原 | 同上 | **81 / 81 PASS** |

`phpcs`（`module.php` + `run-import-check.php`）→ **0 errors, 0 warnings**；`php -l` / `node --check` 均通过。

> ⚠️ 同上：自检脚本已于 2026-10-03 移除（见 8.8），本节为留档。

### 8.6 顺手挖出来的另一个坑（**老雷批准，已执行清理**）

本站 us-core 的过滤器索引**卡死在中途**，状态已经坏了 9 天：

```
us_filter_indexer_transients = {"num_indexed":279000,"num_total":356281,"touch":9天前}
us_filter_indexer_indexing   = 2.5MB（35.6 万条 ID 列表，未清）
wp_us_filter_index_temp      = 13,282,478 行   ← 半成品，占了大量磁盘
wp_us_filter_index（生效）    = 16,814 行
```

两个后果：

1. **索引写错表**：`is_indexing()` 为真 → 索引写入走 **`_temp`** 表，**生效表不更新**。9 天来所有
   新发/修改的文章，过滤器索引都是 stale 的。
2. **它是颗雷**：任何带 `offset>0` 的 `save_post` 请求（不只是我们）都会引发 8.2 那场全站重建。
   它自己的续跑机制（`get_progress()` 发 `wp_remote_post` 到 admin-ajax）在本机被
   Clash fake-ip 的 loopback 问题挡住，所以 9 天来自愈不了，`touch` 一直没刷新。

顺带一提：全站只有 **1 条** `_us_faceted_filter_items` meta —— 这套过滤器基本没在用，
那 1328 万行大概率是纯垃圾。清理方案（**老雷 2026-10-03 批准「修！」并已执行**）：

```sql
-- 让它回到「未在重建」状态：索引用回生效表，续跑机制自动失效
UPDATE wp_options SET option_value='' WHERE option_name IN ('us_filter_indexer_indexing','us_filter_indexer_transients');
DROP TABLE wp_us_filter_index_temp;   -- 1328 万行半成品
```

**执行记录**（2026-10-03）：

- 备份先落盘：`/tmp/w2p-backup-us-core-20261003/`（`us_filter_indexer_indexing.json` 2.5MB /
  `us_filter_indexer_transients.json` / `temp_table_schema.sql`）。
- 两条 SQL **同一次执行、不可拆**。**只清 option 不删表会出事**：
  `get_progress()` 见 `is_indexing()` 转假，会去发 `resume_index` 的 `wp_remote_post`（带 `offset=279000`）；
  而 `index()` 拿到空串 `json_decode('')=null` → PHP 8 上 `null` 当数组用 → TypeError。
  **只删表不清 option 也会出事**：`is_indexing()` 仍为真 → 下次重建 `set_table('auto')` 指向 `_temp`，
  而 `create_table` 是 `CREATE TABLE ... LIKE`（**没有 `IF NOT EXISTS`**、返回值被忽略）→
  表已存在则静默失败 → 后续 `INSERT ... SELECT` 直接污染 17k 行的生效表。
- 执行结果：两个 option `LENGTH=0`；`wp_us_filter_index_temp` 已不存在（1328 万行 / 1.7GB，0.2s 删完）；
  生效表 `wp_us_filter_index` **2.8MB 完好保留**；`wp_us_filter_cache` 未动。
- 运行时校验：`is_indexing()=false`、`get_progress()=-1`、首页 200。

> 注：`us_filter_indexer_indexing` 的 autoload 是 `auto-off`，所以清它**不减少**自动加载体积，
> 与「加速模组」那条线没关系，纯粹是拆雷。

### 8.7 剩下的、不是 bug 的耗时

- 5 张图 5~14s（看单张大小），其中 **advmo 同步上传占 20~32%**（2.0~2.8s）——同步是必须的，
  正文 `<img>` 要用返回的 URL，没法延后。
- 其余是 `wp_generate_attachment_metadata()` 生成 4 个尺寸（thumbnail / medium / large / us_600_600）
  + 超大图的 `-scaled` 整幅重编码。站上尺寸约定就是这些，**不建议为提速改**。
- `DEFAULT_BATCH=5`：引导成本只占单批 0.48s/14s ≈ 3%，调大收益很小，反而更久占住共享的
  6 个 FPM 子进程。**维持 5**。

**提速后的量级：~100 张图 ≈ 2~5 分钟**（原 30 分钟）。

### 8.8 测试脚手架已从代码库移除（2026-10-03）

老雷要求清理。移除内容：

| 位置 | 内容 | 理由 |
|---|---|---|
| `includes/modules/album-importer/tests/`（整个目录，4 个文件） | `run-import-check.php` / `run-scan-check.php` / `run-self-test.php` / `index.php` | 全项目**只有这一个模块**有 `tests/`，是孤例；且**没有 `.distignore`**，会跟着发布包一起发出去 |
| `includes/class-album-name-parser.php` 第 128~302 行 | `self_test()` 方法（**176 行，占文件一半以上**） | 测试用例与断言机塞在生产类里，生产路径永不触达 —— 明确代码异味 |

- 移除前已 `cp -R` 备份至 `/tmp/w2p-album-tests-backup-20261003/`（临时目录，重启即失，需要长期留档请另行挪走）。
- 库里已无 `self_test` / `run-*-check` 任何引用；`php -l` 与 `phpcs` 均 0 报错。
- **代价**：`w2p_offset` 的自动回归断言没了，防回归只剩 `module.php` / `album-importer.js` 里的醒目注释。
  8.5 的三档验证结论仍成立，但**不可再复现**。

---

## 九、「导入时容器内存跑满」的结论（2026-10-03）

**不是内存泄漏，是可回收的 page cache + FPM 常驻堆顶着 1GiB cgroup 上限。**

老雷反馈「导入 14 套图，OrbStack 内存直线上升，整个容器基本跑满」。实测：

| 项 | 读数 |
|---|---|
| `php_wp` cgroup `memory.current` | 244MB = anon **99MB** + file(page cache) **139MB** + shmem **73MB** |
| `memory.peak` | **1073741824**（正好等于 1GiB 上限） |
| `memory.events` | `max 44651`（反复触顶进入 reclaim）、**`oom_kill 0`** |
| VM | `MemTotal 3.9GiB`、`MemFree 175MB`、**`MemAvailable 2.2GB`** |
| FPM 子进程 | 6 个，RSS 111/114/115/110MB |

判据：**`oom_kill = 0` 且 `MemAvailable` 富余** → 没有进程被杀、内存可回收，
所谓「跑满」是 cgroup 把 page cache 也算进去后触到 soft reclaim，体感卡顿真实存在，但不是泄漏。

> ⚠️ **别再用「6 个子进程 × RSS 140MB = 840MB」这种算法下结论。** RSS 会把共享库
> 与 shmem（OPcache 128MB 共享段只算一份）重复计进每个进程，是**严重高估**。
> 真实 anon 只有 192MB（6 worker）。要看内存就看 cgroup 的 `anon` / `file` / `shmem` 拆分。

**唯一保留的改动**：`pm.max_requests: 1000 → 100`（`nginx/php/zz-custom-fpm.conf`）。
这是唯一能真正「把某个 worker 历史上涨上去的 Zend 堆还回去」的杠杆（Zend MM 不归还堆给 OS，
只能靠 worker 回收）；OPcache 是共享段，回收代价很低。

> ⚠️ **别再调小 FPM 池子。** 当天曾把 `pm.max_children` 从 6 降到 4，结果后台导入期间
> admin-ajax 请求排队到 **28s**、首页 22~49s；改回 6（只动这一个变量）后心跳 **0.25s**、首页 **0.48s**。
> 结论：6 个 worker 是够用的底线，池子小了长请求会占满 worker 让页面排队。**已回滚并留注释**。

顺带：那 14 套图 13.5 分钟内跑完 ~740 张 / 148 批 ≈ **5.5s/批**，佐证 8.1 的 `w2p_offset` 修复已生效。

---

## 十、待导入列表列宽（2026-10-03）

**诉求**：列宽自适应，仅固定 Directory 宽度（原先 Directory 被压成 3 行折行）。

**根因**：`.w2p-album-table` 无 `table-layout` → 默认 auto 布局；`.w2p-album-dirname` 带
`word-break: break-all`，把该列的 min-content 宽压到约 1 个字符；相邻 input 的 `min-width`
（90 / 130px）是硬下限；于是自适应算法把全部挤压都倒给 Directory。而 `max-width` 加在
`table-cell` 上在 auto 布局下**不是硬约束**。

**方案**：保持 auto 布局；Directory 靠**单元格内 `display:block` 元素**的 `max-width:280px`
夹住（block 的 max-width 在 auto 表格布局下会被如实计入该列内容宽）；表头加 `class="w2p-album-col-dir"`
配 `width:280px`；`.w2p-album-dirname` 加 `nowrap/hidden/ellipsis`；JS 补 `title` 悬停看全名。

> ⚠️ **`table-layout: fixed` 是错的，别再加回来。** 真实 Chrome 实测：fixed 下「未声明宽度」的列
> 只能分剩余空间，Serial/Release/Images/Status 这些固定列会吃掉 1000px+，把 Title/Studio/Model(s)
> 挤到 95px（容器 1040px 时只剩 29px，820px 时 0px + 横向溢出），**比不改还糟**。

**实测（真实 Chrome + 磁盘上的 admin.css，验证页 `docs/album-table-cols.html`）**：

| 容器 | Directory | 行数 | 其他列 | 溢出 |
|---|---|---|---|---|
| 1240px | 300px（=280 内容 + padding） | **1 行** | 自适应 | 无 |
| 1040px | 300px | **1 行** | 自适应 | 表格 1095 > 容器 1038 → 横向滚动兜底 |
| 820px | 300px | **1 行** | 自适应 | 横向滚动兜底 |

`php -l` / `node --check` / `phpcs` 均 0 报错。

### 10.2 第二轮：Model(s) 竖排 + Title 过窄（2026-10-03）

老雷截图反馈：**Model(s) 的 badge 被压成竖排**（"陆萱萱" 一字一行、"×" 掉到下面），Title 输入框窄得只露开头。

**根因**：`core.css` 的 `.w2p-badge` 基础类**没有 `white-space: nowrap`**。中文可在任意两字之间断行，
于是 `.w2p-album-tag`（`display:inline-flex`，内含 label + × 按钮）的 **min-content 塌到 1 个字符 ≈ 30px**，
表格挤压时该列一路缩到那个下限 → 文字逐字竖排。

**改法**（全部收敛在 `#w2p-album-importer` 下，**不动 `core.css`** —— 那是全插件共享类）：

- 新增 `#w2p-album-importer .w2p-badge { white-space: nowrap; }` —— 把 min-content 抬到整串文本宽，
  该列自然有了下限（状态徽章一并受益）。
- 新增 `.w2p-album-input-title { min-width: 180px; }` —— 标题很长，90px 基线只够露开头。
- `col-status: 150px → 120px` —— 一个 "NEW"/"✓ 82" 的徽章用不着 150px。

**实测**：

| 项 | 改前 | 改后 |
|---|---|---|
| Model(s) 标签 | **竖排**（1 字/行） | **1 行**，宽 89px（含 ×） |
| Model(s) 列宽 | 73px | **112px** |
| Title 列宽 | 110px | **200px** |
| Status 列宽 | 138px（严重浪费） | 66px |
| 1240px 容器 | 无溢出 | **无溢出**（表 1238 = 容器 1238） |
| 1040px 容器 | 不滚动，但靠把 Model(s) 压成竖排换来 | 表 1224 > 1038 → 横向滚动兜底 |

取舍：1040px 以下改为横向滚动，换来各列可读。原先的"不滚动"是靠压垮 Model(s) 换的，不算数。

> 已知行为：状态文案较长时（"No images" / "Needs review"），该列 min-content 变大 → 表格可能略微变宽触发横向滚动。
> 这是 `nowrap` 的必然结果，比文字竖排可接受。

> 验证页 `docs/album-table-cols.html` 本轮**补正了保真度**：原先模范单元格只建纯文本 span，
> 漏了 `.w2p-album-tag-x`（× 占 3px gap + 14px），会把该列 min-content 量小。现已照 `#w2p-album-tag-tpl` 建全。

---

## 十一、目录点不开：`sanitize_text_field()` 把路径改坏了（2026-10-03）

**症状**：点 `[XIUREN秀人网] 2021 2022  陆萱萱 7800P 100套` 弹「Directory is not readable.」，
而相邻的兄弟目录都正常。

**根因**：AJAX handler 用 `sanitize_text_field()` 净化路径 —— 而它内部会做
`preg_replace( '/[\r\n\t ]+/', ' ', $filtered )`，**把连续空白折叠成一个空格**。
这个目录名里 "2021" 与 "2022" 之间恰好是**两个**空格，折叠后路径就对不上磁盘了：

```
磁盘真实路径 : .../2021 2022  陆萱萱...   is_dir = true
handler 处理后: .../2021 2022 陆萱萱...   is_dir = false  →  "Directory is not readable."
```

它是 `Processing/` 下**唯一**含连续空格的目录，所以只有它炸 —— 这也是为什么此前那 14 套导入一直没暴露。

**改法**：路径一律改走 `W2P_Album_Importer::sanitize_abs_path()`（本来就存在，做的是
「去 NUL/控制字符 + 去根号前空白 + 必须绝对路径 + 禁 `..` + 去末尾斜杠」，**不改写路径内容**）。共 4 个调用点：

| 位置 | 参数 | 不修的后果 |
|---|---|---|
| `ajax_browse` | `path` | 点不开目录（本次症状） |
| `ajax_scan` | `path` | 扫描失败 |
| `ajax_import_batch` | `src_dir` | **导入失败**（漏网之鱼，一并修） |
| `read_payload` | `abs_path` | 建图集失败 |

顺带给 `sanitize_abs_path()` 补了 NUL/控制字符剥离（NUL 会让 PHP 8 的 `is_dir()` 抛 `ValueError`）。

> `class-album-importer.php` 里另有一处 `sanitize_text_field( wp_basename( $src_dir ) )` —— 那是取**标题**用，
> 不参与路径查找，折叠空白无妨，刻意保留。

**验证**（走真实 handler 的净化链）：

| 输入 | 改前 | 改后 |
|---|---|---|
| 双空格目录 | `ERR: Directory is not readable.` | **OK（browse 100 子目录 / scan 100 候选）** |
| 单空格目录（对照） | OK | OK |
| `src_dir` 链路 | `is_dir` 为假 | `is_dir` **true** |
| `/etc`（根外） | — | 仍被 `is_path_allowed()` 拒绝 |
| 含 `..` / 相对路径 | — | `sanitize_abs_path()` 返回 `''` 拒绝 |
| 含 NUL | 可能 fatal | 剥离，不 fatal |

`php -l` 与 `phpcs` 均 0 报错。

> **可复用教训**：`sanitize_text_field()` **不能用于文件系统路径**。它是给「人类可读文本」设计的，会规范化空白；
> 而路径里的空白是有意义的。凡是把路径/文件名塞进 `sanitize_text_field()` 的地方，都是同一个坑。

---

## 十二、两个 BUG：尾随空格目录 0 图 + 编号识别面太窄（2026-10-08）

老雷截图报了两条，均已坐实并修复。（承接 10-03 那批「列宽 / 路径净化」改动，同属待导入列表。）

### 12.1 带数量体积后缀的目录显示「0 图片」

**症状**：`/mnt/pictures/Processing/1000~1046` 下 46 个目录，凡是名字带 `[100P-773MB]` 这种后缀的
（35 个）在待导入列表里 **image_count = 0**；不带后缀的 11 个正常。

**最小对照（铁证）**：

```
原样   len=95  is_dir=true
rtrim  len=94  is_dir=false          ← 只差一个尾随空格
sanitize_abs_path() 返回值 === rtrim 后的路径（修复前）
collect_images(原样)=0   collect_images(rtrim)=0    # collect_images 内部第一行也调 sanitize_abs_path
```

**根因**：那 35 个目录名**以空格结尾**（`... [100P-773MB]␠`，后缀之后还多一个空格）。
而 `sanitize_abs_path()` 修复前第一句是 `trim( $path )` —— 尾随空格被削掉后路径就对不上磁盘，
`is_dir()` 为假 → `collect_images()` 返回空数组 → 界面显示「0 图片」。
`collect_images()` 自己第一行也调 `sanitize_abs_path()`，所以连「原样路径」都一起被改坏。

**改法**：把 `trim()` 换成 `ltrim()` —— 绝对路径必以 `/` 开头，根号之前不可能有目录名，
去前导空白无害；**尾部一个字节都不动**。末尾只 `rtrim( $path, '/' )` 去斜杠（分隔符，永不属于名字）。

**连带修 JS**：`doScan()` 与 `#w2p-album-open-btn` 两处用 `$.trim($('#w2p-album-path').val())`
取路径，同样会削掉尾随空格（浏览下钻进这类目录、再点扫描/打开就找不到）。改为原样取值，只借 `$.trim` 判空。

**验证**：

| 项 | 改前 | 改后 |
|---|---|---|
| `1000~1046` 扫描的 0 图行数 | 35 | **0** |
| 该目录扫描图片数 | 35 行 0 图 | 46 行 min=51 max=104 合计 **3598** |
| 全盘 `/mnt/pictures` 被净化改坏的目录数（4108 个目录） | 35+ | **0** |
| 浏览下钻 → 点带空格子目录 → 扫描 | 0 图 | `count=101 / number=1012 / is_dir=true` |

### 12.2 编号关键词识别面

**症状**：老雷要求「`Vol.` / `No.` / `VOL`（没有点） / `xxx期` 都该识别为编号」。

**实测结论**：`Vol.1012` / `No.3283` / `VOL.001` / `VOL1012`（无点无空格）/ `No1012` / 全角 `ＶＯＬ．１０１２`
**本来就都能认** —— 原型 `(?:NO|VOL)\.?\s*(\d+)` 的 `\.?` 早已容忍缺省点。真正认不出的只有中文「期」式：

```
第1012期   → (空)      ← 修复前
1012期     → (空)      ← 修复前
```

**改法**：加一条 `elseif` 分支 `/[第]?\s*(\d+)\s*期/u`。两式分开、NO/VOL 优先 ——
`Vol.1012期` 这类混写靠前者取 1012，语义最明确。

**验证**：`第1012期` / `1012期` / `Vol.1012期` → 均得 `1012`；原有各式全部回归通过。

> **可复用教训**：数值字段的「关键词面」要**先拿真实数据统计缺口再改**，别按用户列的清单盲改 ——
> 老雷列的 Vol./No./VOL 其实早就能认，真正漏的是他没细说的「期」。
> 真实数据普查（`/mnt/pictures` 两层内 134 个非结构性目录）显示：剩下 44 个认不到编号的
> 绝大多数是**分类目录**（`网红主播`/`丝袜美腿`）和**模特名目录**（`唐安琪`/`朱可儿`），本就无编号。

`php -l` / `node --check` / `phpcs` 均 0 报错。

---

## 十三、UI 两态化 + 挂载卡片上收 + 批量调大（2026-10-10）

老雷提了三件 UI 事、一件性能事，一次做完。

### 13.1 Mount Check → Environment Check 面板

**改动**：卡片从 `views/tab-import.php` 顶部整块移到设置页的 Environment Check 面板，
落到 `W2P_Album_Importer::render_mount_card()`（新增静态方法，直接 echo），
由 `W2P_Admin_Settings::render_environment_check_content()` 在 Media Engine 卡之后调用。

三个**必须一起动**的点，漏一个就出问题：

1. **CSS 前缀**：卡片已经不在 `#w2p-album-importer` 容器里了，
   `admin.css` 开头那组 `.w2p-album-mount-*` 规则**必须去掉 `#w2p-album-importer ` 前缀**，
   否则卡片在面板里完全掉样式（而且不会报错，只是难看）。
   靠 `w2p-album-` 这个插件级命名空间防撞，和 `.w2p-env-card` 那种全局类不冲突。
   文件头注释原来写「全部选择器收敛在 #w2p-album-importer 之下」，已改为「**唯一的例外**是挂载卡片」。
2. **`class_exists` 守卫**：核心文件引用模组类要防着模组被停用。
   实测设置页走的是 `discover( true )`，会 include 全部 `module.php`，所以正常情况类一定在；
   但守卫照加（与同面板 Novel Manager 那张卡的写法一致）。
3. **卡片标题**：`Mount Check` → **`Album Importer Mount`**。
   面板里并排四张卡，单说 "Mount Check" 看不出属于哪个模组。

顺带补了 5 条子目录样本（复用早已存在但从没被用过的 `.w2p-album-mount-samples` 样式）——
卡片离开目录浏览器之后，光看一个路径没法判断挂载里到底有没有东西，而且样本数据
`get_mount_status()` 本来就一直在算、只是没人用。

### 13.2 导入页两态

**改法**：把界面拆成两个互斥容器，JS 显式切。

| 容器 | 内容 | 何时可见 |
|---|---|---|
| `#w2p-album-picker` | 路径输入 + Up/Open/Scan + 目录浏览器 + 作用域提示 | **默认态**（打开页面就是它） |
| `#w2p-album-results` | 结果标题条 + 工具条 + 进度 + 待导入表格 + 空提示 | 扫描**成功**后 |

- `showPickerState()` / `showResultsState( path )` 两个函数，服务端骨架按「picker 可见 / results 带 hidden」渲染，JS 启动时再钉一遍。
- **必须有出口**：Scan 按钮在第一态、Change folder 按钮在第二态。
  两态靠一条 CSS 各自藏一半的写法是**致命**的 —— 切过去就再也改不了目录，只能刷新页面。
  所以第二态顶部加了结果标题条：`Change folder` 按钮 + 本次扫描路径回显（路径也只有这儿能看到了）。
- 切态只在扫描**成功**时发生；失败不切，用户留在选择器上改路径重试。
  **扫出 0 条也切**（要能看到「这个目录里没有」和回退按钮）。
- 导入进行中 `setNavFrozen( true )` 会**同时禁掉 Change folder** —— 中途换目录会让屏幕上的行和队列里的 `row` 对不上号。
- `#w2p-album-empty` 的文案从「Pick a folder above…」改成「No photo sets found in this folder.」：
  它现在只在**扫描过且 0 条**时出现，原文案已经不成立。
  同时删掉了 JS 里重复的那句 `scanEmpty` i18n 键（同一句话没必要说两遍）。

### 13.3 批量调大 + 剩余时间估算

**`DEFAULT_BATCH` 5 → 25**。依据是两类实测：

| 项 | 实测 |
|---|---|
| 单张固有开销（缩略图 4 尺寸 + 逐张传 MinIO） | ~0.97 s（2026-10-02 量，扩容后已降到 ~0.5 s） |
| 每个 Ajax 请求的 WP 引导 + 插件加载（**与批量无关**） | 0.63~1.24 s |

于是固定开销摊到每张图上：批次 5 → 每张多摊 ~0.14s；批次 25 → ~0.03s。

> ⚠️ **更正（2026-10-10）**：上面这笔账原推出「净收益约 0.11 s/张 ≈ 11%」——**这个数站不住**。
> 换序各跑一轮（25 先、5 后，避开冷启动）：**523 ms/张 对 496 ms/张**，差异落在噪声里。
> 即在这个速度区间，批量大小**量不到差别**。取 25 的正当理由只是「白付的引导更少、且重试
> 幂等所以没有代价」，属于**不花钱的保险**，不是提速；真收益要等卷变快、单张降到几十毫秒
> 才显出来（那时批次 5 会白扔约 30% 在引导上）。代码里的注释已同步改准。

**安全性核对**（容器里实查，不是抄注释）：

```
FPM  request_terminate_timeout = 600      nginx fastcgi_read_timeout = 600s
     max_execution_time = 1800（且 ajax 里本来就有 set_time_limit(0)）
     memory_limit = 256M
```

25 张 ≈ 25s，离 600s 有 **24 倍**余量。内存不受批量影响 —— 图片是**一张一张串行**处理的，
峰值取决于单张而不是累计张数（另有一道 `min(100, ...)` 硬上限）。

**新增进度 ETA**：`import_image_batch()` 早就返回 `timing.per_image_ms`，UI 之前一直没用。
现在把它接到进度条右侧，显示「`· About N min left`」。

- 分母用队列里所有图集的 `image_count` 之和，分子实时从 `active[]` 读（**重算**而不是累加，
  超时重发同一批时不会算重）。
- 单张耗时取**最近 5 批的滑动平均**，不用全程平均 —— 同一册里小图和大图耗时能差一倍，
  全程平均会让 ETA 越跑越偏。
- 样本不够、或已跑完时**不显示**（宁可不报，也别报个瞎数）。

### 13.4 顺手修掉的 jQuery 4 兼容问题

浏览器验证第一轮就逮到 **`$.trim is not a function`**。

- 本机 workspace 的 jQuery 是 **4.0.0**，站点上是 **3.7.1**。`$.trim` 在 3.5 起弃用、**4.0 已删除**。
- 站点上暂时不炸（3.7.1 还在，只打弃用警告），属于**埋着的雷**。
- 本轮只改了 `album-importer.js` 里 `doScan()` 那一处（本来就是上一轮尾随空格修复动过的函数），
  换成原生 `String.prototype.trim()`，并用 `|| ''` 兜住控件不在时 `val()` 返回 `undefined`。

> **未处理的同类项（13 处，明确记账不动）**：`album-fetcher.js` 3 处、
> `novel-manager.js` 10 处仍在用 `$.trim`。都在本轮范围外，且 novel-manager 有自己的回归面。
> 等哪天 jQuery 真的升到 4，这些会一起炸 —— 届时应一并换掉。

### 13.5 验证

**A. 结构断言**（WP 真实上下文，42 条全过）：反射调私有 `render_environment_check_content()` +
真实 include `views/tab-import.php`，用 DOMXPath 断言 ——
卡片是 `.w2p-env-dashboard` 的**直接子节点**、面板里共 4 张卡、卡片在 Media Engine 之后；
两态互不嵌套、`#w2p-album-results` 初始带 `hidden`、Scan 按钮全局唯一且只在第一态、
Change folder 全局唯一且只在第二态、5 个 `<template>` 都还在且排在 results 之后。

**B. 真实浏览器**（`docs/verify-album-importer-two-state.js`，36 条全过）：
用真实渲染的 `tab-import.php` 片段 + 真实 `core.css`/`admin.css`/`album-importer.js`，
只把 `$.ajax` 打桩。覆盖：初始态 → 下钻一层 → Scan 切第二态（路径回显 / 2 行渲染 / 默认勾选）
→ Change folder 切回（列表内容保留）→ 再扫 → 跑一次导入，
验导入中 Change folder **被禁用**、ETA **出现**、导完 ETA **消失**、解禁。

> 脚本刻意跑在 jQuery **4.0.0** 下（比站点的 3.7.1 更严）：4.0 过 ⇒ 3.7.1 必过。
> 上面那个 `$.trim` 就是它逼出来的。

**C. 静态**：`php -l`（4 个 php 文件）、`node --check`、`phpcs --standard=phpcs.xml.dist` 全部 0 报错。

**D. 数据清理**：上一轮压测遗留的 12 篇 `W2P PERF BENCH (auto-delete)` 图集 + 54 个附件
已用带标题精确匹配闸门的脚本清干净（`剩余 bench 图集=0，游离 bench 附件=0`）。

### 13.6 速度瓶颈定位（2026-10-10 收口）

> 本节原写「还没解决」，并给出两条建议：给 MinIO 加 CPU/内存、给 98% 满的卷腾空间。
> 2026-10-10 两条都做了、也都量了 —— 一条有效、一条无效。以下是收口结论，**替代旧说法**。

**结论：瓶颈是 `/data` 的 fsync 延迟，不是 CPU。**

| 假设 | 实测 | 判定 |
|---|---|---|
| 卷 98% 满拖慢写入 | 稀疏镜像已扩容到 **750G**；现 **584G 已用 / 165G 可用 = 78%** | ✅ 有效：fsync **96 ms → 24 ms** |
| MinIO 1 CPU 不够 | 1.0 → 2.0：CFS 节流 **167/940 周期（18%）→ 归零**，而 30×256KB PUT **1929 ms → 1938 ms** | ❌ **CPU 不是瓶颈** |
| 加并发能掩盖延迟 | 8 路并发只换 **1.34×**（72.6 → 53.9 ms/对象） | 是**设备吞吐墙**，非可掩盖的延迟 |

存储栈三层：`virtiofs bind mount → APFS 稀疏镜像(disk5) → 宿主 APFS(disk3)`。
容器内实测（`dd conv=fsync`，各 20 次）：`/data` **24 ms/次**、`/tmp`（容器原生 fs）**9 ms/次**。
宿主同盘 A/B（各 50 次 fsync，最终都落在内部 SSD disk3）：经稀疏镜像 **310 ms**、
直写内部 SSD **248 ms**、宿主 `/tmp` **245 ms** ⇒ 镜像层只多约 **1.25×**。
**所以「把数据挪出稀疏镜像」省得有限，不是数量级收益** —— 墙在设备本身。

**已落地的环境改动**：`docker-compose.yml` 里 MinIO `cpus: 1.0 → 2.0`。**不是为提速**，
是为消歧义 —— 留一个在被节流的容器，以后每次测速都会得到互相矛盾的数。

**对导入速度的实际影响**：稳态从旧记录的 **~970 ms/张** 降到 **~500 ms/张**
（2026-10-10 换序实测 523 / 496 ms/张），主要来自卷扩容，**不是批量、不是 CPU**。
剩下的 ~500 ms/张 是「缩略图 4 尺寸编码 + 逐张上传 MinIO」的固有成本；要再降只能减少
单张工作量（少生成尺寸 / 延后卸载），属功能取舍，不在本轮。

---

> **2026-10-26 后续变更**：本文 13.4 提到的「套图补齐（Fetch Missing Images）」功能已整体移除
> （`album-fetcher.js` / `fetcher.css` / `metabox-fetch.php` / `W2P_Album_Fetcher` 类 / 设置页 `Fetch` 标签页），
> 该节关于 `album-fetcher.js` 的 `$.trim` 记账随之失效。详见 CHANGELOG「移除 (Removed)」段。
