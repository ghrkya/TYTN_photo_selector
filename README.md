# TYTN Photo Selector 📷

照片分组选择系统 - 管理员导入照片并分组，用户通过Token访问并选择心仪的照片。

## 系统架构

```
┌─────────────────────┐     ZIP上传      ┌──────────────────────┐
│   管理端 (Python)   │ ───────────────→  │   Web服务器 (PHP)    │
│                     │                   │                      │
│  • 导入照片文件夹    │   Token JSON下载  │  • 上传ZIP生成Token   │
│  • 拖拽分类分组      │ ←─────────────── │  • 用户Token访问      │
│  • 导出ZIP          │                   │  • 照片浏览与选择     │
│  • 导入Token        │   结果JSON下载    │  • 记录选择结果       │
│  • 查看选择结果      │ ←─────────────── │  • 查看/导出结果      │
└─────────────────────┘                   └──────────────────────┘
                                                   │
                                           ┌───────┴───────┐
                                           │   用户浏览器    │
                                           │  • 输入Token    │
                                           │  • 查看照片     │
                                           │  • 选择心仪照片  │
                                           └───────────────┘
```

---

## 📁 项目结构

```
TYTN_photo_selector/
├── admin_app/               # 管理端 - Python Tkinter 桌面应用
│   ├── main.py              # 主程序入口（包含完整GUI）
│   ├── importer.py          # 照片导入模块（扫描JPG/RAW）
│   └── requirements.txt     # Python依赖
│
├── web/                     # Web端 - PHP + Apache
│   ├── config.php           # 配置文件
│   ├── index.php            # 首页（Token输入）
│   ├── view.php             # 照片浏览与选择页
│   ├── api.php              # API接口
│   ├── .htaccess            # Apache配置
│   ├── admin/
│   │   ├── index.php        # 管理后台首页
│   │   ├── upload.php       # 上传ZIP文件
│   │   └── results.php      # 查看选择结果
│   ├── assets/
│   │   └── style.css        # 样式文件
│   ├── data/                # 数据存储（JSON）
│   ├── photos/              # 照片存储
│   └── uploads/             # 上传临时文件
│
├── README.md
└── LICENSE
```

---

## 🚀 部署与使用

### 一、管理端部署（本地Python程序）

#### 1. 安装依赖

```bash
cd admin_app
pip install -r requirements.txt
```

#### 2. 运行程序

```bash
python main.py
```

#### 3. 使用流程

**步骤 ① - 导入照片**
- 点击「导入照片」选项卡
- 点击「浏览」选择包含照片的文件夹
- 点击「开始导入」
- 系统会自动扫描文件夹中的 JPG 文件
- 对于 RAW 文件（CR2/NEF/ARW等），仅在没有对应 JPG 时才导入

**步骤 ② - 管理分组**
- 切换到「管理分组」选项卡
- 左侧显示**未分组照片**，右侧显示已创建的分组
- 点击「新建分组」输入分组名称
- **分配照片到分组**：
  - 默认模式：点击未分组照片，弹出菜单选择目标分组
  - 选择模式：点击「选择分组模式」，依次点击多张照片（变蓝），右键弹出菜单批量分配
- 点击分组内的照片可将其移回未分组

**步骤 ③ - 导出ZIP**
- 切换到「导出ZIP」选项卡
- 查看统计信息确认无误
- 点击「导出为ZIP文件」保存到本地
- 导出的ZIP包含：`photos/` 目录 + `manifest.json`（分组信息）

---

### 二、Web服务器部署

#### 1. 上传到服务器

将 `web/` 目录下的所有文件上传到Apache的Web根目录：

```
/path/to/webroot/
└── photo_selector/          # 注意这个目录名
    ├── config.php
    ├── index.php
    ├── ...
```

#### 2. 配置

编辑 `config.php`，修改以下配置：

```php
define('ADMIN_PASSWORD', 'your_secure_password');  // 修改管理员密码
```

确保以下目录有写入权限（PHP需要写入JSON文件）：
- `data/`
- `photos/`
- `uploads/`

#### 3. 访问

- 用户页面：`http://your-server/photo_selector/`
- 管理后台：`http://your-server/photo_selector/admin/`

---

### 三、完整流程

#### 管理员操作

1. **本地**：运行 Python 管理端 → 导入照片 → 分类分组 → 导出ZIP
2. **Web**：访问 `http://server/photo_selector/admin/`
   - 输入管理员密码登录
   - 点击「上传照片包」
   - 上传步骤1导出的ZIP文件
   - 系统自动为每个分组生成唯一Token
   - 点击「下载所有Token (JSON)」
3. **本地**：在管理端「Token管理」选项卡导入Token JSON
   - 可一键复制Token分发给用户

#### 用户操作

1. 用户访问 `http://server/photo_selector/`
2. 输入收到的Token
3. 浏览该分组的所有照片：
   - 点击照片查看大图
   - 键盘 ← → 切换照片
   - 点击大图可缩放
4. 选择一张最心仪的照片，点击「确认选择」

#### 查看结果

1. **Web**：管理后台 → 查看结果（分组汇总/详细记录）
2. **本地**：下载结果JSON → 管理端「查看结果」选项卡导入

---

## 🔌 API 接口

| 接口 | 方法 | 参数 | 说明 |
|------|------|------|------|
| `api.php?action=photos` | GET | `token=xxx` | 获取某Token对应的照片列表 |
| `api.php?action=select` | POST | `{token, photo}` | 提交照片选择 |
| `api.php?action=results` | GET | `admin=xxx` | 获取选择结果 |
| `api.php?action=upload` | POST | `admin=xxx` + file | 上传ZIP文件 |
| `api.php?action=generate_tokens` | POST | `admin=xxx, upload_id` | 为上传的分组生成Token |
| `api.php?action=export_tokens` | GET | `admin=xxx` | 导出所有Token JSON |
| `api.php?action=export_results` | GET | `admin=xxx` | 导出选择结果 JSON |

---

## ⚙️ 技术细节

### 照片导入规则
1. 扫描文件夹中所有 JPG/JPEG 文件
2. 扫描所有 RAW 文件（CR2, NEF, ARW, DNG等常见格式）
3. 对于每个 RAW 文件，检查是否存在**同名的 JPG 文件**
4. 只有**没有对应 JPG**的 RAW 文件才被导入
5. 所有照片按文件名排序

### Token
- Token 是 16 位随机字符串（大小写字母+数字）
- 长期有效，不会过期
- 每个分组对应一个唯一Token
- Token与管理密码无关

### 数据存储
- **管理端**：无数据库，所有数据在内存中，导出为ZIP
- **Web端**：使用 JSON 文件存储（`tokens.json`, `selections.json`），无需数据库

---

## 🔒 安全

1. **默认管理员密码**：`admin123`（**请务必修改！**）
2. 照片文件通过PHP提供，未做访问控制（Token本身提供基本保护）
3. JSON数据文件通过 `.htaccess` 拒绝直接访问
4. 建议在生产环境配置HTTPS

---

## 📝 常见问题

**Q: 上传ZIP时提示"未找到manifest.json"？**
A: 请确认ZIP是由本系统管理端导出的，包含正确的 `manifest.json`。

**Q: 照片加载慢怎么办？**
A: 管理端导出时会自动将照片缩放到 1920×1080，减小文件大小。如果仍然慢，可以在 `main.py` 中调整 `thumb_size` 参数。

**Q: 如何修改一次能上传的文件大小？**
A: 修改 `.htaccess` 中的 `upload_max_filesize` 和 `post_max_size` 值。

---

## 📄 License

MIT License
