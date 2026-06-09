"""
照片导入模块
扫描文件夹，识别JPG和RAW文件，按规则导入：
1. 优先导入JPG文件
2. 对于RAW文件，只有找不到对应JPG时才导入
"""

import os
import shutil
from pathlib import Path
import json

# 常见的RAW文件扩展名
RAW_EXTENSIONS = {'.cr2', '.cr3', '.nef', '.nrw', '.arw', '.srf', '.sr2',
                  '.raf', '.raw', '.dng', '.orf', '.rw2', '.pef', '.srw',
                  '.x3f', '.3fr', '.kdc', '.dcr', '.mrw', '.bay', '.iiq',
                  '.eip', '.fff', '.mef', '.mos'}

# 图片文件扩展名
IMAGE_EXTENSIONS = {'.jpg', '.jpeg', '.png', '.tif', '.tiff', '.bmp', '.webp'}


def scan_folder(folder_path):
    """
    扫描文件夹，返回所有需要导入的照片文件列表
    规则：
    - 找出所有JPG文件，包含jpg/jpeg
    - 找出所有RAW文件
    - 对每个RAW文件，检查是否有同名的JPG文件
    - 只有那些没有对应JPG的RAW文件才被导入
    """
    folder = Path(folder_path)
    if not folder.exists():
        raise FileNotFoundError(f"文件夹不存在: {folder_path}")

    all_files = list(folder.iterdir())

    # 收集所有JPG文件（包括.jpeg）
    jpg_files = {}
    for f in all_files:
        if f.suffix.lower() in ('.jpg', '.jpeg'):
            stem = f.stem.lower()  # 不区分大小写比较文件名
            if stem not in jpg_files:
                jpg_files[stem] = f

    # 收集所有RAW文件
    raw_files = {}
    for f in all_files:
        if f.suffix.lower() in RAW_EXTENSIONS:
            stem = f.stem.lower()
            raw_files[stem] = f

    # 找出没有对应JPG的RAW文件
    orphan_raws = []
    for stem, raw_path in raw_files.items():
        if stem not in jpg_files:
            orphan_raws.append(raw_path)

    # 结果：所有JPG + 孤立的RAW
    result = list(jpg_files.values()) + orphan_raws

    # 按文件名排序
    result.sort(key=lambda x: x.name.lower())

    return result


def get_file_info(file_path):
    """获取文件信息，用于显示和导出"""
    p = Path(file_path)
    stats = p.stat()
    size_mb = stats.st_size / (1024 * 1024)
    return {
        'name': p.name,
        'stem': p.stem,
        'suffix': p.suffix.lower(),
        'size_mb': round(size_mb, 2),
        'path': str(p.absolute()),
        'is_raw': p.suffix.lower() in RAW_EXTENSIONS
    }


def copy_photos_to_export(photos, export_dir, max_size=(1920, 1080)):
    """
    将照片复制到导出目录，可选调整大小
    返回复制后的文件信息列表
    """
    from PIL import Image

    export_dir = Path(export_dir)
    export_dir.mkdir(parents=True, exist_ok=True)

    copied = []
    for photo_path in photos:
        src = Path(photo_path)
        dst = export_dir / src.name

        try:
            # 如果是RAW或过大图片，尝试用PIL打开并调整
            if src.suffix.lower() in RAW_EXTENSIONS:
                # RAW文件直接复制（不尝试转换）
                shutil.copy2(str(src), str(dst))
            else:
                # 用PIL打开，调整大小后保存为JPG
                img = Image.open(str(src))
                img.thumbnail(max_size, Image.LANCZOS)

                # 如果原图是JPG，保留JPG格式
                if dst.suffix.lower() in ('.jpg', '.jpeg'):
                    img.save(str(dst), 'JPEG', quality=85)
                elif dst.suffix.lower() == '.png':
                    img.save(str(dst), 'PNG')
                else:
                    # 其他格式转JPG
                    dst = dst.with_suffix('.jpg')
                    img.save(str(dst), 'JPEG', quality=85)

            copied.append({
                'original_name': src.name,
                'export_name': dst.name,
                'size_mb': round(dst.stat().st_size / (1024 * 1024), 2)
            })
        except Exception as e:
            print(f"处理文件失败 {src.name}: {e}")
            # 失败时直接复制
            shutil.copy2(str(src), str(dst))
            copied.append({
                'original_name': src.name,
                'export_name': dst.name,
                'size_mb': round(dst.stat().st_size / (1024 * 1024), 2)
            })

    return copied


if __name__ == '__main__':
    # 测试导入功能
    import sys
    if len(sys.argv) > 1:
        files = scan_folder(sys.argv[1])
        print(f"找到 {len(files)} 个文件:")
        for f in files:
            info = get_file_info(f)
            print(f"  [{info['suffix']}] {info['name']} ({info['size_mb']}MB)")
    else:
        print("请指定文件夹路径作为参数")
