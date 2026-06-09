<?php
/**
 * TYTN Photo Selector - 从服务器本地zips目录处理ZIP文件
 * 
 * 解决大文件上传限制问题：用户通过SMB/FTP等方式直接将ZIP文件
 * 放入 zips/ 目录，然后在此页面选择并处理。
 */
require_once __DIR__ . '/../config.php';

$password = isset($_GET['pwd']) ? $_GET['pwd'] : '';
if ($password !== ADMIN_PASSWORD) {
    header('Location: ' . BASE_URL . '/admin/?pwd=' . urlencode($password));
    exit;
}

$message = '';
$message_type = '';

// ============ 处理操作 ============
$action = isset($_GET['action']) ? $_GET['action'] : '';
$zip_file = isset($_GET['file']) ? $_GET['file'] : '';

if ($action === 'delete' && $zip_file) {
    $file_path = ZIPS_PATH . '/' . basename($zip_file);
    if (file_exists($file_path) && pathinfo($file_path, PATHINFO_EXTENSION) === 'zip') {
        unlink($file_path);
        $message = '已删除: ' . htmlspecialchars(basename($zip_file));
        $message_type = 'success';
    }
}

if ($action === 'process' && $zip_file) {
    $file_path = ZIPS_PATH . '/' . basename($zip_file);
    if (!file_exists($file_path) || pathinfo($file_path, PATHINFO_EXTENSION) !== 'zip') {
        $message = '文件不存在或格式错误';
        $message_type = 'error';
    } else {
        try {
            $upload_id = date('Ymd_His') . '_' . generate_token(8);
            $extract_path = UPLOADS_PATH . '/' . $upload_id;

            $zip = new ZipArchive();
            if ($zip->open($file_path) !== TRUE) {
                throw new Exception('无法打开ZIP文件');
            }
            $zip->extractTo($extract_path);
            $zip->close();

            $manifest_path = $extract_path . '/manifest.json';
            if (!file_exists($manifest_path)) {
                array_map('unlink', glob("$extract_path/*"));
                rmdir($extract_path);
                throw new Exception('ZIP中未找到 manifest.json');
            }

            $manifest = json_decode(file_get_contents($manifest_path), true);
            if (!$manifest || empty($manifest['groups'])) {
                throw new Exception('manifest.json 格式错误或无分组信息');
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

            $total_photos = array_sum(array_column($result_tokens, 'photo_count'));
            $message = '✅ 处理成功！' . count($result_tokens) . ' 个组，' . $total_photos . ' 张照片';
            $message_type = 'success';
            $processed_tokens = $result_tokens;
        } catch (Exception $e) {
            $message = '❌ ' . $e->getMessage();
            $message_type = 'error';
        }
    }
}

// ============ 扫描zips目录 ============
$zip_files = [];
if (is_dir(ZIPS_PATH)) {
    $files = scandir(ZIPS_PATH);
    foreach ($files as $f) {
        if (pathinfo($f, PATHINFO_EXTENSION) === 'zip') {
            $path = ZIPS_PATH . '/' . $f;
            $zip_files[] = [
                'name' => $f,
                'size' => filesize($path),
                'modified' => date('Y-m-d H:i:s', filemtime($path)),
            ];
        }
    }
}
// 按修改时间倒序
usort($zip_files, function($a, $b) { return strcmp($b['modified'], $a['modified']); });
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>处理本地ZIP - 管理后台</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        .page { max-width: 900px; margin: 0 auto; padding: 30px 20px; }
        .card { background: white; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); padding: 30px; }
        .card h1 { font-size: 22px; margin: 0 0 6px; color: #1a1a2e; }
        .card .desc { color: #666; font-size: 14px; margin-bottom: 20px; line-height: 1.6; }

        .msg { padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 14px; }
        .msg.success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .msg.error { background: #ffe5e7; color: #991b1b; border: 1px solid #fecaca; }

        .upload-hint {
            background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px;
            padding: 14px 18px; margin-bottom: 20px; font-size: 13px; color: #92400e; line-height: 1.6;
        }
        .upload-hint code {
            background: #fef3c7; padding: 2px 6px; border-radius: 4px; font-size: 12px;
        }

        .file-table { width: 100%; border-collapse: collapse; }
        .file-table th {
            text-align: left; padding: 10px 14px; background: #f8f9ff;
            font-size: 13px; font-weight: 600; color: #1a1a2e; border-bottom: 2px solid #eef0ff;
        }
        .file-table td {
            padding: 12px 14px; border-bottom: 1px solid #f0f0f0; font-size: 14px; vertical-align: middle;
        }
        .file-table tr:hover td { background: #fafafa; }
        .file-table .file-name { font-weight: 500; color: #1a1a2e; }
        .file-table .file-size { color: #888; font-size: 13px; }
        .file-table .file-date { color: #888; font-size: 13px; }

        .action-btn {
            display: inline-block; padding: 6px 14px; border-radius: 6px;
            font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer;
            border: none; transition: background 0.2s;
        }
        .action-btn.process { background: #4361ee; color: white; }
        .action-btn.process:hover { background: #3a56d4; }
        .action-btn.delete { background: #fee2e2; color: #dc2626; }
        .action-btn.delete:hover { background: #fecaca; }

        .empty-state { text-align: center; padding: 40px; color: #999; }
        .empty-state .icon { font-size: 48px; margin-bottom: 12px; }

        .token-result { margin-top: 20px; background: #f8f9ff; border-radius: 12px; padding: 20px; }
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

        .format-size { font-size: 12px; color: #999; }

        @media (max-width: 600px) {
            .file-table th:nth-child(3), .file-table td:nth-child(3) { display: none; }
        }
    </style>
</head>
<body>
    <div class="page">
        <div class="card">
            <h1>📂 处理本地ZIP文件</h1>
            <p class="desc">
                将ZIP文件放入服务器的 <code>zips/</code> 目录，然后在此页面选择处理。
                此方式不受PHP上传大小限制。
            </p>

            <div class="upload-hint">
                <strong>📌 使用方法：</strong><br>
                ① 通过 SMB / FTP / SCP 等方式将ZIP文件上传到服务器<br>
                ② 放到目录：<code><?= htmlspecialchars(str_replace($_SERVER['DOCUMENT_ROOT'], '', ZIPS_PATH)) ?></code><br>
                ③ 回到本页面，点击「处理」即可生成Token
            </div>

            <?php if ($message): ?>
                <div class="msg <?= $message_type ?>"><?= $message ?></div>
            <?php endif; ?>

            <!-- 处理结果中的Token -->
            <?php if (!empty($processed_tokens)): ?>
            <div class="token-result">
                <h3>🔑 生成的Token</h3>
                <?php foreach ($processed_tokens as $t): ?>
                <div class="token-item">
                    <div>
                        <div class="group-name"><?= htmlspecialchars($t['group']) ?></div>
                        <div class="token-text"><?= htmlspecialchars($t['token']) ?></div>
                        <small style="color:#999;"><?= $t['photo_count'] ?> 张照片</small>
                    </div>
                    <button class="copy-btn" onclick="copyToken('<?= htmlspecialchars($t['token']) ?>')">复制</button>
                </div>
                <?php endforeach; ?>
                <a href="<?= BASE_URL ?>/api.php?action=export_tokens&admin=<?= urlencode(ADMIN_PASSWORD) ?>&download=1"
                   class="download-link">📥 下载所有Token (JSON)</a>
            </div>
            <?php endif; ?>

            <!-- 文件列表 -->
            <?php if (empty($zip_files)): ?>
                <div class="empty-state">
                    <div class="icon">📭</div>
                    <p>zips 目录中没有ZIP文件</p>
                    <small style="color:#bbb;">请将文件放入后刷新本页</small>
                </div>
            <?php else: ?>
            <table class="file-table">
                <thead>
                    <tr>
                        <th>文件名</th>
                        <th>大小</th>
                        <th>修改时间</th>
                        <th style="text-align:right;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($zip_files as $zf): ?>
                    <tr>
                        <td class="file-name">📦 <?= htmlspecialchars($zf['name']) ?></td>
                        <td class="file-size"><?= format_filesize($zf['size']) ?></td>
                        <td class="file-date"><?= $zf['modified'] ?></td>
                        <td style="text-align:right;white-space:nowrap;">
                            <a href="?pwd=<?= urlencode(ADMIN_PASSWORD) ?>&action=process&file=<?= urlencode($zf['name']) ?>"
                               class="action-btn process"
                               onclick="return confirm('处理「<?= htmlspecialchars(addslashes($zf['name'])) ?>」并生成Token？')">⚡ 处理</a>
                            <a href="?pwd=<?= urlencode(ADMIN_PASSWORD) ?>&action=delete&file=<?= urlencode($zf['name']) ?>"
                               class="action-btn delete"
                               onclick="return confirm('确定删除「<?= htmlspecialchars(addslashes($zf['name'])) ?>」？')">🗑️ 删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <a href="<?= BASE_URL ?>/admin/?pwd=<?= urlencode(ADMIN_PASSWORD) ?>" class="back-link">← 返回管理后台</a>
        </div>
    </div>

    <script>
    function copyToken(token) {
        navigator.clipboard.writeText(token).then(() => {
            alert('已复制: ' + token);
        });
    }
    </script>
</body>
</html>
<?php
/**
 * 文件大小格式化（辅助函数）
 */
function format_filesize($bytes) {
    if ($bytes === 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = floor(log($bytes, 1024));
    return round($bytes / pow(1024, $i), 1) . ' ' . $units[$i];
}
