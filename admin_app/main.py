#!/usr/bin/env python3
"""
TYTN Photo Selector - 管理端桌面应用程序
基于 Tkinter 实现照片导入、分组、导出、Token管理及结果查看
"""

import tkinter as tk
from tkinter import ttk, filedialog, messagebox, scrolledtext
import json
import os
import sys
import shutil
import zipfile
import tempfile
import threading
from pathlib import Path
from datetime import datetime
from PIL import Image, ImageTk

# 导入自定义模块
from importer import scan_folder, get_file_info, RAW_EXTENSIONS

# ============================================================
# 常量
# ============================================================
THUMB_SIZE = (120, 120)
APP_NAME = "TYTN 照片选择器 - 管理端"
APP_VERSION = "1.0.0"


# ============================================================
# 工具函数
# ============================================================
def format_timestamp(ts_str):
    """格式化时间戳"""
    try:
        dt = datetime.fromisoformat(ts_str)
        return dt.strftime("%Y-%m-%d %H:%M:%S")
    except:
        return ts_str


# ============================================================
# 照片管理器 - 数据层
# ============================================================
class PhotoManager:
    """管理所有照片数据和分组"""

    def __init__(self):
        self.all_photos = []        # 所有照片文件路径
        self.photo_info = {}        # path -> info dict
        self.groups = {}            # group_name -> [photo_path, ...]
        self.ungrouped = []         # 未分组的照片路径
        self.export_history = []
        self.thumb_cache = {}       # path -> ImageTk.PhotoImage 缓存
        self._thumb_dir = None      # 磁盘缩略图缓存目录

    def import_folder(self, folder_path, progress_callback=None):
        """从文件夹导入照片，同时生成缩略图缓存"""
        files = scan_folder(folder_path)
        self.all_photos = [str(f) for f in files]
        self.photo_info = {}
        self.ungrouped = []
        self.groups = {}
        self.thumb_cache = {}

        # 创建缩略图缓存目录
        self._thumb_dir = Path(tempfile.gettempdir()) / "tytn_photo_selector_thumbs"
        self._thumb_dir.mkdir(parents=True, exist_ok=True)

        total = len(files)
        for i, f in enumerate(files):
            info = get_file_info(f)
            path_str = str(f)
            self.photo_info[path_str] = info
            self.ungrouped.append(path_str)

            # 预生成缩略图并缓存到磁盘
            thumb_path = self._thumb_dir / f"{hash(path_str)}.jpg"
            if not thumb_path.exists():
                try:
                    img = Image.open(path_str)
                    img.thumbnail(THUMB_SIZE, Image.LANCZOS)
                    img.save(str(thumb_path), 'JPEG', quality=70)
                except Exception as e:
                    print(f"生成缩略图失败 {f.name}: {e}")

            if progress_callback:
                progress_callback(i + 1, total, f.name)

        return len(files)

    def get_thumbnail(self, photo_path):
        """获取缓存的缩略图 PhotoImage 对象"""
        if photo_path in self.thumb_cache:
            return self.thumb_cache[photo_path]

        thumb_path = self._thumb_dir / f"{hash(photo_path)}.jpg" if self._thumb_dir else None
        try:
            if thumb_path and thumb_path.exists():
                img = Image.open(str(thumb_path))
            else:
                img = Image.open(photo_path)
                img.thumbnail(THUMB_SIZE, Image.LANCZOS)
            photo = ImageTk.PhotoImage(img)
            self.thumb_cache[photo_path] = photo
            return photo
        except Exception as e:
            print(f"加载缩略图失败: {e}")
            return None

    def open_full_image(self, photo_path):
        """在新窗口中打开完整图片"""
        try:
            img = Image.open(photo_path)
            return img
        except Exception as e:
            print(f"打开图片失败: {e}")
            return None

    def create_group(self, name):
        """创建新分组"""
        if name and name not in self.groups:
            self.groups[name] = []
            return True
        return False

    def delete_group(self, name):
        """删除分组，照片回到未分组"""
        if name in self.groups:
            photos = self.groups[name]
            self.ungrouped.extend(photos)
            del self.groups[name]
            return True
        return False

    def rename_group(self, old_name, new_name):
        """重命名分组"""
        if old_name in self.groups and new_name and new_name not in self.groups:
            self.groups[new_name] = self.groups.pop(old_name)
            return True
        return False

    def add_to_group(self, photo_path, group_name):
        """将照片添加到分组"""
        if group_name not in self.groups:
            return False
        if photo_path in self.ungrouped:
            self.ungrouped.remove(photo_path)
        # 确保照片不在其他组
        for g in self.groups:
            if photo_path in self.groups[g]:
                self.groups[g].remove(photo_path)
        self.groups[group_name].append(photo_path)
        return True

    def remove_from_group(self, photo_path, group_name):
        """从分组移除照片"""
        if group_name in self.groups and photo_path in self.groups[group_name]:
            self.groups[group_name].remove(photo_path)
            self.ungrouped.append(photo_path)
            return True
        return False

    def get_group_photos(self, group_name):
        """获取分组的所有照片"""
        return self.groups.get(group_name, [])

    def get_all_groups(self):
        """获取所有分组名"""
        return list(self.groups.keys())

    def get_photo_count(self):
        return len(self.all_photos)

    def get_grouped_count(self):
        return sum(len(v) for v in self.groups.values())

    def get_ungrouped_count(self):
        return len(self.ungrouped)

    def export_to_zip(self, output_path, thumb_size=(1920, 1080), progress_callback=None,
                      include_ungrouped=True):
        """
        导出为ZIP包
        结构:
        ├── manifest.json     # 分组信息和照片映射
        └── photos/           # 所有照片
        """
        manifest = self._build_manifest(thumb_size, progress_callback, include_ungrouped)
        with tempfile.TemporaryDirectory() as tmpdir:
            tmp = Path(tmpdir)
            # 保存 manifest
            with open(tmp / "manifest.json", 'w', encoding='utf-8') as f:
                json.dump(manifest, f, ensure_ascii=False, indent=2)
            # 复制照片
            photos_dir = tmp / "photos"
            photos_dir.mkdir()
            for orig_path, export_name in manifest['photo_map'].items():
                src = Path(orig_path)
                dst = photos_dir / export_name
                if src.exists():
                    shutil.copy2(str(src), str(dst))
            # 打包ZIP
            with zipfile.ZipFile(output_path, 'w', zipfile.ZIP_DEFLATED) as zf:
                for item in tmp.rglob('*'):
                    if item.is_file():
                        arcname = str(item.relative_to(tmp))
                        zf.write(str(item), arcname)
        return True

    def export_to_json(self, output_path, progress_callback=None, include_ungrouped=True):
        """仅导出 manifest.json（不含照片）"""
        manifest = self._build_manifest(progress_callback=progress_callback,
                                         include_ungrouped=include_ungrouped)
        with open(output_path, 'w', encoding='utf-8') as f:
            json.dump(manifest, f, ensure_ascii=False, indent=2)
        return True

    def _build_manifest(self, thumb_size=(1920, 1080), progress_callback=None,
                        include_ungrouped=True):
        """构建 manifest 字典（导出时通用）"""
        all_export_photos = set()
        for photo_list in self.groups.values():
            for p in photo_list:
                all_export_photos.add(p)
        if include_ungrouped:
            for p in self.ungrouped:
                all_export_photos.add(p)

        total = len(all_export_photos)
        i = 0
        photo_map = {}
        for photo_path in all_export_photos:
            i += 1
            src = Path(photo_path)
            dst_name = src.name
            counter = 1
            while dst_name in photo_map.values():
                dst_name = f"{src.stem}_{counter}{src.suffix}"
                counter += 1
            photo_map[photo_path] = dst_name
            if progress_callback:
                progress_callback(i, total, src.name)

        groups_data = {}
        for group_name, photo_list in self.groups.items():
            groups_data[group_name] = [
                {"original_name": self.photo_info.get(p, {}).get('name', os.path.basename(p)),
                 "export_name": photo_map[p]}
                for p in photo_list
            ]
        ungrouped_data = []
        if include_ungrouped:
            ungrouped_data = [
                {"original_name": self.photo_info.get(p, {}).get('name', os.path.basename(p)),
                 "export_name": photo_map[p]}
                for p in self.ungrouped
            ]

        return {
            "version": APP_VERSION,
            "export_time": datetime.now().isoformat(),
            "total_photos": len(all_export_photos),
            "total_groups": len(self.groups),
            "groups": groups_data,
            "ungrouped": ungrouped_data,
            "photo_map": photo_map,
        }

    def import_from_json(self, json_path):
        """从 manifest.json 导入分组配置，照片指向原盘路径"""
        with open(json_path, 'r', encoding='utf-8') as f:
            manifest = json.load(f)

        self.all_photos = []
        self.photo_info = {}
        self.groups = {}
        self.ungrouped = []
        self.thumb_cache = {}

        # photo_map: {original_path: export_name}
        photo_map = manifest.get('photo_map', {})
        reverse_map = {v: k for k, v in photo_map.items()}  # export_name -> original_path

        missing_photos = []
        # 检查原盘文件是否存在
        for orig_path in photo_map:
            if Path(orig_path).exists():
                self.all_photos.append(orig_path)
                info = get_file_info(orig_path)
                self.photo_info[orig_path] = info
            else:
                missing_photos.append(orig_path)

        # 恢复分组
        groups_data = manifest.get('groups', {})
        for group_name, photo_list in groups_data.items():
            self.groups[group_name] = []
            for item in photo_list:
                orig = photo_map.get(item['export_name'])
                # 用 export_name 反向查找原路径
                for k, v in photo_map.items():
                    if v == item['export_name']:
                        orig = k
                        break
                if orig and Path(orig).exists():
                    self.groups[group_name].append(orig)

        # 收集已分组的照片
        grouped_set = set()
        for pl in self.groups.values():
            grouped_set.update(pl)
        # 未分组的
        for orig_path in self.all_photos:
            if orig_path not in grouped_set:
                self.ungrouped.append(orig_path)

        # 重新生成缩略图缓存目录
        self._thumb_dir = Path(tempfile.gettempdir()) / "tytn_photo_selector_thumbs"
        self._thumb_dir.mkdir(parents=True, exist_ok=True)

        return {
            'total': len(self.all_photos),
            'missing': missing_photos,
            'groups': len(self.groups),
        }

    def import_from_zip(self, zip_path):
        """从ZIP导入，照片解压到临时目录使用"""
        extract_base = Path(tempfile.gettempdir()) / "tytn_zip_imports"
        extract_to = extract_base / f"import_{datetime.now().strftime('%Y%m%d_%H%M%S')}"
        extract_to.mkdir(parents=True, exist_ok=True)

        with zipfile.ZipFile(zip_path, 'r') as zf:
            zf.extractall(str(extract_to))

        manifest_path = extract_to / "manifest.json"
        if not manifest_path.exists():
            raise FileNotFoundError("ZIP文件中未找到 manifest.json")

        with open(str(manifest_path), 'r', encoding='utf-8') as f:
            manifest = json.load(f)

        self.all_photos = []
        self.photo_info = {}
        self.groups = {}
        self.ungrouped = []
        self.thumb_cache = {}

        photos_dir = extract_to / "photos"
        photo_map = manifest.get('photo_map', {})

        # 导入照片（来自ZIP内的 photos/）
        for orig_path, export_name in photo_map.items():
            photo_file = photos_dir / export_name
            if photo_file.exists():
                path_str = str(photo_file)
                self.all_photos.append(path_str)
                self.photo_info[path_str] = {
                    'name': os.path.basename(orig_path),
                    'stem': Path(orig_path).stem,
                    'suffix': photo_file.suffix.lower(),
                    'size_mb': round(photo_file.stat().st_size / (1024 * 1024), 2),
                    'path': path_str,
                    'is_raw': False,
                }

        # 恢复分组
        groups_data = manifest.get('groups', {})
        for group_name, photo_list in groups_data.items():
            self.groups[group_name] = []
            for item in photo_list:
                export_name = item['export_name']
                for orig_path, en in photo_map.items():
                    if en == export_name:
                        photo_file = photos_dir / export_name
                        if photo_file.exists():
                            self.groups[group_name].append(str(photo_file))
                        break

        grouped_set = set()
        for pl in self.groups.values():
            grouped_set.update(pl)
        for path_str in self.all_photos:
            if path_str not in grouped_set:
                self.ungrouped.append(path_str)

        # 缩略图
        self._thumb_dir = Path(tempfile.gettempdir()) / "tytn_photo_selector_thumbs"
        self._thumb_dir.mkdir(parents=True, exist_ok=True)

        return {
            'total': len(self.all_photos),
            'groups': len(self.groups),
            'extract_path': str(extract_to),
        }


