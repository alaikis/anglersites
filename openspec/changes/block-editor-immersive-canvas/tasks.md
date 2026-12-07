# 任务：块编辑器全屏沉浸 + Wix 式自由定位画布

## 阶段 1：数据模型（layout 字段）

- [x] 1.1 `app/Blocks.php`：块结构增 `layout` 字段，`normalize()` 调 `cleanLayout()`（mode 白名单 flow/free，x/y/w/h 0–99999、z 0–999 整数裁剪，非法键丢弃；无 layout 不写）
- [x] 1.2 `saveDocument`/`documentOf` 透传 layout；评估 `MAX_BYTES` 是否需上调（实测 240000 足够，未调）
- [x] 1.3 `tests/blocks_test.php` 增 layout 清洗用例（合法保留、越界裁剪、非法键丢弃、无 layout 旧数据不变）

## 阶段 2：前台渲染（布局画布）

- [x] 2.1 `app/Blocks.php` `renderDocument`：任一块有 `layout` 时输出 `.blk-doc.blk-doc--free`（容器 `position:relative`，高度=最大 y+h），`free` 块 `position:absolute`（left/top/width/z-index），`flow` 块保持块级堆叠
- [x] 2.2 坐标渲染全部整数化 + `Str::h`，杜绝 style 注入
- [x] 2.3 响应式回退：窄屏（断点）`free` 块降级为 `flow`（CSS media query + `!important` 覆盖内联 width）
- [x] 2.4 无 layout 旧条目 `.blk-doc` 顺序渲染像素级不变（回归基线）
- [x] 2.5 `tests/blocks_render_test.php` 增布局渲染用例（free 定位、flow 堆叠、混合、响应式、注入防御、旧数据不变、变体保留 layout）

## 阶段 3：编辑画布（缩放/平移/自由拖放）

- [x] 3.1 `views/pages/entry_blocks.php`：画布 viewport（`.blk-canvas-viewport`）+ 缩放工具条（`[data-zoom-in/out]`）+「堆叠/自由」模式切换
- [x] 3.2 块增隐藏 `layout` 输入（`blocks[uid][layout][mode/x/y/w/h/z]`），随表单提交（模板/AI 节点同步）
- [x] 3.3 `public/assets/blocks.js`：缩放（Ctrl/滚轮 + 按钮，25%–200%，transform scale，不写数据）+ 平移（空格/中键拖拽 viewport）
- [x] 3.4 `blocks.js`：块自由拖放（pointer 事件 → 归一化设计单位 8 网格 → 写回 layout.x/y），整页模式切换
- [x] 3.5 `#blk-props` 属性面板增「布局」标签（x/y/w/h/z 数字 + mode 开关）
- [x] 3.6 `public/assets/app.css`：画布 viewport、缩放、自由定位块、吸附高亮样式（含移动端）
- [x] 3.7 `tests/blocks_editor_test.php` / `blocks_wysiwyg_test.php` 增画布缩放/平移/拖放/布局面板断言
- [x] 3.8 修复：`cleanLayout` 对 flow+全零/空坐标返回 `[]`（旧块无 layout 键，恢复「旧数据字节级不变」存储不变量）

## 阶段 4：全屏沉浸

- [x] 4.1 `views/pages/entry_blocks.php`：「全屏」按钮 + `body.blk-fullscreen` 隐藏 `.sidebar`/`.topbar`，顶部悬浮工具条（返回/保存/退出全屏）
- [x] 4.2 sessionStorage 记忆全屏偏好（可选）
- [x] 4.3 `public/assets/app.css`：全屏样式（画布占满视口、工具条悬浮、z-index）
- [x] 4.4 整页预览浮层（`#blk-fp`）全屏下仍可打开
- [x] 4.5 `tests/blocks_design_test.php` 增全屏断言（开关、后台壳隐藏、工具条）

## 阶段 5：文档与全量回归

- [x] 5.1 `views/pages/docs.php` 增「布局画布 / 全屏」章节
- [x] 5.2 全量 `php tests/blocks_*.php` + `bash scripts/verify.sh` 通过（5 套件全绿 + e2e 156/0 VERIFY PASSED）
- [x] 5.3 `php -l` 改动 PHP 文件无语法错误

## 未纳入（后续）

- 多人协作、块级权限、图形/位图图层操作、网格吸附高级规则、移动端自由定位优化
