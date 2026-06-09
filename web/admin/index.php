<?php
/**
 * TYTN Photo Selector - 管理后台首页
 */
require_once __DIR__ . '/../config.php';

// 验证管理员身份
$password = isset($_POST['password']) ? $_POST['password'] : (isset($_GET['pwd']) ? $_GET['pwd'] : '');
$authenticated = ($password === ADMIN_PASSWORD);

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理后台 - TYTN 照片选择器</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        .admin-page { padding: 40px 20px; max-width: 600px; margin: 0 auto; }
        .admin-login { background: white; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); padding: 40px; }
        .admin-login h1 { font-size: 24px; margin: 0 0 20px; color: #1a1a2e; text-align: center; }
        .admin-login input[type=password] {
            width: 100%; padding: 12px 16px; border: 2px solid #e0e0e0; border-radius: 10px;
            font-size: 16px; outline: none; box-sizing: border-box; margin-bottom: 16px;
        }
        .admin-login input[type=password]:focus { border-color: #4361ee; }
        .admin-login button {
            width: 100%; padding: 12px; background: #4361ee; color: white;
            border: none; border-radius: 10px; font-size: 16px; font-weight: 600;
            cursor: pointer; transition: background 0.2s;
        }
        .admin-login button:hover { background: #3a56d4; }

        .admin-dashboard { max-width: 1000px; margin: 0 auto; padding: 30px 20px; }
        .admin-dashboard h1 { font-size: 28px; color: #1a1a2e; margin: 0 0 8px; }
        .admin-dashboard .subtitle { color: #666; margin-bottom: 30px; }
        .admin-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; }
        .admin-card {
            background: white; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            padding: 30px; text-align: center; transition: transform 0.2s, box-shadow 0.2s;
        }
        .admin-card:hover { transform: translateY(-4px); box-shadow: 0 8px 30px rgba(0,0,0,0.12); }
        .admin-card .icon { font-size: 40px; margin-bottom: 12px; }
        .admin-card h3 { margin: 0 0 8px; color: #1a1a2e; }
        .admin-card p { color: #666; font-size: 14px; margin: 0 0 16px; }
        .admin-card a, .admin-card button {
            display: inline-block; padding: 10px 24px; background: #4361ee; color: white;
            border: none; border-radius: 8px; font-size: 14px; font-weight: 600;
            text-decoration: none; cursor: pointer; transition: background 0.2s;
        }
        .admin-card a:hover, .admin-card button:hover { background: #3a56d4; }
        .admin-card .secondary-btn { background: #f0f0f0; color: #333; margin-left: 8px; }
        .admin-card .secondary-btn:hover { background: #e0e0e0; }
    </style>
</head>
<body>
<?php if (!$authenticated): ?>
    <div class="admin-page">
        <div class="admin-login">
            <h1>🔐 管理员登录</h1>
            <form method="post">
                <input type="password" name="password" placeholder="请输入管理员密码" required autofocus>
                <button type="submit">登录</button>
            </form>
            <p style="text-align:center;color:#999;font-size:13px;margin-top:16px;">
                默认密码: admin123（请在 config.php 中修改）
            </p>
        </div>
    </div>
<?php else:
    // 统计信息
    $tokens = read_json(TOKENS_FILE, []);
    $selections = read_json(SELECTIONS_FILE, []);
    $total_groups = count($tokens);
    $total_photos = array_sum(array_column($tokens, 'photo_count'));
    $total_selections = count($selections);
?>
    <div class="admin-dashboard">
        <h1>📊 管理后台</h1>
        <p class="subtitle">TYTN 照片选择器 · 管理面板</p>

        <div class="admin-cards">
            <div class="admin-card">
                <div class="icon">📦</div>
                <h3>上传照片包</h3>
                <p>上传管理端导出的ZIP文件，自动生成Token</p>
                <a href="<?= BASE_URL ?>/admin/upload.php?pwd=<?= urlencode(ADMIN_PASSWORD) ?>">Web上传</a>
                <a href="<?= BASE_URL ?>/admin/process_zip.php?pwd=<?= urlencode(ADMIN_PASSWORD) ?>" class="secondary-btn">本地ZIP</a>
            </div>

            <div class="admin-card">
                <div class="icon">🔑</div>
                <h3>Token 管理</h3>
                <p><?= $total_groups ?> 个分组 · <?= $total_photos ?> 张照片</p>
                <a href="<?= BASE_URL ?>/api.php?action=export_tokens&admin=<?= urlencode(ADMIN_PASSWORD) ?>&download=1" style="background:#10b981;">下载Token JSON</a>
            </div>

            <div class="admin-card">
                <div class="icon">📊</div>
                <h3>查看结果</h3>
                <p><?= $total_selections ?> 条选择记录</p>
                <a href="<?= BASE_URL ?>/admin/results.php?pwd=<?= urlencode(ADMIN_PASSWORD) ?>">查看详情</a>
                <a href="<?= BASE_URL ?>/api.php?action=export_results&admin=<?= urlencode(ADMIN_PASSWORD) ?>&download=1" class="secondary-btn">下载JSON</a>
            </div>
        </div>

        <div style="text-align:center;margin-top:30px;">
            <a href="<?= BASE_URL ?>/" style="color:#666;font-size:14px;">← 返回首页</a>
        </div>
    </div>
<?php endif; ?>
</body>
</html>