# ============================================================
# 可拖动照片标签 - 支持点击分配分组
# ============================================================
class PhotoLabel(tk.Frame):
    """显示照片缩略图的标签 - 使用缓存缩略图，支持双击预览"""

    def __init__(self, parent, photo_path, manager, thumb_size=THUMB_SIZE,
                 on_click=None, on_double_click=None, **kwargs):
        super().__init__(parent, **kwargs)
        self.photo_path = photo_path
        self.manager = manager
        self.thumb_size = thumb_size
        self.selected = False
        self.on_click = on_click
        self.on_double_click = on_double_click
        self._img_tk = None

        self.configure(borderwidth=2, relief="raised", bg="#f0f0f0")
        self.label = tk.Label(self, text="", bg="#f0f0f0")
        self.label.pack(padx=2, pady=2)

        name = os.path.basename(photo_path)
        if len(name) > 20:
            name = name[:17] + "..."
        self.name_label = tk.Label(self, text=name,
                                   wraplength=thumb_size[0], font=("Arial", 7),
                                   bg="#f0f0f0", fg="#555")
        self.name_label.pack(padx=2, pady=(0, 2))

        self.load_thumbnail()

        # 绑定事件
        if on_click:
            for widget in (self, self.label, self.name_label):
                widget.bind("<Button-1>", lambda e: on_click(self.photo_path))
        if on_double_click:
            for widget in (self, self.label, self.name_label):
                widget.bind("<Double-Button-1>", lambda e: on_double_click(self.photo_path))

    def load_thumbnail(self):
        """从缓存加载缩略图"""
        photo = self.manager.get_thumbnail(self.photo_path)
        if photo:
            self._img_tk = photo
            self.label.config(image=self._img_tk)
        else:
            self.label.config(text="无法加载", font=("Arial", 10), width=10, height=6)

    def set_selected(self, selected):
        """设置选中状态"""
        self.selected = selected
        bg = "#3498db" if selected else "#f0f0f0"
        fg = "white" if selected else "#555"
        self.configure(bg=bg)
        self.label.configure(bg=bg)
        self.name_label.configure(bg=bg, fg=fg)


