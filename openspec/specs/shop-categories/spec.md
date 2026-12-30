# shop-categories delta spec

## Requirements

### Requirement: 商品分类树
系统 SHALL 维护站点内商品分类树（`shop_categories`）：父子关系、slug 唯一、排序、启用/停用、软删。
删除分类时其子分类上移为被删节点的父级，该分类下商品 `category_id` 置空。

#### Scenario: 创建分类与父子
- **WHEN** `Shop::createCategory` 传入 `name` 与 `parent_id`
- **THEN** 返回分类，`parent_id` 指向父分类
- **AND** `categoryFlat` 展平后子分类 `depth` 为 1

#### Scenario: slug 冲突
- **WHEN** 新建分类的 slug 与站内已有分类重复
- **THEN** 自动追加序号（如 `clothing-2`）

#### Scenario: 父级非法
- **WHEN** 更新分类时 `parent_id` 是自己或自己的子孙
- **THEN** 抛 `SHOP_CATEGORY_PARENT_INVALID`

#### Scenario: 删除分类
- **WHEN** 删除某分类
- **THEN** 其子分类 `parent_id` 改为被删节点的父级
- **AND** 该分类下商品 `category_id` 置空（子分类下商品保持原归属）

### Requirement: 商品单归属分类
系统 SHALL 允许商品归属一个分类（`shop_products.category_id`，可空）；入参接受分类 id 或 slug，非法值视为未分类。

#### Scenario: 按 slug 归属
- **WHEN** `Shop::create` / `Shop::update` 传 `category_id=clothing`
- **THEN** 落库为对应分类的 id

### Requirement: 按分类过滤商品
系统 SHALL 支持按分类过滤商品，过滤结果包含该分类及其全部子孙分类下的商品。

#### Scenario: 父分类过滤含子分类
- **WHEN** `Shop::list($siteId, false, false, $rootId)`
- **THEN** 返回父分类与子分类下商品

### Requirement: 前台分类展示
系统 SHALL 提供 `/shop?category=slug` 过滤、`/shop/category/{slug}` 分类页、`[[shop:categories]]` 导航，
商品卡片与详情页显示分类链接。

#### Scenario: 分类页
- **WHEN** 访问 `/shop/category/{slug}`
- **THEN** 页面渲染分类名、描述与该分类（含子分类）商品

#### Scenario: 分类导航
- **WHEN** 模板使用 `[[shop:categories]]`
- **THEN** 输出启用分类树展平链接（含子分类缩进）

### Requirement: 后台分类管理
系统 SHALL 提供后台分类列表/新建/编辑/启停/删除，商品编辑页可选分类，商品列表可按分类筛选并显示分类列。

#### Scenario: 后台新建分类
- **WHEN** 后台提交分类表单
- **THEN** 走 PRG 并持久化

### Requirement: MCP 分类工具
系统 SHALL 提供 `shop_categories_list` / `shop_category_create` / `shop_category_update` / `shop_category_toggle` / `shop_category_delete`，
商品工具支持 `category` 参数并返回 `category_id`。

#### Scenario: MCP 分类创建与商品归属
- **WHEN** MCP `shop_product_create` 传 `category`
- **THEN** 返回商品 `category_id` 为对应分类 id
