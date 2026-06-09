<?php
/**
 * TYTN Photo Selector - Web 配置
 * 部署在 webroot/photo_selector/ 目录下
 */

// 基础路径配置（__DIR__ 始终是项目根目录，因为 config.php 在根目录）
define('BASE_PATH', __DIR__);
define('DATA_PATH', BASE_PATH . '/data');
define('PHOTOS_PATH', BASE_PATH . '/photos');
define('UPLOADS_PATH', BASE_PATH . '/uploads');
define('ZIPS_PATH', BASE_PATH . '/zips');

// 计算 BASE_URL：始终指向项目根目录（photo_selector）
// 方案A: 通过 DocumentRoot 计算相对路径
$doc_root = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');
$base_path = rtrim(str_replace('\\', '/', realpath(__DIR__)), '/');
$relative = '';
if (strpos($base_path, $doc_root) === 0) {
    $relative = substr($base_path, strlen($doc_root));
}
// 方案B: 备用 - 从 SCRIPT_NAME 取目录并去除子目录
if (!$relative) {
    $script_dir = dirname($_SERVER['SCRIPT_NAME']);
    // 如果包含 /admin/，回到上级
    $relative = preg_replace('#/admin(/\w+)?$#', '', $script_dir);
}
define('BASE_URL', rtrim($relative, '/'));

// 确保数据目录存在
foreach ([DATA_PATH, PHOTOS_PATH, UPLOADS_PATH] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

// Token 配置文件路径
define('TOKENS_FILE', DATA_PATH . '/tokens.json');
define('SELECTIONS_FILE', DATA_PATH . '/selections.json');

// 管理密码 (管理员上传时需要验证，请修改此密码)
define('ADMIN_PASSWORD', 'admin123');

/**
 * 读取JSON数据文件
 */
function read_json($file_path, $default = []) {
    if (!file_exists($file_path)) {
        return $default;
    }
    $content = @file_get_contents($file_path);
    if ($content === false) {
        return $default;
    }
    $data = json_decode($content, true);
    return $data ?? $default;
}

/**
 * 写入JSON数据文件
 */
function write_json($file_path, $data) {
    $dir = dirname($file_path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return file_put_contents($file_path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/**
 * 生成唯一Token
 */
function generate_token($length = 16) {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $token = '';
    for ($i = 0; $i < $length; $i++) {
        $token .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $token;
}

/**
 * 获取客户端IP
 */
function get_client_ip() {
    $ip = '';
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } elseif (isset($_SERVER['HTTP_CLIENT_IP'])) {
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (isset($_SERVER['REMOTE_ADDR'])) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    // 只取第一个IP
    if (strpos($ip, ',') !== false) {
        $ip = trim(explode(',', $ip)[0]);
    }
    return $ip ?: 'unknown';
}

/**
 * 安全检查 - 防止路径遍历
 */
function safe_path($base, $path) {
    $real_base = realpath($base);
    $full = realpath($base . '/' . $path);
    if ($full === false || strpos($full, $real_base) !== 0) {
        return false;
    }
    return $full;
}
