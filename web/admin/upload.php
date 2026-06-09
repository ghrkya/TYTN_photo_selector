<?php
/**
 * TYTN Photo Selector - 管理员上传页面
 * 上传管理端导出的ZIP文件并生成Token
 */
require_once __DIR__ . '/../config.php';

$password = isset($_GET['pwd']) ? $_GET['pwd'] : '';
if ($password !== ADMIN_PASSWORD) {
    header('Location: ' . BASE_URL . '/admin/?pwd=' . urlencode($password));
    exit;
}

// AJAX 上传处理（返回 JSON）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file'])) {
    header('Content-Type: application/json; charset=utf-8');
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '上传失败，错误代码: ' . $file['error']]);
        exit;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'zip') {
        echo json_encode(['success' => false, 'message' => '仅支持ZIP文件']);
        exit;
    }

    // 保存上传的ZIP
    $upload_id = date('Ymd_His') . '_' . generate_token(8);
    $zip_path = UPLOADS_PATH . '/' . $upload_id . '.zip';
    move_uploaded_file($file['tmp_name'], $zip_path);

    // 解压
    $extract_path = UPLOADS_PATH . '/' . $upload_id;
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== TRUE) {
        echo json_encode(['success' => false, 'message' => '无法打开ZIP文件']);
        exit;
    }
    $zip->extractTo($extract_path);
    $zip->close();

    // 读取manifest
    $manifest_path = $extract_path . '/manifest.json';
    if (!file_exists($manifest_path)) {
        array_map('unlink', glob("$extract_path/*"));
        rmdir($extract_path);
        unlink($zip_path);
        echo json_encode(['success' => false, 'message' => 'ZIP文件中未找到 manifest.json']);
        exit;
    }

    $manifest = json_decode(file_get_contents($manifest_path), true);
    if (!$manifest || empty($manifest['groups'])) {
        echo json_encode(['success' => false, 'message' => 'manifest.json 格式错误或无分组信息']);
        exit;
    }

    // 生成Token
    $photos_source = $extract_path . '/photos';
    $tokens = read_json(TOKENS_FILE, []);
    $result_tokens = [];

    foreach ($manifest['groups'] as $group_name => $photo_list) {
        $token = generate_token();
        $group_dir = preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '_', $group_name);
        $group_dir = $group_dir ?: 'group_' . generate_token(6);
        $group_photo_path = PHOTOS_PATH . '/' . $group_dir;

        if (!is_dir($group_photo_path)) {
            mkdir($group_photo_path, 0755, true);
        }

        $copied_photos = [];
        foreach ($photo_list as $photo) {
            $src = $photos_source . '/' . $photo['export_name'];
            $dst = $group_photo_path . '/' . $photo['export_name'];
            if (file_exists($src)) {
                copy($src, $dst);
                $copied_photos[] = $photo;
            }
        }

        $token_entry = [
            'group' => $group_name,
            'group_dir' => $group_dir,
            'token' => $token,
            'photo_count' => count($copied_photos),
            'photos' => $copied_photos,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $tokens[] = $token_entry;
        $result_tokens[] = $token_entry;
    }

    write_json(TOKENS_FILE, $tokens);

    echo json_encode([
        'success' => true,
        'message' => '✅ 上传成功！',
        'tokens' => $result_tokens,
        'total_groups' => count($result_tokens),
        'total_photos' => array_sum(array_column($result_tokens, 'photo_count')),
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>上传照片 - 管理后台</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        .upload-page { max-width: 700px; margin: 0 auto; padding: 40px 20px; }
        .upload-card { background: white; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); padding: 40px; }
        .upload-card h1 { font-size: 24px; color: #1a1a2e; margin: 0 0 8px; }
        .upload-card .desc { color: #666; margin-bottom: 24px; line-height: 1.6; }
        .upload-zone {
            border: 2px dashed #ccc; border-radius: 12px; padding: 40px;
            text-align: center; cursor: pointer; transition: border-color 0.2s, background 0.2s;
        }
        .upload-zone:hover { border-color: #4361ee; background: #f8f9ff; }
        .upload-zone .icon { font-size: 48px; margin-bottom: 12px; }
        .upload-zone .text { font-size: 16px; color: #666; }
        .upload-zone .hint { font-size: 13px; color: #999; margin-top: 8px; }
        .upload-zone input[type=file] { display: none; }
        .upload-zone.dragover { border-color: #4361ee; background: #eef0ff; }

        /* 进度条 */
        .progress-area { display: none; margin-top: 20px; }
        .progress-area.active { display: block; }
        .progress-bar-bg {
            width: 100%; height: 24px; background: #e9ecef; border-radius: 12px;
            overflow: hidden; position: relative;
        }
        .progress-bar-fill {
            height: 100%; width: 0%; background: linear-gradient(90deg, #4361ee, #3a56d4);
            border-radius: 12px; transition: width 0.3s ease;
        }
        .progress-text {
            position: absolute; top: 0; left: 0; right: 0; bottom: 0;
            display: flex; align-items: center; justify-content: center;
            font-size: 13px; font-weight: 600; color: #1a1a2e;
        }
        .progress-status {
            text-align: center; margin-top: 8px; font-size: 14px; color: #666;
        }

        .submit-btn {
            margin-top: 20px; width: 100%; padding: 14px; background: #4361ee;
            color: white; border: none; border-radius: 10px; font-size: 16px;
            font-weight: 600; cursor: pointer; transition: background 0.2s;
        }
        .submit-btn:hover { background: #3a56d4; }
        .submit-btn:disabled { background: #ccc; cursor: not-allowed; }

        .msg { padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-size: 14px; display: none; }
        .msg.show { display: block; }
        .msg.success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .msg.error { background: #ffe5e7; color: #991b1b; border: 1px solid #fecaca; }

        .token-result { display: none; margin-top: 20px; background: #f8f9ff; border-radius: 12px; padding: 20px; }
        .token-result.show { display: block; }
        .token-result h3 { margin: 0 0 12px; font-size: 16px; color: #1a1a2e; }
        .token-item {
            display: flex; justify-content: space-between; align-items: center;
            padding: 10px 14px; background: white; border-radius: 8px;
            margin-bottom: 8px; border: 1px solid #e0e0e0;
        }
        .token-item .group-name { font-weight: 600; color: #1a1a2e; }
        .token-item .token-text { font-family: monospace; color: #4361ee; font-size: 14px; }
        .token-item .copy-btn {
            padding: 4px 12px; background: #4361ee; color: white;
            border: none; border-radius: 6px; font-size: 12px; cursor: pointer;
        }
        .token-item .copy-btn:hover { background: #3a56d4; }
        .download-link {
            display: inline-block; margin-top: 16px; padding: 10px 20px;
            background: #10b981; color: white; border-radius: 8px;
            text-decoration: none; font-weight: 600; font-size: 14px;
        }
        .download-link:hover { background: #059669; }
        .back-link { display: block; text-align: center; margin-top: 20px; color: #666; font-size: 14px; }
    </style>
</head>
<body>
    <div class="upload-page">
        <div class="upload-card">
            <h1>📦 上传照片包</h1>
            <p class="desc">
                上传管理端程序导出的ZIP文件，系统将自动解析分组信息并为每个分组生成唯一的访问Token。
            </p>

            <div class="msg" id="msgBox"></div>

            <div class="upload-zone" id="dropZone">
                <div class="icon">📁</div>
                <div class="text" id="dropText">点击或拖拽ZIP文件到此处</div>
                <div class="hint">仅支持 .zip 格式</div>
                <input type="file" name="file" accept=".zip" id="fileInput">
            </div>

            <!-- 进度条 -->
            <div class="progress-area" id="progressArea">
                <div class="progress-bar-bg">
                    <div class="progress-bar-fill" id="progressFill"></div>
                    <div class="progress-text" id="progressText">0%</div>
                </div>
                <div class="progress-status" id="progressStatus">准备上传...</div>
            </div>

            <button class="submit-btn" id="submitBtn" disabled onclick="startUpload()">
                📤 上传并生成Token
            </button>

            <!-- 结果 -->
            <div class="token-result" id="tokenResult">
                <h3>🔑 生成的Token</h3>
                <div id="tokenList"></div>
                <a href="<?= BASE_URL ?>/api.php?action=export_tokens&admin=<?= urlencode(ADMIN_PASSWORD) ?>&download=1"
                   class="download-link">📥 下载所有Token (JSON)</a>
            </div>

            <a href="<?= BASE_URL ?>/admin/?pwd=<?= urlencode(ADMIN_PASSWORD) ?>" class="back-link">← 返回管理后台</a>
        </div>
    </div>

    <script>
    const dropZone = document.getElementById('dropZone');
    const fileInput = document.getElementById('fileInput');
    const submitBtn = document.getElementById('submitBtn');
    const dropText = document.getElementById('dropText');
    const progressArea = document.getElementById('progressArea');
    const progressFill = document.getElementById('progressFill');
    const progressText = document.getElementById('progressText');
    const progressStatus = document.getElementById('progressStatus');
    const msgBox = document.getElementById('msgBox');
    const tokenResult = document.getElementById('tokenResult');
    const tokenList = document.getElementById('tokenList');

    let selectedFile = null;

    // 文件选择
    dropZone.addEventListener('click', () => fileInput.click());
    dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('dragover'); });
    dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
    dropZone.addEventListener('drop', (e) => {
        e.preventDefault();
        dropZone.classList.remove('dragover');
        if (e.dataTransfer.files.length > 0) {
            fileInput.files = e.dataTransfer.files;
            onFileSelect();
        }
    });
    fileInput.addEventListener('change', onFileSelect);

    function onFileSelect() {
        if (fileInput.files.length > 0) {
            selectedFile = fileInput.files[0];
            if (!selectedFile.name.toLowerCase().endsWith('.zip')) {
                showMsg('仅支持 .zip 文件', 'error');
                selectedFile = null;
                submitBtn.disabled = true;
                return;
            }
            dropText.textContent = '📄 ' + selectedFile.name + ' (' + formatSize(selectedFile.size) + ')';
            submitBtn.disabled = false;
            hideMsg();
        }
    }

    function formatSize(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024*1024) return (bytes/1024).toFixed(1) + ' KB';
        return (bytes/(1024*1024)).toFixed(1) + ' MB';
    }

    function showMsg(text, type) {
        msgBox.textContent = text;
        msgBox.className = 'msg show ' + type;
    }

    function hideMsg() {
        msgBox.className = 'msg';
    }

    // ===== AJAX 上传 =====
    function startUpload() {
        if (!selectedFile) return;

        submitBtn.disabled = true;
        submitBtn.textContent = '⏳ 上传处理中...';
        hideMsg();
        tokenResult.classList.remove('show');
        progressArea.classList.add('active');
        setProgress(0, '准备上传...');

        const formData = new FormData();
        formData.append('file', selectedFile);

        const xhr = new XMLHttpRequest();

        // 上传进度
        xhr.upload.onprogress = function(e) {
            if (e.lengthComputable) {
                const pct = Math.round((e.loaded / e.total) * 100);
                setProgress(pct, '上传中... ' + formatSize(e.loaded) + ' / ' + formatSize(e.total));
            }
        };

        xhr.onload = function() {
            if (xhr.status === 200) {
                try {
                    const result = JSON.parse(xhr.responseText);
                    if (result.success) {
                        setProgress(100, '✅ 处理完成！');
                        showTokens(result);
                    } else {
                        setProgress(0, '❌ ' + result.message);
                        showMsg(result.message, 'error');
                        resetButton();
                    }
                } catch(e) {
                    setProgress(0, '❌ 服务器返回格式错误');
                    showMsg('服务器返回数据异常', 'error');
                    resetButton();
                }
            } else {
                setProgress(0, '❌ 服务器错误 (' + xhr.status + ')');
                showMsg('服务器错误: ' + xhr.status, 'error');
                resetButton();
            }
        };

        xhr.onerror = function() {
            setProgress(0, '❌ 网络错误');
            showMsg('网络连接失败，请重试', 'error');
            resetButton();
        };

        xhr.open('POST', window.location.href, true);
        xhr.send(formData);
    }

    function setProgress(pct, status) {
        progressFill.style.width = pct + '%';
        progressText.textContent = pct + '%';
        progressStatus.textContent = status;
    }

    function showTokens(result) {
        tokenList.innerHTML = '';
        result.tokens.forEach(function(t) {
            const div = document.createElement('div');
            div.className = 'token-item';
            div.innerHTML =
                '<div>' +
                    '<div class="group-name">' + escapeHtml(t.group) + '</div>' +
                    '<div class="token-text">' + escapeHtml(t.token) + '</div>' +
                    '<small style="color:#999;">' + t.photo_count + ' 张照片</small>' +
                '</div>' +
                '<button class="copy-btn" onclick="copyToken(\'' + escapeHtml(t.token) + '\')">复制</button>';
            tokenList.appendChild(div);
        });
        tokenResult.classList.add('show');

        submitBtn.textContent = '📤 上传另一个文件';
        submitBtn.disabled = false;
        // 点击上传另一个时重置
        submitBtn.onclick = function() {
            resetUpload();
        };
    }

    function resetUpload() {
        selectedFile = null;
        fileInput.value = '';
        dropText.textContent = '点击或拖拽ZIP文件到此处';
        progressArea.classList.remove('active');
        tokenResult.classList.remove('show');
        hideMsg();
        submitBtn.textContent = '📤 上传并生成Token';
        submitBtn.disabled = true;
        submitBtn.onclick = startUpload;
    }

    function resetButton() {
        submitBtn.textContent = '📤 上传并生成Token';
        submitBtn.disabled = false;
    }

    function copyToken(token) {
        navigator.clipboard.writeText(token).then(() => {
            alert('已复制: ' + token);
        });
    }

    function escapeHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    </script>
</body>
</html>
