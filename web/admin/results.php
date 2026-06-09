<?php
/**
 * TYTN Photo Selector - 查看选择结果
 */
require_once __DIR__ . '/../config.php';

$password = isset($_GET['pwd']) ? $_GET['pwd'] : '';
if ($password !== ADMIN_PASSWORD) {
    header('Location: ' . BASE_URL . '/admin/?pwd=' . urlencode($password));
    exit;
}

$tokens = read_json(TOKENS_FILE, []);
$selections = read_json(SELECTIONS_FILE, []);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>选择结果 - 管理后台</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
    <style>
        .results-page { max-width: 1200px; margin: 0 auto; padding: 30px 20px; }
        .results-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 24px; }
        .results-header h1 { margin: 0; font-size: 24px; color: #1a1a2e; }
        .results-header .actions { display: flex; gap: 10px; }
        .results-header .actions a {
            padding: 8px 18px; background: #4361ee; color: white;
            border-radius: 8px; text-decoration: none; font-size: 14px; font-weight: 600;
        }
        .results-header .actions a.green { background: #10b981; }

        .summary-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 30px; }
        .summary-card {
            background: white; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,0.06);
            padding: 20px; text-align: center;
        }
        .summary-card .number { font-size: 32px; font-weight: 700; color: #4361ee; }
        .summary-card .label { font-size: 14px; color: #666; margin-top: 4px; }

        .group-section { background: white; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,0.06); margin-bottom: 20px; overflow: hidden; }
        .group-header {
            padding: 16px 20px; background: #f8f9ff; border-bottom: 1px solid #eef0ff;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;
        }
        .group-header h3 { margin: 0; font-size: 16px; color: #1a1a2e; }
        .group-header .badge { font-size: 13px; color: #666; }

        .photo-result { display: flex; align-items: center; padding: 12px 20px; border-bottom: 1px solid #f0f0f0; gap: 16px; }
        .photo-result:last-child { border-bottom: none; }
        .photo-result .rank {
            width: 28px; height: 28px; border-radius: 50%; display: flex;
            align-items: center; justify-content: center; font-weight: 700; font-size: 14px; flex-shrink: 0;
        }
        .photo-result .rank.gold { background: #fef3c7; color: #d97706; }
        .photo-result .rank.silver { background: #f1f5f9; color: #64748b; }
        .photo-result .rank.bronze { background: #fed7aa; color: #c2410c; }
        .photo-result .rank.normal { background: #f3f4f6; color: #6b7280; }
        .photo-result .photo-info { flex: 1; }
        .photo-result .photo-info .name { font-weight: 500; color: #1a1a2e; font-size: 14px; }
        .photo-result .photo-info .votes { font-size: 12px; color: #999; }
        .photo-result .vote-bar {
            width: 120px; height: 8px; background: #f0f0f0; border-radius: 4px; overflow: hidden; flex-shrink: 0;
        }
        .photo-result .vote-bar .fill {
            height: 100%; background: linear-gradient(90deg, #4361ee, #3a56d4);
            border-radius: 4px; transition: width 0.5s;
        }
        .photo-result .percentage {
            width: 50px; text-align: right; font-weight: 600; font-size: 14px; color: #4361ee; flex-shrink: 0;
        }

        .no-data { text-align: center; padding: 60px; color: #999; font-size: 16px; }
        .no-data .icon { font-size: 48px; margin-bottom: 12px; }

        .detail-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .detail-table th { background: #f8f9ff; padding: 10px 16px; text-align: left; font-weight: 600; color: #1a1a2e; border-bottom: 2px solid #eef0ff; }
        .detail-table td { padding: 10px 16px; border-bottom: 1px solid #f0f0f0; color: #333; }
        .detail-table tr:hover td { background: #fafafa; }

        .tab-bar { display: flex; gap: 0; margin-bottom: 20px; background: white; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.06); }
        .tab-bar button {
            flex: 1; padding: 12px 20px; border: none; background: transparent;
            font-size: 14px; font-weight: 500; cursor: pointer; transition: all 0.2s;
            color: #666;
        }
        .tab-bar button.active { background: #4361ee; color: white; }
        .tab-bar button:hover:not(.active) { background: #f8f9ff; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
    </style>
</head>
<body>
    <div class="results-page">
        <div class="results-header">
            <div>
                <h1>📊 选择结果</h1>
                <small style="color:#999;">共有 <?= count($selections) ?> 条选择记录</small>
            </div>
            <div class="actions">
                <a href="<?= BASE_URL ?>/api.php?action=export_results&admin=<?= urlencode(ADMIN_PASSWORD) ?>&download=1" class="green">📥 下载结果JSON</a>
                <a href="<?= BASE_URL ?>/admin/?pwd=<?= urlencode(ADMIN_PASSWORD) ?>">← 返回</a>
            </div>
        </div>

        <!-- 统计卡片 -->
        <?php
        $total_groups_with_selections = count(array_unique(array_column($selections, 'group')));
        $max_selected_photo = '';
        $max_count = 0;
        $photo_counts = [];
        foreach ($selections as $s) {
            $key = $s['selected_photo'];
            $photo_counts[$key] = ($photo_counts[$key] ?? 0) + 1;
            if ($photo_counts[$key] > $max_count) {
                $max_count = $photo_counts[$key];
                $max_selected_photo = $key;
            }
        }
        ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="number"><?= count($selections) ?></div>
                <div class="label">总选择次数</div>
            </div>
            <div class="summary-card">
                <div class="number"><?= $total_groups_with_selections ?></div>
                <div class="label">已投票分组</div>
            </div>
            <div class="summary-card">
                <div class="number"><?= count($tokens) ?></div>
                <div class="label">总分组数</div>
            </div>
            <div class="summary-card">
                <div class="number"><?= count($photo_counts) ?></div>
                <div class="label">被选中的不同照片</div>
            </div>
        </div>

        <!-- Tab切换: 分组汇总 / 详细记录 -->
        <div class="tab-bar">
            <button class="active" onclick="switchTab('summary', this)">📊 分组汇总</button>
            <button onclick="switchTab('detail', this)">📋 详细记录</button>
        </div>

        <!-- 分组汇总 -->
        <div class="tab-content active" id="tab-summary">
            <?php
            // 按分组汇总
            $group_results = [];
            foreach ($selections as $s) {
                $g = $s['group'];
                if (!isset($group_results[$g])) {
                    $group_results[$g] = ['group' => $g, 'token' => $s['token'], 'photos' => []];
                }
                $pn = $s['selected_photo'];
                if (!isset($group_results[$g]['photos'][$pn])) {
                    $group_results[$g]['photos'][$pn] = ['name' => $pn, 'count' => 0];
                }
                $group_results[$g]['photos'][$pn]['count']++;
            }

            if (empty($group_results)): ?>
                <div class="no-data">
                    <div class="icon">📭</div>
                    <p>暂无选择记录</p>
                </div>
            <?php else:
                foreach ($group_results as $grp):
                    $photos = $grp['photos'];
                    $total_votes = array_sum(array_column($photos, 'count'));
                    uasort($photos, function($a, $b) { return $b['count'] - $a['count']; });
                    $rank = 0;
            ?>
                <div class="group-section">
                    <div class="group-header">
                        <h3><?= htmlspecialchars($grp['group']) ?></h3>
                        <div class="badge">共 <?= $total_votes ?> 次选择 · <?= count($photos) ?> 张照片被选</div>
                    </div>
                    <?php foreach ($photos as $p):
                        $rank++;
                        $pct = $total_votes > 0 ? round($p['count'] / $total_votes * 100) : 0;
                        $rankClass = $rank === 1 ? 'gold' : ($rank === 2 ? 'silver' : ($rank === 3 ? 'bronze' : 'normal'));
                    ?>
                    <div class="photo-result">
                        <div class="rank <?= $rankClass ?>"><?= $rank ?></div>
                        <div class="photo-info">
                            <div class="name"><?= htmlspecialchars($p['name']) ?></div>
                            <div class="votes"><?= $p['count'] ?> 票</div>
                        </div>
                        <div class="vote-bar">
                            <div class="fill" style="width: <?= $pct ?>%"></div>
                        </div>
                        <div class="percentage"><?= $pct ?>%</div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach;
            endif; ?>
        </div>

        <!-- 详细记录 -->
        <div class="tab-content" id="tab-detail">
            <?php if (empty($selections)): ?>
                <div class="no-data">
                    <div class="icon">📭</div>
                    <p>暂无选择记录</p>
                </div>
            <?php else: ?>
            <div style="overflow-x:auto;background:white;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,0.06);">
                <table class="detail-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>分组</th>
                            <th>Token</th>
                            <th>选中照片</th>
                            <th>选择者IP</th>
                            <th>选择时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_reverse($selections) as $idx => $s): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td><?= htmlspecialchars($s['group'] ?? '?') ?></td>
                            <td style="font-family:monospace;font-size:12px;"><?= htmlspecialchars($s['token'] ?? '?') ?></td>
                            <td><?= htmlspecialchars(basename($s['selected_photo'] ?? '?')) ?></td>
                            <td><?= htmlspecialchars($s['ip'] ?? '?') ?></td>
                            <td><?= htmlspecialchars($s['selected_at'] ?? '?') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
    function switchTab(tab, btn) {
        document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
        document.querySelectorAll('.tab-bar button').forEach(el => el.classList.remove('active'));
        document.getElementById('tab-' + tab).classList.add('active');
        btn.classList.add('active');
    }
    </script>
</body>
</html>
