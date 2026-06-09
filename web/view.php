<?php
/**
 * TYTN Photo Selector - 照片浏览与选择页面
 * 通过URL参数 ?token=xxx 访问
 */
require_once __DIR__ . '/config.php';

$token = isset($_GET['token']) ? trim($_GET['token']) : '';
if (!$token) {
    header('Location: ' . BASE_URL . '/');
    exit;
}

// 从tokens文件查找
$tokens_data = read_json(TOKENS_FILE, []);
$group_data = null;
foreach ($tokens_data as $t) {
    if ($t['token'] === $token) {
        $group_data = $t;
        break;
    }
}

if (!$group_data) {
    $error = '无效的Token，请检查链接是否正确。';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>照片选择 - <?= isset($group_data) ? htmlspecialchars($group_data['group']) : '无效Token' ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        /* ===== 页面头部 ===== */
        .gallery-header {
            background: linear-gradient(135deg, #1a1a2e, #16213e);
            color: white;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 2px 20px rgba(0,0,0,0.3);
        }
        .gallery-header h1 {
            margin: 0;
            font-size: 20px;
            font-weight: 600;
        }
        .gallery-header .hint {
            font-size: 13px;
            opacity: 0.8;
        }
        .gallery-header .badge {
            background: rgba(255,255,255,0.15);
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 13px;
        }

        /* ===== 照片网格 ===== */
        .photo-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 16px;
            padding: 24px 20px;
            max-width: 1400px;
            margin: 0 auto;
        }
        .photo-card {
            position: relative;
            border-radius: 12px;
            overflow: hidden;
            background: white;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
            aspect-ratio: 3/2;
        }
        .photo-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 8px 25px rgba(0,0,0,0.15);
        }
        .photo-card img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform 0.3s;
        }
        .photo-card:hover img {
            transform: scale(1.05);
        }
        .photo-card .photo-name {
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            padding: 8px 10px;
            background: linear-gradient(transparent, rgba(0,0,0,0.7));
            color: white;
            font-size: 12px;
            text-overflow: ellipsis;
            overflow: hidden;
            white-space: nowrap;
            opacity: 0;
            transition: opacity 0.2s;
        }
        .photo-card:hover .photo-name {
            opacity: 1;
        }

        /* 选中状态 */
        .photo-card.selected {
            box-shadow: 0 0 0 4px #4361ee, 0 8px 25px rgba(67,97,238,0.3);
        }
        .photo-card.selected::after {
            content: '✓';
            position: absolute;
            top: 8px;
            right: 8px;
            width: 28px;
            height: 28px;
            background: #4361ee;
            color: white;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 16px;
            box-shadow: 0 2px 8px rgba(67,97,238,0.4);
        }

        /* ===== 大图预览模态框 ===== */
        .preview-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.92);
            z-index: 1000;
            justify-content: center;
            align-items: center;
        }
        .preview-overlay.active {
            display: flex;
        }
        .preview-container {
            position: relative;
            max-width: 95vw;
            max-height: 95vh;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .preview-container img {
            max-width: 95vw;
            max-height: 85vh;
            object-fit: contain;
            border-radius: 4px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.5);
            cursor: zoom-in;
        }
        .preview-container img.zoomed {
            cursor: zoom-out;
            max-width: none;
            max-height: none;
            transform: scale(1.5);
            transform-origin: center;
        }
        .preview-close {
            position: fixed;
            top: 14px;
            right: 18px;
            background: rgba(0,0,0,0.5);
            border: none;
            color: white;
            font-size: 28px;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            cursor: pointer;
            opacity: 0.75;
            transition: opacity 0.2s, background 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1001;
            line-height: 1;
        }
        .preview-close:hover { opacity: 1; background: rgba(0,0,0,0.7); }
        .preview-nav {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            background: rgba(255,255,255,0.15);
            color: white;
            border: none;
            width: 50px;
            height: 50px;
            border-radius: 50%;
            font-size: 24px;
            cursor: pointer;
            transition: background 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .preview-nav:hover { background: rgba(255,255,255,0.3); }
        .preview-prev { left: -60px; }
        .preview-next { right: -60px; }
        .preview-info {
            color: rgba(255,255,255,0.7);
            font-size: 14px;
            margin-top: 10px;
            text-align: center;
        }
        .preview-select-btn {
            margin-top: 10px;
            padding: 10px 30px;
            background: #4361ee;
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }
        .preview-select-btn:hover { background: #3a56d4; }
        .preview-select-btn.selected-btn {
            background: #10b981;
        }
        .preview-select-btn.selected-btn:hover { background: #059669; }
        .preview-select-btn:disabled {
            background: #666;
            cursor: not-allowed;
        }

        /* ===== 确认提交弹窗 ===== */
        .submit-bar {
            position: sticky;
            bottom: 0;
            background: white;
            border-top: 1px solid #e0e0e0;
            padding: 16px 24px;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 16px;
            z-index: 50;
            box-shadow: 0 -4px 20px rgba(0,0,0,0.1);
        }
        .submit-bar .selected-info {
            font-size: 14px;
            color: #666;
        }
        .submit-bar button {
            padding: 12px 36px;
            background: #10b981;
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }
        .submit-bar button:hover { background: #059669; }
        .submit-bar button:disabled {
            background: #ccc;
            cursor: not-allowed;
        }
        .submit-bar .back-link {
            color: #666;
            text-decoration: none;
            font-size: 14px;
        }
        .submit-bar .back-link:hover { color: #4361ee; }

        /* ===== 成功页面 ===== */
        .success-page {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 40px;
        }
        .success-card {
            background: white;
            border-radius: 16px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.15);
            padding: 60px 40px;
            text-align: center;
            max-width: 480px;
        }
        .success-card .icon { font-size: 64px; margin-bottom: 20px; }
        .success-card h2 { font-size: 24px; margin: 0 0 10px; color: #1a1a2e; }
        .success-card p { color: #666; line-height: 1.6; margin: 0 0 24px; }
        .success-card a {
            display: inline-block;
            padding: 12px 32px;
            background: #4361ee;
            color: white;
            border-radius: 10px;
            text-decoration: none;
            font-weight: 600;
        }

        /* ===== 响应式 ===== */
        @media (max-width: 768px) {
            .photo-grid { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 10px; padding: 12px 10px; }
            .preview-prev { left: 10px; }
            .preview-next { right: 10px; }
            .preview-nav { width: 40px; height: 40px; font-size: 18px; }
            .gallery-header { padding: 14px 16px; }
            .gallery-header h1 { font-size: 16px; }
        }
    </style>
</head>
<body>
<?php if (isset($error)): ?>
    <div class="success-page">
        <div class="success-card">
            <div class="icon">❌</div>
            <h2>无效的链接</h2>
            <p><?= htmlspecialchars($error) ?></p>
            <a href="<?= BASE_URL ?>/">返回首页</a>
        </div>
    </div>
<?php elseif (isset($_GET['success'])): ?>
    <div class="success-page">
        <div class="success-card">
            <div class="icon">✅</div>
            <h2>选择已提交</h2>
            <p>感谢您的参与！您已成功从「<?= htmlspecialchars($group_data['group']) ?>」中选择了一张照片。</p>
            <a href="<?= BASE_URL ?>/">返回首页</a>
        </div>
    </div>
<?php else: ?>
    <!-- 头部 -->
    <div class="gallery-header">
        <div>
            <h1>📷 <?= htmlspecialchars($group_data['group']) ?></h1>
            <div class="hint">请从下方照片中选择一张您最心仪的</div>
        </div>
        <div style="display:flex;align-items:center;gap:16px;">
            <a href="<?= BASE_URL ?>/" style="color:rgba(255,255,255,0.8);font-size:14px;text-decoration:none;transition:color 0.2s;"
               onmouseover="this.style.color='white'" onmouseout="this.style.color='rgba(255,255,255,0.8)'">
                ← 返回首页
            </a>
            <div class="badge">共 <span id="totalCount"><?= count($group_data['photos']) ?></span> 张</div>
        </div>
    </div>

    <!-- 照片网格 -->
    <div class="photo-grid" id="photoGrid">
        <!-- 由JavaScript动态生成 -->
    </div>

    <!-- 底部提交栏 -->
    <div class="submit-bar" id="submitBar">
        <a href="<?= BASE_URL ?>/" class="back-link">← 返回首页</a>
        <span class="selected-info" id="selectedInfo">尚未选择照片</span>
        <button id="submitBtn" disabled onclick="submitSelection()">确认选择</button>
    </div>

    <!-- 大图预览遮罩 -->
    <div class="preview-overlay" id="previewOverlay">
        <div class="preview-container">
            <button class="preview-close" onclick="closePreview()">✕</button>
            <button class="preview-nav preview-prev" onclick="prevPhoto()">‹</button>
            <button class="preview-nav preview-next" onclick="nextPhoto()">›</button>
            <img id="previewImg" src="" alt="预览">
            <div class="preview-info">
                <span id="previewIndex">1</span> / <span id="previewTotal">1</span>
                &nbsp;·&nbsp; <span id="previewName"></span>
            </div>
            <button class="preview-select-btn" id="previewSelectBtn" onclick="selectFromPreview()">
                选择这张照片
            </button>
        </div>
    </div>

    <script>
    // ===== 照片数据 =====
    const TOKEN = '<?= htmlspecialchars($token) ?>';
    const API_BASE = '<?= BASE_URL ?>';

    let photos = [];
    let selectedPhoto = null;
    let previewIndex = 0;

    // ===== 加载照片 =====
    async function loadPhotos() {
        try {
            const resp = await fetch(`${API_BASE}/api.php?action=photos&token=${encodeURIComponent(TOKEN)}`);
            const result = await resp.json();
            if (result.success) {
                photos = result.data.photos;
                renderGrid();
            } else {
                document.getElementById('photoGrid').innerHTML =
                    `<div style="grid-column:1/-1;text-align:center;padding:60px;color:#999;font-size:16px;">加载失败: ${result.message}</div>`;
            }
        } catch(e) {
            document.getElementById('photoGrid').innerHTML =
                `<div style="grid-column:1/-1;text-align:center;padding:60px;color:#999;font-size:16px;">网络错误，请刷新重试</div>`;
        }
    }

    // ===== 渲染网格 =====
    function renderGrid() {
        const grid = document.getElementById('photoGrid');
        grid.innerHTML = '';
        photos.forEach((photo, idx) => {
            const card = document.createElement('div');
            card.className = 'photo-card';
            card.dataset.index = idx;
            card.innerHTML = `
                <img src="${photo.url}" alt="${photo.name}" loading="lazy"
                     onerror="this.src='data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 width=%22200%22 height=%22150%22><rect fill=%22%23ddd%22 width=%22200%22 height=%22150%22/><text x=%2250%%22 y=%2250%%22 text-anchor=%22middle%22 dy=%22.3em%22 fill=%22%23999%22 font-size=%2214%22>加载失败</text></svg>'">
                <div class="photo-name">${photo.name}</div>
            `;
            card.addEventListener('click', () => openPreview(idx));
            grid.appendChild(card);
        });
    }

    // ===== 大图预览 =====
    function openPreview(index) {
        previewIndex = index;
        updatePreview();
        document.getElementById('previewOverlay').classList.add('active');
        document.body.style.overflow = 'hidden';
    }

    function closePreview() {
        document.getElementById('previewOverlay').classList.remove('active');
        document.body.style.overflow = '';
    }

    function updatePreview() {
        const photo = photos[previewIndex];
        const img = document.getElementById('previewImg');
        img.className = '';
        img.src = photo.url;
        document.getElementById('previewIndex').textContent = previewIndex + 1;
        document.getElementById('previewTotal').textContent = photos.length;
        document.getElementById('previewName').textContent = photo.name;

        const btn = document.getElementById('previewSelectBtn');
        if (selectedPhoto === photo.file) {
            btn.textContent = '✓ 已选择这张';
            btn.className = 'preview-select-btn selected-btn';
        } else {
            btn.textContent = '选择这张照片';
            btn.className = 'preview-select-btn';
        }

        // 点击图片缩放
        img.onclick = function() {
            this.classList.toggle('zoomed');
        };
    }

    function prevPhoto() {
        if (previewIndex > 0) {
            previewIndex--;
            updatePreview();
        }
    }

    function nextPhoto() {
        if (previewIndex < photos.length - 1) {
            previewIndex++;
            updatePreview();
        }
    }

    // 键盘导航
    document.addEventListener('keydown', function(e) {
        if (!document.getElementById('previewOverlay').classList.contains('active')) return;
        if (e.key === 'Escape') closePreview();
        if (e.key === 'ArrowLeft') prevPhoto();
        if (e.key === 'ArrowRight') nextPhoto();
    });

    // ===== 选择照片 =====
    function selectFromPreview() {
        const photo = photos[previewIndex];
        if (selectedPhoto === photo.file) {
            // 取消选择
            selectedPhoto = null;
        } else {
            selectedPhoto = photo.file;
        }
        updatePreview();
        updateGridSelection();
        updateSubmitBar();
    }

    function updateGridSelection() {
        document.querySelectorAll('.photo-card').forEach((card, idx) => {
            const photo = photos[idx];
            card.classList.toggle('selected', selectedPhoto === photo.file);
        });
    }

    function updateSubmitBar() {
        const info = document.getElementById('selectedInfo');
        const btn = document.getElementById('submitBtn');
        if (selectedPhoto) {
            const photo = photos.find(p => p.file === selectedPhoto);
            info.textContent = `已选择: ${photo ? photo.name : selectedPhoto}`;
            btn.disabled = false;
        } else {
            info.textContent = '尚未选择照片';
            btn.disabled = true;
        }
    }

    // ===== 提交选择 =====
    async function submitSelection() {
        if (!selectedPhoto) return;

        const btn = document.getElementById('submitBtn');
        btn.disabled = true;
        btn.textContent = '提交中...';

        try {
            const resp = await fetch(`${API_BASE}/api.php?action=select`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    token: TOKEN,
                    photo: selectedPhoto
                })
            });
            const result = await resp.json();
            if (result.success) {
                // 跳转到成功页面
                window.location.href = `${API_BASE}/view.php?token=${encodeURIComponent(TOKEN)}&success=1`;
            } else {
                alert('提交失败: ' + result.message);
                btn.disabled = false;
                btn.textContent = '确认选择';
            }
        } catch(e) {
            alert('网络错误，请重试');
            btn.disabled = false;
            btn.textContent = '确认选择';
        }
    }

    // ===== 启动 =====
    loadPhotos();
    </script>
<?php endif; ?>
</body>
</html>
