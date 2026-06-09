<?php
/**
 * TYTN Photo Selector - API 接口
 * 
 * 功能:
 * - GET  photos?token=xxx    获取某Token对应的照片列表
 * - POST select              提交照片选择
 * - GET  results?admin=xxx   获取选择结果（需要管理员密码）
 * - POST upload              上传ZIP文件（需要管理员密码）
 * - POST generate_tokens     为上传的分组生成Token
 * - GET  export_tokens       导出所有Token的JSON
 * - GET  export_results      导出选择结果的JSON
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';

switch ($action) {
    case 'photos':
        handle_get_photos();
        break;
    case 'select':
        handle_select();
        break;
    case 'results':
        handle_get_results();
        break;
    case 'upload':
        handle_upload();
        break;
    case 'generate_tokens':
        handle_generate_tokens();
        break;
    case 'export_tokens':
        handle_export_tokens();
        break;
    case 'export_results':
        handle_export_results();
        break;
    default:
        json_response(false, '未知操作', null, 400);
}

/**
 * 返回JSON响应
 */
function json_response($success, $message = '', $data = null, $http_code = 200) {
    http_response_code($http_code);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 验证管理员密码
 */
function verify_admin() {
    $password = isset($_REQUEST['admin']) ? $_REQUEST['admin'] : '';
    // Also check POST body
    if (!$password && isset($_POST['admin'])) {
        $password = $_POST['admin'];
    }
    if ($password !== ADMIN_PASSWORD) {
        json_response(false, '管理员密码错误', null, 403);
    }
}

// ================================================================
// 1. 获取照片列表
// ================================================================
function handle_get_photos() {
    $token = isset($_GET['token']) ? trim($_GET['token']) : '';
    if (!$token) {
        json_response(false, '缺少Token参数', null, 400);
    }

    $tokens = read_json(TOKENS_FILE, []);
    $group_data = null;
    foreach ($tokens as $t) {
        if ($t['token'] === $token) {
            $group_data = $t;
            break;
        }
    }

    if (!$group_data) {
        json_response(false, '无效的Token', null, 404);
    }

    // 获取该分组下的照片
    $photos = [];
    $group_photos = $group_data['photos'] ?? [];
    foreach ($group_photos as $photo) {
        $photo_path = PHOTOS_PATH . '/' . $group_data['group_dir'] . '/' . $photo['export_name'];
        $photos[] = [
            'name' => $photo['original_name'],
            'file' => $photo['export_name'],
            'url' => BASE_URL . '/photos/' . $group_data['group_dir'] . '/' . urlencode($photo['export_name']),
        ];
    }

    json_response(true, 'ok', [
        'group' => $group_data['group'],
        'token' => $group_data['token'],
        'photos' => $photos,
        'total' => count($photos),
        'created_at' => $group_data['created_at'] ?? '',
    ]);
}

// ================================================================
// 2. 提交选择
// ================================================================
function handle_select() {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        $input = $_POST;
    }

    $token = isset($input['token']) ? trim($input['token']) : '';
    $photo = isset($input['photo']) ? trim($input['photo']) : '';

    if (!$token || !$photo) {
        json_response(false, '缺少必要参数（token, photo）', null, 400);
    }

    // 验证token
    $tokens = read_json(TOKENS_FILE, []);
    $group_data = null;
    foreach ($tokens as $t) {
        if ($t['token'] === $token) {
            $group_data = $t;
            break;
        }
    }

    if (!$group_data) {
        json_response(false, '无效的Token', null, 404);
    }

    // 记录选择
    $selections = read_json(SELECTIONS_FILE, []);
    $selection = [
        'group' => $group_data['group'],
        'group_dir' => $group_data['group_dir'],
        'token' => $token,
        'selected_photo' => $photo,
        'ip' => get_client_ip(),
        'selected_at' => date('Y-m-d H:i:s'),
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    ];
    $selections[] = $selection;
    write_json(SELECTIONS_FILE, $selections);

    json_response(true, '选择已记录，感谢您的参与！', $selection);
}

// ================================================================
// 3. 获取结果
// ================================================================
function handle_get_results() {
    verify_admin();

    $group_filter = isset($_GET['group']) ? $_GET['group'] : '';
    $token_filter = isset($_GET['token']) ? $_GET['token'] : '';

    $selections = read_json(SELECTIONS_FILE, []);

    if ($group_filter) {
        $selections = array_filter($selections, function($s) use ($group_filter) {
            return $s['group'] === $group_filter;
        });
        $selections = array_values($selections);
    }
    if ($token_filter) {
        $selections = array_filter($selections, function($s) use ($token_filter) {
            return $s['token'] === $token_filter;
        });
        $selections = array_values($selections);
    }

    // 按分组汇总
    $summary = [];
    foreach ($selections as $s) {
        $g = $s['group'];
        if (!isset($summary[$g])) {
            $summary[$g] = [
                'group' => $g,
                'token' => $s['token'],
                'total_selections' => 0,
                'photos' => [],
            ];
        }
        $photo_name = $s['selected_photo'];
        if (!isset($summary[$g]['photos'][$photo_name])) {
            $summary[$g]['photos'][$photo_name] = [
                'photo' => $photo_name,
                'count' => 0,
                'selections' => [],
            ];
        }
        $summary[$g]['photos'][$photo_name]['count']++;
        $summary[$g]['photos'][$photo_name]['selections'][] = [
            'ip' => $s['ip'],
            'time' => $s['selected_at'],
        ];
        $summary[$g]['total_selections']++;
    }

    json_response(true, 'ok', [
        'total_selections' => count($selections),
        'groups_summary' => array_values($summary),
        'all_selections' => $selections,
    ]);
}

