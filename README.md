# blessing-skin-njit-ysm（njit-ysm）

方块次元皮肤站（Blessing Skin Server 6.x）的 YSM（是，史蒂夫模型）模型库插件：模型上传/批量上传、公开模型库、我的衣柜与目标服务器选择，数据与文件由本机中控 [njit-hub](https://github.com/njit-fkcy/njit-hub) 维护。

## 功能

- **模型库**：独立页面 `/models`、`/models/<id>`，展示真实 3D 渲染预览、作者、上传者、许可协议、作者简介、AI 看图说明（如有）、支持服务器与选用人数；登录后可「加入我的衣柜」。
- **模型检索（常规浏览器式）**：`/models` 顶部搜索框（`?q=关键词&tags=标签1,标签2&sort=&page=`），调用中控 `/admin/ysm/search`（P1 作者简介 + P0.5 AI 触发词/标签）：
  - 输入联想下拉（防抖 200ms 调 `/models/suggest`，分组显示模型名 / 关键词 / 标签，支持 ↑↓ 选择、回车跳转或筛选、Esc 关闭）；聚焦空输入框显示本地最近搜索（localStorage，最多 8 条，可一键清空）。
  - 无刷新检索：表单提交、标签筛选、排序切换、翻页均走 `/models/results` 局部返回 HTML 并 `history.pushState` 同步 URL，浏览器前进/后退可回放。
  - 分页（每页 12 个，带上一页/下一页/页码窗口）；排序支持相关度 / 最新上传 / 选用最多。
  - 标签筛选：热门标签 +「按标签筛选」分组面板（风格/角色/服装/题材/道具/配色），点击累加（AND）再点取消。
  - 关键词在结果卡标题、触发词与摘要中 `<mark>` 高亮；空结果给出提示与「查看全部模型」入口。
- **上传**：`/user/ysm` 支持单文件上传和批量上传（多选最多 50 个 `.zip` / `.ysm`，顺序上传、自动读取模型元数据、自动渲染 3D 预览、AI 审核），上传后默认进入自己的衣柜；「我的模型」列表支持加入衣柜/删除。
- **我的衣柜**：向 `/user/closet` 注入 `closet-ysm.js`，只展示已加入衣柜的模型；可按服务器勾选使用授权，支持「移出衣柜」（同时撤销该模型的使用授权）。
- **中控代理**：所有数据读写通过本机 `njit-hub` 管理 API（`plugins/njit-ysm/secrets.json` 配置地址与令牌）。

## 目录结构

| 路径 | 说明 |
|---|---|
| `bootstrap.php` | 路由注册、侧边栏「模型库」入口、衣柜/上传页脚本注入 |
| `src/Controllers/YsmController.php` | 页面与中控 API 代理、上传/批量上传 JSON 支持、衣柜加入/移出、选服授权校验 |
| `views/models.twig` | 公开模型库列表（搜索框、联想下拉、标签筛选面板、内联检索脚本） |
| `views/_results.twig` | 结果区局部模板（摘要、结果卡、空态与分页，供整页与 AJAX 复用） |
| `views/model_show.twig` | 模型详情与 3D 预览切换 |
| `views/upload.twig` | 单文件上传、批量上传与我的模型列表 |
| `assets/closet-ysm.js` | 我的衣柜 YSM 卡片与服务器选择/移出衣柜 |
| `assets/batch-upload.js` | 上传页批量上传前端逻辑 |
| `package.json` | Blessing Skin 插件清单（namespace `NjitYsm`，要求 `blessing-skin-server ^6.0.0`） |

## 路由

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/models` | 公开模型库（支持 `?q=` 检索、`?tags=` 多标签 AND、`?sort=` 排序、`?page=` 分页；兼容旧 `?tag=`） |
| GET | `/models/suggest?q=` | 搜索联想 JSON（模型名 / 关键词 / 标签，代理中控 `/admin/ysm/suggest`） |
| GET | `/models/results` | 无刷新检索 JSON（`html` 结果区 + `total/page/pages/sort/tags/summary`） |
| GET | `/models/{model}` | 模型详情 |
| GET | `/user/ysm` | 上传页与我的模型（需登录） |
| POST | `/user/ysm/upload` | 上传模型（普通表单或 AJAX/JSON；`auto_name=1` 支持自动取名） |
| POST | `/user/ysm/{model}/delete` | 删除自己的模型 |
| POST | `/ysm/closet/{model}` | 加入我的衣柜 |
| POST | `/ysm/closet/{model}/remove` | 移出我的衣柜（同时取消使用授权） |
| GET | `/user/closet/ysm-data` | 我的衣柜 YSM 数据（仅衣柜内模型） |
| POST | `/ysm/selection` | 在衣柜中选择目标服务器/取消选用 |

## 安装

1. 将本目录放到 Blessing Skin 的 `plugins/njit-ysm/`。
2. 创建 `plugins/njit-ysm/secrets.json`（**不要提交到仓库**）：

   ```json
   {
     "hub_admin_url": "http://127.0.0.1:18290",
     "hub_admin_token": "与 njit-hub 的 NJIT_HUB_ADMIN_TOKEN 一致",
     "hub_public_base": "https://www.njit-fkcy.top/njit-hub"
   }
   ```

3. 将 `assets/*.js` 复制到 `public/plugins/njit-ysm/assets/`（`plugin('njit-ysm')->assets()` 从 public 目录加载）。
4. 在 Blessing Skin 中启用 `njit-ysm` 插件（`options.plugins_enabled` 写入 `{"name":"njit-ysm","version":"1.0.0"}`）。
5. 清理缓存并重载 PHP-FPM：

   ```bash
   php artisan view:clear
   php artisan cache:clear
   systemctl reload php8.2-fpm
   ```

6. 上传相关配置：PHP `upload_max_filesize=110M`、`post_max_size=120M`、`max_execution_time=240`、`memory_limit=512M`；nginx `client_max_body_size 120m`、`fastcgi_read_timeout 240s`。

## 环境依赖

- Blessing Skin Server ^6.0.0（PHP 8.x，已启用 curl 扩展）
- 本机运行 `njit-hub` 管理 API，并可访问 `hub_public_base` 提供的模型预览地址
- 外网访问需 nginx 反代 `/njit-hub/download/` 与 `/njit-hub/preview/` 到 `127.0.0.1:18290`

## 注意事项

- `secrets.json`、`node_modules/` 等已加入 `.gitignore`，请勿提交任何令牌或密钥。
- 批量上传为浏览器端逐个顺序发起（单批最多 50 个、单个 ≤100MB），上传期间需保持页面打开；每个文件仍经过 AI 审核并自动生成 3D 预览。
- 模型库的模型需先「加入我的衣柜」才能在「我的衣柜」选择服务器使用；移出衣柜会同时撤销该模型授权。