# ============================================================
# 主应用程序
# ============================================================
class PhotoSelectorApp:
    def __init__(self, root):
        self.root = root
        self.root.title(APP_NAME)
        self.root.geometry("1200x750")
        self.root.minsize(900, 600)

        # 数据管理器
        self.manager = PhotoManager()

        # 当前选中的照片
        self.selected_photo = None
        self.selected_group = None
        # 缩略图缓存
        self._thumb_cache = {}
        # 所有PhotoLabel小部件的引用
        self._photo_labels = []

        # 设置样式
        self.setup_styles()

        # 创建UI
        self.create_menu()
        self.create_notebook()
        self.create_import_tab()
        self.create_import_data_tab()
        self.create_group_tab()
        self.create_export_tab()
        self.create_token_tab()
        self.create_results_tab()

        # 状态栏
        self.status_bar = ttk.Label(root, text="就绪", relief="sunken", anchor="w")
        self.status_bar.pack(side="bottom", fill="x")

    def setup_styles(self):
        style = ttk.Style()
        style.theme_use('clam')
        style.configure('TButton', padding=6)
        style.configure('TLabel', padding=2)
        style.configure('Header.TLabel', font=('Arial', 12, 'bold'))

    def set_status(self, text):
        self.status_bar.config(text=text)
        self.root.update_idletasks()

    # ========================================================
    # 菜单栏
    # ========================================================
    def create_menu(self):
        menubar = tk.Menu(self.root)
        self.root.config(menu=menubar)

        file_menu = tk.Menu(menubar, tearoff=0)
        file_menu.add_command(label="导入文件夹...", command=lambda: self.notebook.select(0))
        file_menu.add_command(label="导出ZIP...", command=lambda: self.notebook.select(2))
        file_menu.add_separator()
        file_menu.add_command(label="退出", command=self.root.quit)
        menubar.add_cascade(label="文件", menu=file_menu)

        help_menu = tk.Menu(menubar, tearoff=0)
        help_menu.add_command(label="关于", command=self.show_about)
        menubar.add_cascade(label="帮助", menu=help_menu)

    def show_about(self):
        messagebox.showinfo("关于", f"{APP_NAME}\n版本 {APP_VERSION}\n\n照片选择与管理工具")

    # ========================================================
    # 选项卡面板
    # ========================================================
    def create_notebook(self):
        self.notebook = ttk.Notebook(self.root)
        self.notebook.pack(fill="both", expand=True, padx=5, pady=5)
        # 绑定切换事件
        self.notebook.bind("<<NotebookTabChanged>>", self.on_tab_changed)

    def on_tab_changed(self, event=None):
        """选项卡切换时刷新内容"""
        tab_id = self.notebook.index(self.notebook.select())
        if tab_id == 2:  # 分组标签
            self.refresh_group_tab()
        elif tab_id == 4:  # Token标签
            self.refresh_token_tab()

    # ========================================================
    # 选项卡1: 导入照片
    # ========================================================
    def create_import_tab(self):
        self.import_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.import_frame, text="📁 导入照片")

        # 顶部控制区
        control_frame = ttk.Frame(self.import_frame)
        control_frame.pack(fill="x", padx=10, pady=10)

        ttk.Label(control_frame, text="选择包含照片的文件夹：", style="Header.TLabel").pack(anchor="w")
        ttk.Label(control_frame, text="将自动扫描JPG文件，无对应JPG的RAW文件也会被导入",
                  font=("Arial", 9), foreground="#666").pack(anchor="w", pady=(0, 5))

        path_frame = ttk.Frame(control_frame)
        path_frame.pack(fill="x", pady=5)

        self.import_path_var = tk.StringVar()
        ttk.Entry(path_frame, textvariable=self.import_path_var, width=60).pack(side="left", padx=(0, 5))
        ttk.Button(path_frame, text="浏览...", command=self.browse_import_folder).pack(side="left", padx=5)
        ttk.Button(path_frame, text="开始导入", command=self.do_import).pack(side="left", padx=5)

        # 进度条
        self.import_progress = ttk.Progressbar(control_frame, mode='determinate')
        self.import_progress.pack(fill="x", pady=5)
        self.import_progress_label = ttk.Label(control_frame, text="")
        self.import_progress_label.pack()

        # 统计信息
        stats_frame = ttk.LabelFrame(self.import_frame, text="导入统计", padding=10)
        stats_frame.pack(fill="x", padx=10, pady=5)

        self.stats_text = tk.Text(stats_frame, height=6, font=("Arial", 10), state="disabled")
        self.stats_text.pack(fill="x")

        # 预览区域
        preview_frame = ttk.LabelFrame(self.import_frame, text="照片预览", padding=10)
        preview_frame.pack(fill="both", expand=True, padx=10, pady=5)

        preview_canvas = tk.Canvas(preview_frame, bg="white")
        scrollbar = ttk.Scrollbar(preview_frame, orient="vertical", command=preview_canvas.yview)
        self.import_preview_inner = ttk.Frame(preview_canvas)

        self.import_preview_inner.bind("<Configure>",
                                       lambda e: preview_canvas.configure(scrollregion=preview_canvas.bbox("all")))
        preview_canvas.create_window((0, 0), window=self.import_preview_inner, anchor="nw")
        preview_canvas.configure(yscrollcommand=scrollbar.set)

        preview_canvas.pack(side="left", fill="both", expand=True)
        scrollbar.pack(side="right", fill="y")

        # 滚轮支持
        def _on_mousewheel(event):
            preview_canvas.yview_scroll(int(-1 * (event.delta / 120)), "units")
        preview_canvas.bind("<MouseWheel>", _on_mousewheel)

    def browse_import_folder(self):
        folder = filedialog.askdirectory(title="选择照片文件夹")
        if folder:
            self.import_path_var.set(folder)

    def do_import(self):
        folder = self.import_path_var.get()
        if not folder:
            messagebox.showwarning("提示", "请先选择文件夹")
            return

        if not os.path.isdir(folder):
            messagebox.showerror("错误", "文件夹路径无效")
            return

        def import_thread():
            try:
                count = self.manager.import_folder(folder, self.import_progress_callback)
                self.root.after(0, self.import_completed, count, folder)
            except Exception as e:
                self.root.after(0, lambda: messagebox.showerror("导入错误", str(e)))

        self.import_progress['value'] = 0
        self.import_progress_label.config(text="正在导入...")
        thread = threading.Thread(target=import_thread, daemon=True)
        thread.start()

    def import_progress_callback(self, current, total, name):
        self.root.after(0, lambda: self.import_progress.configure(maximum=total, value=current))
        self.root.after(0, lambda: self.import_progress_label.config(
            text=f"正在处理: {current}/{total} - {name}"))

    def import_completed(self, count, folder):
        self.import_progress_label.config(text=f"导入完成！共 {count} 个文件")
        self.set_status(f"已从 {folder} 导入 {count} 个文件")

        # 显示统计
        stats = self.manager.photo_info
        jpg_count = sum(1 for v in stats.values() if not v['is_raw'])
        raw_count = sum(1 for v in stats.values() if v['is_raw'])

        self.stats_text.config(state="normal")
        self.stats_text.delete(1.0, tk.END)
        self.stats_text.insert(tk.END, f"导入文件夹: {folder}\n")
        self.stats_text.insert(tk.END, f"照片总数: {count}\n")
        self.stats_text.insert(tk.END, f"  JPG文件: {jpg_count}\n")
        self.stats_text.insert(tk.END, f"  孤立的RAW文件: {raw_count}\n")
        self.stats_text.insert(tk.END, f"  已创建空分组: 0\n")
        self.stats_text.config(state="disabled")

        # 显示预览缩略图
        for w in self.import_preview_inner.winfo_children():
            w.destroy()

        row, col = 0, 0
        max_cols = 8
        for photo_path in self.manager.all_photos[:100]:  # 最多显示100张预览
            label = PhotoLabel(self.import_preview_inner, photo_path, self.manager, (80, 80))
            label.grid(row=row, column=col, padx=3, pady=3, sticky="n")
            col += 1
            if col >= max_cols:
                col = 0
                row += 1

        if count > 100:
            ttk.Label(self.import_preview_inner,
                      text=f"...以及另外 {count - 100} 张照片").grid(row=row + 1, column=0, columnspan=max_cols)

        messagebox.showinfo("导入完成", f"成功导入 {count} 张照片！\n现在可以前往「管理分组」选项卡进行分类。")

    # ========================================================
    # 选项卡2: 管理分组 - 左=未分组池, 右=分组内容
    # ========================================================
    def create_group_tab(self):
        self.group_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.group_frame, text="📂 管理分组")

        # 顶部工具栏
        toolbar = ttk.Frame(self.group_frame)
        toolbar.pack(fill="x", padx=10, pady=(10, 0))

        ttk.Label(toolbar, text="📁 分组名称:").pack(side="left", padx=(0, 5))
        self.group_name_var = tk.StringVar()
        ttk.Entry(toolbar, textvariable=self.group_name_var, width=18).pack(side="left", padx=(0, 5))
        ttk.Button(toolbar, text="➕ 新建", command=self.create_group_dialog).pack(side="left", padx=2)
        ttk.Button(toolbar, text="📋 批量新建", command=self.batch_create_groups_dialog).pack(side="left", padx=2)
        ttk.Separator(toolbar, orient="vertical").pack(side="left", fill="y", padx=8)

        # 批量操作区
        self.batch_frame = ttk.Frame(toolbar)
        self.batch_frame.pack(side="left")
        self.batch_assign_btn = ttk.Button(self.batch_frame, text="📥 批量移入分组...",
                                           command=self.enter_select_mode)
        self.batch_assign_btn.pack(side="left", padx=2)
        self.cancel_select_btn = ttk.Button(self.batch_frame, text="✕ 取消选择",
                                            command=self.exit_select_mode)
        self.clear_sel_btn = ttk.Button(self.batch_frame, text="清除选中",
                                        command=self.clear_selection)
        # 默认隐藏批量操作的按钮
        self.cancel_select_btn.pack_forget()
        self.clear_sel_btn.pack_forget()

        # 操作提示
        self.group_hint = ttk.Label(toolbar,
            text="💡 单击→大图预览 | 右键→选组 | 多选模式→批量移入",
            font=("Arial", 9), foreground="#888")
        self.group_hint.pack(side="right", padx=5)

        ttk.Separator(self.group_frame, orient="horizontal").pack(fill="x", padx=10, pady=5)

        # 主布局：左右 PanedWindow
        paned = ttk.PanedWindow(self.group_frame, orient="horizontal")
        paned.pack(fill="both", expand=True, padx=10, pady=(0, 10))

        # ========== 左侧：未分组照片池 ==========
        left_frame = ttk.LabelFrame(paned, text="📦 未分组照片池", padding=5)
        paned.add(left_frame, weight=1)

        # 统计标签
        self.ungrouped_stats = ttk.Label(left_frame, text="", font=("Arial", 9))
        self.ungrouped_stats.pack(anchor="w", padx=5, pady=(0, 5))

        left_canvas = tk.Canvas(left_frame, bg="white", highlightthickness=0)
        left_scrollbar = ttk.Scrollbar(left_frame, orient="vertical", command=left_canvas.yview)
        self.ungrouped_inner = tk.Frame(left_canvas, bg="white")

        self.ungrouped_inner.bind("<Configure>",
            lambda e: left_canvas.configure(scrollregion=left_canvas.bbox("all")))
        left_canvas.create_window((0, 0), window=self.ungrouped_inner, anchor="nw")
        left_canvas.configure(yscrollcommand=left_scrollbar.set)

        left_canvas.pack(side="left", fill="both", expand=True)
        left_scrollbar.pack(side="right", fill="y")

        # 滚轮支持
        def _on_mousewheel_left(event):
            left_canvas.yview_scroll(int(-1 * (event.delta / 120)), "units")
        left_canvas.bind("<MouseWheel>", _on_mousewheel_left)

        # ========== 右侧：分组内容展示 ==========
        right_frame = ttk.LabelFrame(paned, text="📂 分组内容", padding=5)
        paned.add(right_frame, weight=2)

        self.right_canvas = tk.Canvas(right_frame, bg="white", highlightthickness=0)
        self.right_scrollbar = ttk.Scrollbar(right_frame, orient="vertical", command=self.right_canvas.yview)
        self.groups_inner = ttk.Frame(self.right_canvas)

        self.groups_inner.bind("<Configure>",
            lambda e: self.right_canvas.configure(scrollregion=self.right_canvas.bbox("all")))
        self.right_canvas.create_window((0, 0), window=self.groups_inner, anchor="nw")
        self.right_canvas.configure(yscrollcommand=self.right_scrollbar.set)

        self.right_canvas.pack(side="left", fill="both", expand=True)
        self.right_scrollbar.pack(side="right", fill="y")

        # 滚轮支持
        def _on_mousewheel_right(event):
            self.right_canvas.yview_scroll(int(-1 * (event.delta / 120)), "units")
        self.right_canvas.bind("<MouseWheel>", _on_mousewheel_right)

        # 初始化状态
        self._photo_labels_left = []   # 左侧的 PhotoLabel 列表
        self._select_mode = False

    def refresh_group_tab(self):
        """刷新整个分组标签页"""
        self.refresh_ungrouped()
        self.refresh_groups()

    def refresh_ungrouped(self):
        """刷新左侧未分组区域"""
        for w in self.ungrouped_inner.winfo_children():
            w.destroy()
        self._photo_labels_left = []

        # 更新统计
        count = self.manager.get_ungrouped_count()
        self.ungrouped_stats.config(
            text=f"共 {count} 张未分组照片  |  单击→大图  右键→选组"
        )

        if not self.manager.ungrouped:
            ttk.Label(self.ungrouped_inner, text="✨ 所有照片已分配完毕",
                      font=("Arial", 12), foreground="#aaa", bg="white").pack(expand=True, pady=40)
            return

        row, col = 0, 0
        max_cols = 3
        for photo_path in self.manager.ungrouped:
            label = PhotoLabel(
                self.ungrouped_inner, photo_path, self.manager,
                on_click=self._on_left_click,
                on_double_click=self.on_ungrouped_click
            )
            # 右键绑定：选择模式下批量移入选中照片，否则单张选组
            for widget in (label, label.label, label.name_label):
                widget.bind("<Button-3>",
                    lambda e, p=photo_path: self._on_right_click(p))

            label.grid(row=row, column=col, padx=4, pady=4, sticky="n")
            self._photo_labels_left.append(label)
            col += 1
            if col >= max_cols:
                col = 0
                row += 1

    def refresh_groups(self):
        """刷新右侧所有分组内容"""
        for w in self.groups_inner.winfo_children():
            w.destroy()

        groups = self.manager.get_all_groups()
        if not groups:
            ttk.Label(self.groups_inner, text="暂无分组，请先在顶部创建",
                      font=("Arial", 12), foreground="#aaa", bg="white").pack(expand=True, pady=40)
            return

        for group_name in groups:
            self._create_group_section(self.groups_inner, group_name)

    def _create_group_section(self, parent, group_name):
        """创建一个分组的可视化区块"""
        frame = ttk.LabelFrame(parent, text="", padding=8)
        frame.pack(fill="x", padx=5, pady=4)

        # 分组头部
        header = ttk.Frame(frame)
        header.pack(fill="x")

        title = ttk.Label(header, text=f"📁 {group_name}",
                          font=("Arial", 11, "bold"))
        title.pack(side="left")

        count_label = ttk.Label(header,
            text=f"({len(self.manager.get_group_photos(group_name))} 张)",
            font=("Arial", 9), foreground="#888")
        count_label.pack(side="left", padx=(5, 10))

        # 操作按钮
        ttk.Button(header, text="✏️", width=3,
                   command=lambda n=group_name: self.rename_group_dialog(n)).pack(side="right", padx=1)
        ttk.Button(header, text="🗑️", width=3,
                   command=lambda n=group_name: self.delete_group_dialog(n)).pack(side="right", padx=1)
        ttk.Button(header, text="⬆️ 全部移出", width=10,
                   command=lambda n=group_name: self.remove_all_from_group(n)).pack(side="right", padx=2)

        # 照片网格
        photos_frame = ttk.Frame(frame)
        photos_frame.pack(fill="x", pady=(5, 0))

        photos = self.manager.get_group_photos(group_name)
        if not photos:
            ttk.Label(photos_frame, text="(空分组，点击左侧照片可移入)",
                      font=("Arial", 9), foreground="#bbb").pack(anchor="w", padx=5, pady=5)
        else:
            row, col = 0, 0
            max_cols = 6
            for photo_path in photos:
                label = PhotoLabel(
                    photos_frame, photo_path, self.manager,
                    on_click=lambda p=photo_path, g=group_name: self.on_group_photo_click(p, g),
                    on_double_click=self.show_full_preview
                )
                label.grid(row=row, column=col, padx=3, pady=3, sticky="n")
                col += 1
                if col >= max_cols:
                    col = 0
                    row += 1

    # ========== 交互逻辑 ==========

    def on_ungrouped_click(self, photo_path):
        """点击左侧未分组照片 → 弹出分组选择菜单"""
        if self._select_mode:
            # 选择模式：切换选中状态
            for label in self._photo_labels_left:
                if label.photo_path == photo_path:
                    label.set_selected(not label.selected)
                    break
            return

        # 普通模式：直接弹出分组选择
        self.show_group_selection_menu(photo_path)

    def on_group_photo_click(self, photo_path, group_name):
        """点击分组内的照片 → 移回未分组"""
        self.manager.remove_from_group(photo_path, group_name)
        self.refresh_group_tab()
        self.set_status(f"已从「{group_name}」移出 → 未分组")

    def show_full_preview(self, photo_path):
        """双击照片打开大图预览窗口，支持旋转和ESC退出"""
        img = self.manager.open_full_image(photo_path)
        if not img:
            messagebox.showerror("错误", "无法打开图片")
            return

        preview = tk.Toplevel(self.root)
        preview.title(os.path.basename(photo_path))
        preview.geometry("900x700")
        preview.transient(self.root)

        # 当前旋转角度
        angle = 0
        original_img = img.copy()

        def update_display():
            """重新显示图片（应用旋转）"""
            nonlocal angle
            img_copy = original_img.copy()
            if angle != 0:
                img_copy = img_copy.rotate(angle, expand=True, resample=Image.BICUBIC)
            screen_w = preview.winfo_width() - 40 or 850
            screen_h = preview.winfo_height() - 100 or 600
            img_copy.thumbnail((screen_w, screen_h), Image.LANCZOS)
            photo = ImageTk.PhotoImage(img_copy)
            label.config(image=photo)
            label.image = photo

        def rotate_cw():
            nonlocal angle
            angle = (angle + 90) % 360
            update_display()

        def rotate_ccw():
            nonlocal angle
            angle = (angle - 90) % 360
            update_display()

        def on_key(event):
            if event.keysym == "Escape":
                preview.destroy()
            elif event.keysym == "r" or event.keysym == "R":
                rotate_cw()
            elif event.keysym == "Left":
                preview.destroy()
                self._preview_prev_photo(photo_path)
            elif event.keysym == "Right":
                preview.destroy()
                self._preview_next_photo(photo_path)

        preview.bind("<Key>", on_key)
        preview.focus_set()

        # 图片显示
        screen_w = 850
        screen_h = 600
        img_copy = img.copy()
        img_copy.thumbnail((screen_w, screen_h), Image.LANCZOS)
        photo = ImageTk.PhotoImage(img_copy)

        label = tk.Label(preview, image=photo, bg="#1a1a1a")
        label.image = photo  # 保持引用
        label.pack(fill="both", expand=True)

        # 底部工具栏
        info_frame = ttk.Frame(preview)
        info_frame.pack(fill="x", padx=10, pady=5)
        ttk.Label(info_frame, text=f"📷 {os.path.basename(photo_path)}").pack(side="left")
        try:
            size = os.path.getsize(photo_path) / (1024 * 1024)
            ttk.Label(info_frame, text=f"({size:.1f} MB)").pack(side="left", padx=10)
        except:
            pass

        # 旋转按钮
        ttk.Button(info_frame, text="↺ 左旋", command=rotate_ccw, width=8).pack(side="left", padx=2)
        ttk.Button(info_frame, text="↻ 右旋", command=rotate_cw, width=8).pack(side="left", padx=2)

        ttk.Label(info_frame, text="  ESC关闭  R旋转  ← →切照片", font=("Arial", 8),
                  foreground="#999").pack(side="left", padx=10)

        ttk.Button(info_frame, text="关闭", command=preview.destroy).pack(side="right")

        # 窗口大小变化时重新适配
        preview.bind("<Configure>", lambda e: update_display())

    def _on_left_click(self, photo_path):
        """左键单击：选择模式下切换选中，否则打开大图"""
        if self._select_mode:
            for label in self._photo_labels_left:
                if label.photo_path == photo_path:
                    label.set_selected(not label.selected)
                    break
        else:
            self.show_full_preview(photo_path)

    def _on_right_click(self, photo_path):
        """右键点击照片：选择模式下批量移入，否则单张选组"""
        if self._select_mode:
            # 选择模式：收集所有已选中的照片
            selected = [l.photo_path for l in self._photo_labels_left if l.selected]
            # 如果当前照片没被选中，单独处理它
            if photo_path not in selected:
                self.show_group_selection_menu(photo_path)
                return
            if not selected:
                self.show_group_selection_menu(photo_path)
                return
            # 弹出选组菜单，批量移入
            groups = self.manager.get_all_groups()
            if not groups:
                result = messagebox.askyesno("提示", "暂无分组，是否创建新分组？")
                if result:
                    self._batch_create_and_assign(selected)
                return
            menu = tk.Menu(self.root, tearoff=0)
            for g in groups:
                menu.add_command(label=f"📁 {g}（移入 {len(selected)} 张）",
                    command=lambda n=g: self.batch_assign(selected, n))
            menu.add_separator()
            menu.add_command(label="🆕 新建分组并放入...",
                command=lambda: self._batch_create_and_assign(selected))
            try:
                pos = self.root.winfo_pointerx(), self.root.winfo_pointery()
                menu.tk_popup(*pos)
            finally:
                menu.grab_release()
        else:
            # 普通模式：单张选组
            self.show_group_selection_menu(photo_path)

    def show_group_selection_menu(self, photo_path):
        """显示分组选择弹出菜单"""
        groups = self.manager.get_all_groups()
        if not groups:
            result = messagebox.askyesno("提示", "暂无分组，是否创建新分组？")
            if result:
                self.create_group_and_assign(photo_path)
            return

        menu = tk.Menu(self.root, tearoff=0)
        for g in groups:
            menu.add_command(label=g,
                command=lambda n=g, p=photo_path: self.assign_photo_to_group(p, n))
        menu.add_separator()
        menu.add_command(label="🆕 新建分组并放入...",
            command=lambda p=photo_path: self.create_group_and_assign(p))
        try:
            pos = self.root.winfo_pointerx(), self.root.winfo_pointery()
            menu.tk_popup(*pos)
        finally:
            menu.grab_release()

    def assign_photo_to_group(self, photo_path, group_name):
        self.manager.add_to_group(photo_path, group_name)
        self.refresh_group_tab()
        self.set_status(f"已分配到「{group_name}」")

    def create_group_and_assign(self, photo_path=None):
        dialog = tk.Toplevel(self.root)
        dialog.title("新建分组")
        dialog.geometry("380x160")
        dialog.resizable(False, False)
        dialog.transient(self.root)
        dialog.grab_set()

        ttk.Label(dialog, text="请输入分组名称：", font=("Arial", 11)).pack(pady=(20, 5))
        name_var = tk.StringVar()
        entry = ttk.Entry(dialog, textvariable=name_var, width=30, font=("Arial", 11))
        entry.pack(pady=5, padx=20)
        entry.focus_set()

        def do_confirm():
            name = name_var.get().strip()
            if not name:
                messagebox.showwarning("提示", "分组名不能为空")
                return
            if name in self.manager.groups:
                messagebox.showwarning("提示", "分组名已存在")
                return
            self.manager.create_group(name)
            if photo_path:
                self.manager.add_to_group(photo_path, name)
            dialog.destroy()
            self.refresh_group_tab()

        btn_frame = ttk.Frame(dialog)
        btn_frame.pack(pady=15)
        ttk.Button(btn_frame, text="确定", command=do_confirm, width=12).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="取消", command=dialog.destroy, width=12).pack(side="left", padx=5)
        dialog.bind("<Return>", lambda e: do_confirm())

    def create_group_dialog(self):
        name = self.group_name_var.get().strip()
        if name:
            if name in self.manager.groups:
                messagebox.showwarning("提示", "分组名已存在")
                return
            self.manager.create_group(name)
            self.group_name_var.set("")
            self.refresh_group_tab()
            self.set_status(f"已创建分组「{name}」")
        else:
            self.create_group_and_assign(None)

    def batch_create_groups_dialog(self):
        """批量新建分组：一行一个分组名"""
        dialog = tk.Toplevel(self.root)
        dialog.title("批量新建分组")
        dialog.geometry("400x300")
        dialog.resizable(True, True)
        dialog.transient(self.root)
        dialog.grab_set()

        ttk.Label(dialog, text="每行输入一个分组名称（Ctrl+Enter 提交）：", font=("Arial", 11)).pack(
            anchor="w", padx=15, pady=(15, 5))

        text = tk.Text(dialog, height=8, font=("Arial", 10))
        text.pack(fill="both", expand=True, padx=15, pady=5)
        text.focus_set()

        def do_confirm():
            names = text.get("1.0", tk.END).strip().splitlines()
            names = [n.strip() for n in names if n.strip()]
            if not names:
                messagebox.showwarning("提示", "请输入至少一个分组名")
                return
            created = 0
            skipped = 0
            for name in names:
                if name in self.manager.groups:
                    skipped += 1
                else:
                    self.manager.create_group(name)
                    created += 1
            dialog.destroy()
            self.refresh_group_tab()
            self.set_status(f"批量新建完成：成功 {created} 个" +
                          (f"，{skipped} 个已存在跳过" if skipped else ""))

        btn_frame = ttk.Frame(dialog)
        btn_frame.pack(fill="x", padx=15, pady=10)
        ttk.Button(btn_frame, text="确定创建", command=do_confirm, width=12).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="取消", command=dialog.destroy, width=12).pack(side="left", padx=5)
        dialog.bind("<Control-Return>", lambda e: do_confirm())

    def _preview_prev_photo(self, current_path):
        """大图预览中切换到上一张"""
        all_photos = self.manager.all_photos
        try:
            idx = all_photos.index(current_path)
            if idx > 0:
                self.show_full_preview(all_photos[idx - 1])
        except ValueError:
            pass

    def _preview_next_photo(self, current_path):
        """大图预览中切换到下一张"""
        all_photos = self.manager.all_photos
        try:
            idx = all_photos.index(current_path)
            if idx < len(all_photos) - 1:
                self.show_full_preview(all_photos[idx + 1])
        except ValueError:
            pass

    def rename_group_dialog(self, old_name):
        dialog = tk.Toplevel(self.root)
        dialog.title("重命名分组")
        dialog.geometry("380x140")
        dialog.resizable(False, False)
        dialog.transient(self.root)
        dialog.grab_set()

        ttk.Label(dialog, text=f"将「{old_name}」重命名为：", font=("Arial", 11)).pack(pady=(20, 5))
        name_var = tk.StringVar(value=old_name)
        entry = ttk.Entry(dialog, textvariable=name_var, width=30, font=("Arial", 11))
        entry.pack(pady=5, padx=20)
        entry.select_range(0, tk.END)
        entry.focus_set()

        def do_confirm():
            new_name = name_var.get().strip()
            if not new_name or new_name == old_name:
                dialog.destroy()
                return
            if new_name in self.manager.groups:
                messagebox.showwarning("提示", "分组名已存在")
                return
            self.manager.rename_group(old_name, new_name)
            dialog.destroy()
            self.refresh_group_tab()

        btn_frame = ttk.Frame(dialog)
        btn_frame.pack(pady=10)
        ttk.Button(btn_frame, text="确定", command=do_confirm, width=12).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="取消", command=dialog.destroy, width=12).pack(side="left", padx=5)
        dialog.bind("<Return>", lambda e: do_confirm())

    def delete_group_dialog(self, name):
        count = len(self.manager.get_group_photos(name))
        result = messagebox.askyesno("确认删除",
            f"确定要删除分组「{name}」吗？\n其中的 {count} 张照片将回到未分组。")
        if result:
            self.manager.delete_group(name)
            self.refresh_group_tab()
            self.set_status(f"已删除分组「{name}」")

    def remove_all_from_group(self, group_name):
        photos = self.manager.get_group_photos(group_name).copy()
        if not photos:
            return
        result = messagebox.askyesno("确认",
            f"将「{group_name}」中的 {len(photos)} 张照片全部移回未分组？")
        if result:
            for p in photos:
                self.manager.remove_from_group(p, group_name)
            self.refresh_group_tab()
            self.set_status(f"已将 {len(photos)} 张照片移回未分组")

    def enter_select_mode(self):
        """进入批量选择模式"""
        self._select_mode = True

        # 显示批量操作按钮
        self.cancel_select_btn.pack(side="left", padx=2)
        self.clear_sel_btn.pack(side="left", padx=2)
        self.batch_assign_btn.config(text="📥 移入分组...", command=self._batch_assign_prompt)

        self.set_status("🔍 选择模式：点击多张照片(变蓝)，然后点击「移入分组」选择目标组")
        self.group_hint.config(text="💡 点击照片选中(变蓝)，然后点「移入分组」→选组")

        # 状态栏添加退出按钮
        for w in self.status_bar.winfo_children():
            if isinstance(w, ttk.Button):
                w.destroy()
        exit_btn = ttk.Button(self.status_bar, text="退出选择模式",
                              command=self.exit_select_mode)
        exit_btn.pack(side="right")

    def _batch_assign_prompt(self):
        """批量移入分组时的选组提示"""
        selected = [l.photo_path for l in self._photo_labels_left if l.selected]
        if not selected:
            messagebox.showinfo("提示", "请先在左侧点击照片选中它们（选中后边框变蓝）")
            return

        groups = self.manager.get_all_groups()
        if not groups:
            result = messagebox.askyesno("提示", "暂无分组，是否创建新分组？")
            if result:
                self.create_group_and_assign()
            return

        menu = tk.Menu(self.root, tearoff=0)
        for g in groups:
            menu.add_command(label=f"📁 {g}",
                command=lambda n=g: self.batch_assign(selected, n))
        menu.add_separator()
        menu.add_command(label="🆕 新建分组并放入...",
            command=lambda: self._batch_create_and_assign(selected))
        try:
            pos = self.root.winfo_pointerx(), self.root.winfo_pointery()
            menu.tk_popup(*pos)
        finally:
            menu.grab_release()

    def _batch_create_and_assign(self, photo_paths):
        """批量创建新分组并移入"""
        dialog = tk.Toplevel(self.root)
        dialog.title("新建分组")
        dialog.geometry("380x160")
        dialog.resizable(False, False)
        dialog.transient(self.root)
        dialog.grab_set()

        ttk.Label(dialog, text=f"将 {len(photo_paths)} 张照片移入新分组：",
                  font=("Arial", 11)).pack(pady=(20, 5))
        name_var = tk.StringVar()
        entry = ttk.Entry(dialog, textvariable=name_var, width=30, font=("Arial", 11))
        entry.pack(pady=5, padx=20)
        entry.focus_set()

        def do_confirm():
            name = name_var.get().strip()
            if not name:
                messagebox.showwarning("提示", "分组名不能为空")
                return
            if name in self.manager.groups:
                messagebox.showwarning("提示", "分组名已存在")
                return
            self.manager.create_group(name)
            for p in photo_paths:
                self.manager.add_to_group(p, name)
            dialog.destroy()
            self.exit_select_mode()
            self.refresh_group_tab()
            self.set_status(f"已将 {len(photo_paths)} 张照片分配到「{name}」")

        btn_frame = ttk.Frame(dialog)
        btn_frame.pack(pady=10)
        ttk.Button(btn_frame, text="确定", command=do_confirm, width=12).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="取消", command=dialog.destroy, width=12).pack(side="left", padx=5)
        dialog.bind("<Return>", lambda e: do_confirm())

    def exit_select_mode(self):
        self._select_mode = False
        for label in self._photo_labels_left:
            label.set_selected(False)

        # 恢复按钮
        self.cancel_select_btn.pack_forget()
        self.clear_sel_btn.pack_forget()
        self.batch_assign_btn.pack(side="left", padx=2)
        self.batch_assign_btn.config(text="📥 批量移入分组...", command=self.enter_select_mode)

        self.set_status("就绪")
        self.group_hint.config(text="💡 单击→大图预览 | 右键→选组 | 多选模式→批量移入")
        for w in self.status_bar.winfo_children():
            if isinstance(w, ttk.Button):
                w.destroy()

    def clear_selection(self):
        for label in self._photo_labels_left:
            label.set_selected(False)
        self.set_status("选择已清除，重新点击照片选中")

    def batch_assign(self, photo_paths, group_name):
        for p in photo_paths:
            self.manager.add_to_group(p, group_name)
        self.exit_select_mode()
        self.refresh_group_tab()
        self.set_status(f"已将 {len(photo_paths)} 张照片分配到「{group_name}」")

    # ========================================================
    # 选项卡3: 导出ZIP
    # ========================================================
    def create_export_tab(self):
        self.export_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.export_frame, text="📦 导出ZIP")

        info_frame = ttk.LabelFrame(self.export_frame, text="导出前检查", padding=15)
        info_frame.pack(fill="x", padx=20, pady=20)

        self.export_info_text = tk.Text(info_frame, height=8, font=("Arial", 11),
                                        state="disabled", bg="#f8f8f8")
        self.export_info_text.pack(fill="x")

        # 选项：是否包含未分组照片
        opt_frame = ttk.Frame(info_frame)
        opt_frame.pack(fill="x", pady=(5, 0))
        self.include_ungrouped_var = tk.BooleanVar(value=True)
        ttk.Checkbutton(opt_frame, text="☑ 包含未分组的照片",
                        variable=self.include_ungrouped_var,
                        command=self.refresh_export_info).pack(side="left")
        self.export_ungrouped_hint = ttk.Label(opt_frame, text="", font=("Arial", 9), foreground="#e67e22")
        self.export_ungrouped_hint.pack(side="left", padx=10)

        btn_frame = ttk.Frame(self.export_frame)
        btn_frame.pack(pady=10)

        ttk.Button(btn_frame, text="刷新统计", command=self.refresh_export_info).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="📦 导出ZIP（含照片）", command=self.do_export).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="📄 导出JSON（仅配置）", command=self.do_export_json).pack(side="left", padx=5)

        # 进度
        self.export_progress = ttk.Progressbar(self.export_frame, mode='determinate')
        self.export_progress.pack(fill="x", padx=20, pady=5)
        self.export_progress_label = ttk.Label(self.export_frame, text="")
        self.export_progress_label.pack()

        self.refresh_export_info()

    def refresh_export_info(self):
        self.export_info_text.config(state="normal")
        self.export_info_text.delete(1.0, tk.END)

        total = self.manager.get_photo_count()
        grouped = self.manager.get_grouped_count()
        ungrouped = self.manager.get_ungrouped_count()
        groups = self.manager.get_all_groups()
        include_ug = self.include_ungrouped_var.get()

        if total == 0:
            self.export_info_text.insert(tk.END, "⚠️ 尚未导入照片，请先导入。\n")
        else:
            export_count = grouped + (ungrouped if include_ug else 0)
            self.export_info_text.insert(tk.END, f"📸 照片总数: {total}\n")
            self.export_info_text.insert(tk.END, f"📂 分组数: {len(groups)}\n")
            self.export_info_text.insert(tk.END, f"✅ 已分组: {grouped}\n")
            self.export_info_text.insert(tk.END, f"⬜ 未分组: {ungrouped}\n")
            self.export_info_text.insert(tk.END, f"📤 将导出: {export_count} 张\n\n")

            if not groups:
                self.export_info_text.insert(tk.END, "⚠️ 尚未创建任何分组，导出的配置将不含分组信息。\n")
            if ungrouped > 0 and not include_ug:
                self.export_info_text.insert(tk.END, "💡 未分组照片已被排除，不会出现在导出中。\n")
            elif ungrouped > 0:
                self.export_info_text.insert(tk.END, "💡 未分组照片也会被包含在导出中。\n")

            self.export_info_text.insert(tk.END, "\n导出的内容:\n")
            self.export_info_text.insert(tk.END, "  • manifest.json - 分组信息和照片映射\n")
            if include_ug:
                self.export_info_text.insert(tk.END, "  • 包含已分组和未分组的照片\n")
            else:
                self.export_info_text.insert(tk.END, "  • 仅包含已分组的照片\n")

        # 更新提示
        if ungrouped > 0 and not include_ug:
            self.export_ungrouped_hint.config(
                text=f"⚠️ {ungrouped} 张未分组照片不会被导出")
        else:
            self.export_ungrouped_hint.config(text="")

        self.export_info_text.config(state="disabled")

    def do_export(self):
        if self.manager.get_photo_count() == 0:
            messagebox.showwarning("提示", "没有照片可以导出，请先导入照片。")
            return

        include_ug = self.include_ungrouped_var.get()
        if not include_ug and self.manager.get_grouped_count() == 0:
            messagebox.showwarning("提示", "没有已分组的照片可以导出。")
            return

        file_path = filedialog.asksaveasfilename(
            defaultextension=".zip",
            filetypes=[("ZIP文件", "*.zip")],
            title="保存ZIP文件"
        )
        if not file_path:
            return

        def export_thread():
            try:
                self.root.after(0, lambda: self.export_progress.configure(maximum=100, value=0))
                self.root.after(0, lambda: self.export_progress_label.config(text="正在导出..."))

                def progress_cb(current, total, name):
                    self.root.after(0, lambda: self.export_progress.configure(maximum=total, value=current))
                    self.root.after(0, lambda: self.export_progress_label.config(
                        text=f"处理中: {current}/{total} - {name}"))

                self.manager.export_to_zip(file_path, progress_callback=progress_cb,
                                           include_ungrouped=include_ug)
                self.root.after(0, self.export_completed, file_path)
            except Exception as e:
                self.root.after(0, lambda: messagebox.showerror("导出错误", str(e)))
                self.root.after(0, lambda: self.export_progress_label.config(text="导出失败"))

        thread = threading.Thread(target=export_thread, daemon=True)
        thread.start()

    def export_completed(self, file_path):
        self.export_progress_label.config(text="导出完成！")
        size_mb = os.path.getsize(file_path) / (1024 * 1024)
        messagebox.showinfo("导出完成",
                            f"ZIP文件已保存到:\n{file_path}\n\n"
                            f"文件大小: {size_mb:.1f} MB\n\n"
                            f"请将此文件上传到Web服务器。")
        self.set_status(f"导出完成: {file_path} ({size_mb:.1f}MB)")

    def do_export_json(self):
        """仅导出 JSON 配置文件（不含照片）"""
        if self.manager.get_photo_count() == 0:
            messagebox.showwarning("提示", "没有数据可以导出，请先导入照片。")
            return

        include_ug = self.include_ungrouped_var.get()
        if not include_ug and self.manager.get_grouped_count() == 0:
            messagebox.showwarning("提示", "没有已分组的照片可以导出。")
            return

        file_path = filedialog.asksaveasfilename(
            defaultextension=".json",
            filetypes=[("JSON文件", "*.json")],
            title="保存JSON配置文件"
        )
        if not file_path:
            return

        try:
            self.manager.export_to_json(file_path, include_ungrouped=include_ug)
            size_kb = os.path.getsize(file_path) / 1024
            messagebox.showinfo("导出完成",
                                f"JSON文件已保存到:\n{file_path}\n\n"
                                f"文件大小: {size_kb:.1f} KB\n\n"
                                f"该文件仅包含分组配置，不含照片。\n"
                                f"导入时需确保原照片路径仍有效。")
            self.set_status(f"JSON导出完成: {file_path} ({size_kb:.1f}KB)")
        except Exception as e:
            messagebox.showerror("导出错误", str(e))

    # ========================================================
    # 选项卡1.5: 导入数据 (JSON / ZIP)
    # ========================================================
    def create_import_data_tab(self):
        self.import_data_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.import_data_frame, text="📥 导入数据")

        main_frame = ttk.Frame(self.import_data_frame)
        main_frame.pack(expand=True, fill="both", padx=20, pady=20)

        ttk.Label(main_frame, text="导入分组配置", style="Header.TLabel").pack(anchor="w")
        ttk.Label(main_frame,
                  text="支持导入 JSON（读取原盘照片）或 ZIP（解压使用内置照片）",
                  font=("Arial", 9), foreground="#666").pack(anchor="w", pady=(0, 15))

        # JSON 导入
        json_frame = ttk.LabelFrame(main_frame, text="📄 导入 JSON（原盘路径）", padding=15)
        json_frame.pack(fill="x", pady=5)

        ttk.Label(json_frame,
                  text="导入之前导出的 manifest.json，程序会尝试读取原电脑上的照片文件。\n"
                       "如果原文件不存在，这些照片将被跳过。",
                  font=("Arial", 9), foreground="#555", wraplength=600).pack(anchor="w")
        ttk.Button(json_frame, text="📥 选择JSON文件并导入",
                   command=self.do_import_json).pack(anchor="w", pady=(10, 0))

        # ZIP 导入
        zip_frame = ttk.LabelFrame(main_frame, text="📦 导入 ZIP（内置照片）", padding=15)
        zip_frame.pack(fill="x", pady=(15, 5))

        ttk.Label(zip_frame,
                  text="导入管理端导出的ZIP文件，照片从ZIP中解压到程序临时目录使用。\n"
                       "不依赖原电脑的原始照片文件。",
                  font=("Arial", 9), foreground="#555", wraplength=600).pack(anchor="w")
        ttk.Button(zip_frame, text="📥 选择ZIP文件并导入",
                   command=self.do_import_zip).pack(anchor="w", pady=(10, 0))

        # 导入进度与结果
        self.import_data_progress = ttk.Progressbar(main_frame, mode='determinate')
        self.import_data_result = ttk.Label(main_frame, text="", font=("Arial", 10))
        self.import_data_label = ttk.Label(main_frame, text="")

    def do_import_json(self):
        """导入 JSON 配置文件"""
        if self.manager.get_photo_count() > 0:
            if not messagebox.askyesno("确认导入",
                    "当前已有数据，导入将覆盖现有分组配置。\n\n继续吗？"):
                return

        file_path = filedialog.askopenfilename(
            filetypes=[("JSON文件", "*.json")],
            title="选择 manifest.json 文件"
        )
        if not file_path:
            return

        try:
            result = self.manager.import_from_json(file_path)
            missing_str = f"，{len(result['missing'])} 张照片找不到原文件已跳过" if result['missing'] else ""
            messagebox.showinfo("导入完成",
                f"成功导入 {result['total']} 张照片\n"
                f"{result['groups']} 个分组{missing_str}")
            self.set_status(f"JSON导入完成: {result['total']} 张照片, {result['groups']} 个分组")
            # 切换到分组标签查看
            self.notebook.select(1)
            self.refresh_group_tab()
        except Exception as e:
            messagebox.showerror("导入错误", str(e))

    def do_import_zip(self):
        """导入 ZIP 文件"""
        if self.manager.get_photo_count() > 0:
            if not messagebox.askyesno("确认导入",
                    "当前已有数据，导入将覆盖现有分组配置。\n\n继续吗？"):
                return

        file_path = filedialog.askopenfilename(
            filetypes=[("ZIP文件", "*.zip")],
            title="选择管理端导出的ZIP文件"
        )
        if not file_path:
            return

        try:
            result = self.manager.import_from_zip(file_path)
            messagebox.showinfo("导入完成",
                f"成功导入 {result['total']} 张照片\n"
                f"{result['groups']} 个分组\n\n"
                f"照片已解压到:\n{result['extract_path']}")
            self.set_status(f"ZIP导入完成: {result['total']} 张照片, {result['groups']} 个分组")
            self.notebook.select(1)
            self.refresh_group_tab()
        except Exception as e:
            messagebox.showerror("导入错误", str(e))

    # ========================================================
    # 选项卡4: Token管理
    # ========================================================
    def create_token_tab(self):
        self.token_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.token_frame, text="🔑 Token管理")

        info_label = ttk.Label(self.token_frame,
                               text="将服务器返回的Token JSON文件导入，即可查看和管理Token。",
                               wraplength=600)
        info_label.pack(pady=(20, 10))

        btn_frame = ttk.Frame(self.token_frame)
        btn_frame.pack(pady=10)

        ttk.Button(btn_frame, text="📥 导入Token JSON文件...",
                   command=self.import_token_file).pack(side="left", padx=5)
        ttk.Button(btn_frame, text="📋 复制全部Token信息",
                   command=self.copy_token_formatted).pack(side="left", padx=5)

        # Token显示区域
        self.token_tree_frame = ttk.LabelFrame(self.token_frame, text="Token列表", padding=10)
        self.token_tree_frame.pack(fill="both", expand=True, padx=20, pady=10)

        # 使用Treeview显示
        columns = ("分组名", "Token", "照片数", "已选择", "创建时间", "操作")
        self.token_tree = ttk.Treeview(self.token_tree_frame, columns=columns,
                                       show="headings", height=10)
        for col in columns:
            self.token_tree.heading(col, text=col)
            if col == "操作":
                self.token_tree.column(col, width=70, anchor="center")
            elif col == "Token":
                self.token_tree.column(col, width=180)
            else:
                self.token_tree.column(col, width=100)

        self.token_tree.pack(fill="both", expand=True)

        # 点击操作列复制Token信息
        def on_tree_click(event):
            region = self.token_tree.identify_region(event.x, event.y)
            col = self.token_tree.identify_column(event.x)
            if region == "cell" and col == f"#{len(columns)}":  # 最后一列=操作列
                item = self.token_tree.identify_row(event.y)
                if item:
                    self.token_tree.selection_set(item)
                    self.copy_token_formatted()

        self.token_tree.bind("<ButtonRelease-1>", on_tree_click)

        # 右键菜单
        self.token_menu = tk.Menu(self.token_tree, tearoff=0)
        self.token_menu.add_command(label="📋 复制Token", command=self.copy_selected_token)
        self.token_menu.add_command(label="📋 复制全部信息", command=self.copy_token_formatted)
        self.token_menu.add_separator()
        self.token_menu.add_command(label="📋 复制所有Token（旧格式）", command=self.copy_all_tokens)
        self.token_tree.bind("<Button-3>", self.show_token_menu)

        self.token_data = []  # 存储导入的Token数据

    def import_token_file(self):
        file_path = filedialog.askopenfilename(
            filetypes=[("JSON文件", "*.json")],
            title="选择Token JSON文件"
        )
        if not file_path:
            return

        try:
            with open(file_path, 'r', encoding='utf-8') as f:
                data = json.load(f)

            # 清空当前显示
            for item in self.token_tree.get_children():
                self.token_tree.delete(item)

            self.token_data = data

            # 处理不同的JSON格式
            if isinstance(data, list):
                tokens = data
            elif isinstance(data, dict):
                if 'tokens' in data:
                    tokens = data['tokens']
                else:
                    tokens = [data]
            else:
                tokens = []

            for item in tokens:
                group = item.get('group', item.get('group_name', '?'))
                token = item.get('token', '?')
                count = item.get('photo_count', item.get('count', '?'))
                selected = item.get('selected_count', item.get('selected', '0'))
                created = item.get('created_at', item.get('create_time', '?'))

                self.token_tree.insert("", "end", values=(group, token, count, selected, created, "📋复制"))

            self.set_status(f"已导入 {len(tokens)} 个Token")
            messagebox.showinfo("导入成功", f"成功导入 {len(tokens)} 个Token")

        except Exception as e:
            messagebox.showerror("导入错误", f"无法解析Token文件: {e}")

    def refresh_token_tab(self):
        """切换到Token标签时刷新"""
        pass

    def show_token_menu(self, event):
        try:
            self.token_menu.tk_popup(event.x_root, event.y_root)
        finally:
            self.token_menu.grab_release()

    def copy_selected_token(self):
        selected = self.token_tree.selection()
        if selected:
            values = self.token_tree.item(selected[0], "values")
            if len(values) >= 2:
                self.root.clipboard_clear()
                self.root.clipboard_append(values[1])
                self.set_status(f"已复制Token: {values[1]}")
                messagebox.showinfo("已复制", f"Token已复制到剪贴板:\n{values[1]}")

    def copy_token_formatted(self):
        """按格式复制："【组名】"的对应登录token是：【token】"""
        selected = self.token_tree.selection()
        if not selected:
            # 没有选中时复制全部
            items = self.token_tree.get_children()
        else:
            items = selected

        lines = []
        for item in items:
            values = self.token_tree.item(item, "values")
            if len(values) >= 2:
                group = values[0]
                token = values[1]
                lines.append(f'"【{group}】"的对应登录token是：【{token}】')

        if lines:
            text = "\n".join(lines)
            self.root.clipboard_clear()
            self.root.clipboard_append(text)
            self.set_status(f"已复制 {len(lines)} 条Token信息")
            messagebox.showinfo("已复制", f"已复制到剪贴板:\n\n{text}")

    def copy_all_tokens(self):
        tokens = []
        for item in self.token_tree.get_children():
            values = self.token_tree.item(item, "values")
            if len(values) >= 2:
                tokens.append(f"{values[0]}: {values[1]}")

        if tokens:
            text = "\n".join(tokens)
            self.root.clipboard_clear()
            self.root.clipboard_append(text)
            self.set_status(f"已复制 {len(tokens)} 个Token")
            messagebox.showinfo("已复制", f"已复制所有Token到剪贴板:\n\n{text}")

    # ========================================================
    # 选项卡5: 结果查看
    # ========================================================
    def create_results_tab(self):
        self.results_frame = ttk.Frame(self.notebook)
        self.notebook.add(self.results_frame, text="📊 查看结果")

        info_label = ttk.Label(self.results_frame,
                               text="从Web服务器下载结果JSON文件，导入后查看各组的投票/选择结果。",
                               wraplength=600)
        info_label.pack(pady=(20, 10))

        btn_frame = ttk.Frame(self.results_frame)
        btn_frame.pack(pady=10)

        ttk.Button(btn_frame, text="📥 导入结果JSON文件...",
                   command=self.import_results).pack(side="left", padx=5)

        # 结果显示区域
        self.results_tree_frame = ttk.LabelFrame(self.results_frame, text="选择结果", padding=10)
        self.results_tree_frame.pack(fill="both", expand=True, padx=20, pady=10)

        columns = ("分组", "Token", "选中照片", "选择者IP", "选择时间")
        self.results_tree = ttk.Treeview(self.results_tree_frame, columns=columns,
                                         show="headings", height=12)
        for col in columns:
            self.results_tree.heading(col, text=col)
            self.results_tree.column(col, width=120)

        self.results_tree.pack(fill="both", expand=True)

        # 详细信息显示区
        detail_frame = ttk.LabelFrame(self.results_frame, text="详细信息", padding=10)
        detail_frame.pack(fill="x", padx=20, pady=10)

        self.results_detail = tk.Text(detail_frame, height=6, font=("Arial", 10), state="disabled")
        self.results_detail.pack(fill="x")

        self.results_tree.bind("<<TreeviewSelect>>", self.on_result_select)

    def import_results(self):
        file_path = filedialog.askopenfilename(
            filetypes=[("JSON文件", "*.json")],
            title="选择结果JSON文件"
        )
        if not file_path:
            return

        try:
            with open(file_path, 'r', encoding='utf-8') as f:
                data = json.load(f)

            for item in self.results_tree.get_children():
                self.results_tree.delete(item)

            results = []
            if isinstance(data, list):
                results = data
            elif isinstance(data, dict):
                if 'results' in data:
                    results = data['results']
                elif 'selections' in data:
                    results = data['selections']
                else:
                    results = [data]

            for item in results:
                group = item.get('group', item.get('group_name', '?'))
                token = item.get('token', '?')
                photo = item.get('selected_photo', item.get('photo', '?'))
                ip = item.get('ip', item.get('voter_ip', '?'))
                time = item.get('selected_at', item.get('time', '?'))

                # 简化显示
                photo_short = os.path.basename(photo) if photo != '?' else '?'
                self.results_tree.insert("", "end", values=(group, token, photo_short, ip, time),
                                         tags=(json.dumps(item),))

            self.set_status(f"已导入 {len(results)} 条选择记录")

            # 显示统计
            self.results_detail.config(state="normal")
            self.results_detail.delete(1.0, tk.END)

            groups_count = len(set(r.get('group', r.get('group_name', '')) for r in results))
            self.results_detail.insert(tk.END, f"📊 统计概览\n")
            self.results_detail.insert(tk.END, f"总选择记录: {len(results)}\n")
            self.results_detail.insert(tk.END, f"涉及分组: {groups_count}\n\n")
            self.results_detail.insert(tk.END, "点击上方某条记录查看详细信息。")
            self.results_detail.config(state="disabled")

        except Exception as e:
            messagebox.showerror("导入错误", f"无法解析结果文件: {e}")

    def on_result_select(self, event):
        selected = self.results_tree.selection()
        if not selected:
            return

        item = self.results_tree.item(selected[0])
        if item.get('tags'):
            try:
                data = json.loads(item['tags'][0])
                self.results_detail.config(state="normal")
                self.results_detail.delete(1.0, tk.END)
                self.results_detail.insert(tk.END, json.dumps(data, ensure_ascii=False, indent=2))
                self.results_detail.config(state="disabled")
            except:
                pass


# ============================================================
# 程序入口
# ============================================================
def main():
    root = tk.Tk()
    app = PhotoSelectorApp(root)
    root.mainloop()


if __name__ == '__main__':
    main()