// ================================================================
// 4. 上传ZIP文件
// ================================================================
function handle_upload() {
    verify_admin();

    if (!isset($_FILES['file'])) {
        json_response(false, '未收到文件', null, 400);
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(false, '上传失败，错误代码: ' . $file['error'], null, 400);
    }

    // 检查文件扩展名
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'zip') {
        json_response(false, '仅支持ZIP文件', null, 400);
    }

    // 保存上传的ZIP文件
    $upload_id = date('Ymd_His') . '_' . generate_token(8);
    $zip_path = UPLOADS_PATH . '/' . $upload_id . '.zip';
    move_uploaded_file($file['tmp_name'], $zip_path);

    // 解压
    $extract_path = UPLOADS_PATH . '/' . $upload_id;
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== TRUE) {
        json_response(false, '无法打开ZIP文件', null, 400);
    }
    $zip->extractTo($extract_path);
    $zip->close();

    // 读取manifest
    $manifest_path = $extract_path . '/manifest.json';
    if (!file_exists($manifest_path)) {
        // 清理
        array_map('unlink', glob("$extract_path/*"));
        rmdir($extract_path);
        unlink($zip_path);
        json_response(false, 'ZIP文件中未找到manifest.json', null, 400);
    }

    $manifest = json_decode(file_get_contents($manifest_path), true);
    if (!$manifest) {
        json_response(false, 'manifest.json格式错误', null, 400);
    }

    json_response(true, '上传成功，请调用 generate_tokens 接口生成Token', [
        'upload_id' => $upload_id,
        'manifest' => [
            'total_photos' => $manifest['total_photos'] ?? 0,
            'total_groups' => count($manifest['groups'] ?? []),
            'groups' => array_keys($manifest['groups'] ?? []),
        ]
    ]);
}

// ================================================================
// 5. 生成Token
// ================================================================
function handle_generate_tokens() {
    verify_admin();

    $upload_id = isset($_POST['upload_id']) ? $_POST['upload_id'] : '';
    if (!$upload_id) {
        json_response(false, '缺少upload_id参数', null, 400);
    }

    $extract_path = UPLOADS_PATH . '/' . $upload_id;
    $manifest_path = $extract_path . '/manifest.json';

    if (!file_exists($manifest_path)) {
        json_response(false, '上传数据不存在，请先上传ZIP文件', null, 400);
    }

    $manifest = json_decode(file_get_contents($manifest_path), true);
    if (!$manifest) {
        json_response(false, 'manifest.json读取失败', null, 400);
    }

    $groups = $manifest['groups'] ?? [];
    if (empty($groups)) {
        json_response(false, '没有找到分组信息', null, 400);
    }

    // 将照片复制到 photos 目录
    $photos_source = $extract_path . '/photos';

    // 读取已有的tokens
    $tokens = read_json(TOKENS_FILE, []);
    $new_tokens = [];

    foreach ($groups as $group_name => $photo_list) {
        // 生成唯一Token
        $token = generate_token();
        
        // 创建分组照片目录
        $group_dir = preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '_', $group_name);
        $group_dir = $group_dir ?: 'group_' . generate_token(6);
        $group_photo_path = PHOTOS_PATH . '/' . $group_dir;
        
        if (!is_dir($group_photo_path)) {
            mkdir($group_photo_path, 0755, true);
        }

        // 复制照片
        $copied_photos = [];
        foreach ($photo_list as $photo) {
            $src = $photos_source . '/' . $photo['export_name'];
            $dst = $group_photo_path . '/' . $photo['export_name'];
            if (file_exists($src)) {
                copy($src, $dst);
                $copied_photos[] = $photo;
            }
        }

        // 记录Token
        $token_entry = [
            'group' => $group_name,
            'group_dir' => $group_dir,
            'token' => $token,
            'photo_count' => count($copied_photos),
            'photos' => $copied_photos,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $tokens[] = $token_entry;
        $new_tokens[] = $token_entry;
    }

    write_json(TOKENS_FILE, $tokens);

    json_response(true, 'Token生成成功', [
        'tokens' => $new_tokens,
        'total_groups' => count($new_tokens),
    ]);
}

// ================================================================
// 6. 导出Token
// ================================================================
function handle_export_tokens() {
    verify_admin();

    $tokens = read_json(TOKENS_FILE, []);
    
    // 返回简洁版本
    $export = [];
    foreach ($tokens as $t) {
        $export[] = [
            'group' => $t['group'],
            'token' => $t['token'],
            'photo_count' => $t['photo_count'],
            'created_at' => $t['created_at'],
        ];
    }

    // 如果请求的是下载文件
    if (isset($_GET['download'])) {
        header('Content-Disposition: attachment; filename="tokens_' . date('Ymd') . '.json"');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($export, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    json_response(true, 'ok', $export);
}

// ================================================================
// 7. 导出结果
// ================================================================
function handle_export_results() {
    verify_admin();

    $selections = read_json(SELECTIONS_FILE, []);

    // 如果请求的是下载文件
    if (isset($_GET['download'])) {
        header('Content-Disposition: attachment; filename="results_' . date('Ymd') . '.json"');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($selections, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    json_response(true, 'ok', [
        'total' => count($selections),
        'results' => $selections,
    ]);
}
