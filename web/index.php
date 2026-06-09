<?php
/**
 * TYTN Photo Selector - 首页
 * 用户输入Token进入照片浏览页面
 */
require_once __DIR__ . '/config.php';

// 如果已经提交了token，直接跳转到view页面
$submitted_token = isset($_POST['token']) ? trim($_POST['token']) : '';
if ($submitted_token) {
    // 验证token是否存在
    $tokens = read_json(TOKENS_FILE, []);
    $found = false;
    foreach ($tokens as $t) {
        if ($t['token'] === $submitted_token) {
            $found = true;
            break;
        }
    }
    if ($found) {
        header('Location: ' . BASE_URL . '/view.php?token=' . urlencode($submitted_token));
        exit;
    } else {
        $error = '无效的Token，请检查后重试。';
    }
}

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TYTN 照片选择器</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        .landing-page {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 40px 20px;
        }
        .landing-card {
            background: white;
            border-radius: 16px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.15);
            padding: 50px 40px;
            max-width: 480px;
            width: 100%;
            text-align: center;
        }
        .landing-logo {
            font-size: 48px;
            margin-bottom: 10px;
        }
        .landing-card h1 {
            font-size: 28px;
            font-weight: 700;
            color: #1a1a2e;
            margin: 0 0 8px 0;
        }
        .landing-card p {
            color: #666;
            margin: 0 0 30px 0;
            font-size: 15px;
            line-height: 1.6;
        }
        .token-input-group {
            display: flex;
            gap: 10px;
            margin-bottom: 15px;
        }
        .token-input-group input {
            flex: 1;
            padding: 14px 18px;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            font-size: 16px;
            outline: none;
            transition: border-color 0.2s;
            letter-spacing: 1px;
        }
        .token-input-group input:focus {
            border-color: #4361ee;
        }
        .token-input-group button {
            padding: 14px 28px;
            background: #4361ee;
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
            white-space: nowrap;
        }
        .token-input-group button:hover {
            background: #3a56d4;
        }
        .error-msg {
            color: #e63946;
            background: #ffe5e7;
            padding: 10px 16px;
            border-radius: 8px;
            font-size: 14px;
            margin-bottom: 15px;
        }
        @media (max-width: 520px) {
            .landing-card { padding: 30px 20px; }
            .token-input-group { flex-direction: column; }
        }
    </style>
</head>
<body>
    <div class="landing-page">
        <div class="landing-card">
            <div class="landing-logo">📷</div>
            <h1>照片选择器</h1>
            <p>请输入您的Token来查看照片<br>并从每组中选择一张最心仪的照片</p>

            <?php if (isset($error)): ?>
                <div class="error-msg"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="post" action="">
                <div class="token-input-group">
                    <input type="text" name="token" placeholder="输入 Token" required
                           value="<?= htmlspecialchars($submitted_token) ?>"
                           autocomplete="off" autofocus>
                    <button type="submit">查看照片</button>
                </div>
            </form>

        </div>
    </div>
</body>
</html>
