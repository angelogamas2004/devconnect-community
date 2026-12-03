<?php

declare(strict_types=1);

require_once __DIR__ . '/init.php';
require_once __DIR__ . '/community.php';

detect_suspicious_request();

function detect_prohibited_talent_content(string $title, string $description): ?string
{
    $content = html_entity_decode(strip_tags($title . ' ' . $description), ENT_QUOTES, 'UTF-8');
    $content = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $content);
    if (!is_string($content)) {
        return null;
    }

    $sexualContentPattern = '/(?:^|[^\p{L}\p{N}])(?:sex(?:ual(?:ly)?|y|ting)?|porn(?:ography|ographic)?|nudes?|naked|explicit(?:ly)?|erotic|xxx|kantot|jakol)(?:$|[^\p{L}\p{N}])/iu';
    if (preg_match($sexualContentPattern, $content)) {
        return 'sexual_or_explicit_content';
    }

    $illegalTradePattern = '/(?:\b(?:buy|sell(?:ing)?|for sale|benta|nagbebenta|bilhin|bumili|order|deliver)\b.{0,60}\b(?:shabu|droga|cocaine|heroin|meth|ecstasy|illegal drugs?|guns?|firearms?|weapons?|bombs?|explosives?)\b|\b(?:shabu|droga|cocaine|heroin|meth|ecstasy|illegal drugs?|guns?|firearms?|weapons?|bombs?|explosives?)\b.{0,60}\b(?:for sale|benta|nagbebenta|bilhin|order|deliver)\b)/iu';
    if (preg_match($illegalTradePattern, $content)) {
        return 'illegal_trade_solicitation';
    }

    $explosiveThreatPattern = '/(?:\b(?:bombs?|bomba|explosives?)\b.{0,100}\b(?:plant(?:ed|ing)?|place(?:d)?|put|leave|left|hide|hid|threat(?:en|ened|ening)?|attack|blow|explode|detonate|nilagay|ilagay|itinago|iniwan|pasabugin|pasabog|sumabog|papasabugin|magpapasabog)\b|\b(?:plant(?:ed|ing)?|place(?:d)?|put|leave|left|hide|hid|threat(?:en|ened|ening)?|attack|blow|explode|detonate|nilagay|ilagay|itinago|iniwan|pasabugin|pasabog|sumabog|papasabugin|magpapasabog)\b.{0,100}\b(?:bombs?|bomba|explosives?)\b)/iu';
    if (preg_match($explosiveThreatPattern, $content)) {
        return 'violent_threat_or_explosive';
    }

    return null;
}

function get_interactable_talent_post(PDO $pdo, int $postId): array
{
    $stmt = $pdo->prepare(
        "SELECT p.id, p.user_id, p.title, p.description
         FROM talent_posts p
         INNER JOIN users u ON u.id = p.user_id
         WHERE p.id = ? AND u.role = 'tf_student' AND u.approval_status = 'approved'
         LIMIT 1"
    );
    $stmt->execute([$postId]);
    $post = $stmt->fetch();
    if (!$post || detect_prohibited_talent_content((string) $post['title'], (string) $post['description']) !== null) {
        throw new RuntimeException('That talent post is no longer available.');
    }

    return $post;
}

function talent_reaction_types(): array
{
    return [
        'like' => ['label' => 'Like', 'emoji' => '👍'],
        'love' => ['label' => 'Love', 'emoji' => '❤️'],
        'haha' => ['label' => 'Haha', 'emoji' => '😂'],
        'wow' => ['label' => 'Wow', 'emoji' => '😮'],
        'sad' => ['label' => 'Sad', 'emoji' => '😢'],
        'angry' => ['label' => 'Angry', 'emoji' => '😡'],
        'care' => ['label' => 'Care', 'emoji' => '🤗'],
    ];
}

function render_talent_comment_threads(array $commentsByParent, int $parentCommentId, int $postId, string $csrfToken, int $depth = 0): string
{
    $markup = '';
    foreach ($commentsByParent[$parentCommentId] ?? [] as $comment) {
        $commentId = (int) $comment['id'];
        $commentAuthor = htmlspecialchars($comment['first_name'] . ' ' . $comment['last_name'], ENT_QUOTES, 'UTF-8');
        $replyFormId = 'reply-form-' . $postId . '-' . $commentId;
        $markup .= '<article class="talent-comment"><strong>' . $commentAuthor . '</strong><p>' . nl2br(htmlspecialchars($comment['body'], ENT_QUOTES, 'UTF-8')) . '</p><small>' . htmlspecialchars($comment['created_at'], ENT_QUOTES, 'UTF-8') . '</small>';
        if ($depth < 5) {
            $markup .= '<div class="talent-comment-actions"><button class="talent-reply-toggle" type="button" aria-expanded="false" aria-controls="' . $replyFormId . '">Reply</button></div><form method="post" class="talent-comment-form talent-reply-form" id="' . $replyFormId . '" hidden><input type="hidden" name="action" value="add_post_comment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="post_id" value="' . $postId . '"><input type="hidden" name="parent_comment_id" value="' . $commentId . '"><label class="visually-hidden" for="' . $replyFormId . '-body">Reply to ' . $commentAuthor . '</label><textarea class="form-control" id="' . $replyFormId . '-body" name="body" rows="1" maxlength="2000" placeholder="Reply to ' . $commentAuthor . '..." required></textarea><button class="btn btn-primary btn-sm" type="submit">Reply</button></form>';
        }
        $replies = render_talent_comment_threads($commentsByParent, $commentId, $postId, $csrfToken, $depth + 1);
        if ($replies !== '') {
            $markup .= '<div class="talent-comment-replies">' . $replies . '</div>';
        }
        $markup .= '</article>';
    }

    return $markup;
}

function get_tf_student_warning_count(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT warning_count FROM tf_student_moderation WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);

    return max(0, (int) $stmt->fetchColumn());
}

function increment_tf_student_warning_count(PDO $pdo, int $userId): int
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare(
            'INSERT INTO tf_student_moderation (user_id, warning_count) VALUES (?, 1)
             ON DUPLICATE KEY UPDATE warning_count = warning_count + 1, updated_at = CURRENT_TIMESTAMP'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO tf_student_moderation (user_id, warning_count) VALUES (?, 1)
             ON CONFLICT(user_id) DO UPDATE SET warning_count = warning_count + 1, updated_at = CURRENT_TIMESTAMP'
        );
    }
    $stmt->execute([$userId]);

    return get_tf_student_warning_count($pdo, $userId);
}

function render_flagged_talent_posts(string $returnPage): string
{
    if (!in_array($returnPage, ['admin', 'moderation'], true)) {
        throw new InvalidArgumentException('The flagged-post return page is invalid.');
    }

    $moderationQuery = get_db()->query(
        "SELECT p.id, p.user_id, p.title, p.description, p.created_at,
                u.first_name, u.last_name
         FROM talent_posts p
         INNER JOIN users u ON u.id = p.user_id
         WHERE u.role = 'tf_student'
         ORDER BY p.id DESC
         LIMIT 500"
    );
    $moderationRows = '';
    foreach ($moderationQuery->fetchAll() as $moderationPost) {
        if (detect_prohibited_talent_content(
            (string) $moderationPost['title'],
            (string) $moderationPost['description']
        ) === null) {
            continue;
        }

        $postId = (int) $moderationPost['id'];
        $moderationRows .= '<tr><td>' . htmlspecialchars((string) $moderationPost['first_name'] . ' ' . (string) $moderationPost['last_name'], ENT_QUOTES, 'UTF-8')
            . '<br><small>TF-student #' . (int) $moderationPost['user_id'] . '</small></td><td><strong>'
            . htmlspecialchars((string) $moderationPost['title'], ENT_QUOTES, 'UTF-8') . '</strong><br>'
            . htmlspecialchars((string) $moderationPost['description'], ENT_QUOTES, 'UTF-8') . '</td><td>'
            . htmlspecialchars((string) $moderationPost['created_at'], ENT_QUOTES, 'UTF-8')
            . '</td><td><form method="post" data-confirm="Delete this flagged post?"><input type="hidden" name="action" value="delete_post"><input type="hidden" name="csrf_token" value="'
            . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="post_id" value="' . $postId
            . '"><input type="hidden" name="return_page" value="' . $returnPage
            . '"><button class="btn btn-sm btn-danger" type="submit">Delete post</button></form></td></tr>';
    }

    return '<div class="card shadow-sm mt-4"><div class="card-body"><h4>Content moderation warnings</h4><p class="text-muted">Potential sexual/explicit content and a limited set of illegal-sale solicitations are hidden from students. Review the flagged posts and delete them if they violate the rules. Automatic keyword checks can produce false positives. The system scans the latest 500 existing posts.</p><div class="table-responsive"><table class="table"><thead><tr><th>Author</th><th>Flagged post</th><th>Created</th><th>Action</th></tr></thead><tbody>'
        . ($moderationRows !== '' ? $moderationRows : '<tr><td colspan="4">No existing posts were flagged in the latest 500 posts. Delete buttons appear here when a published post is flagged.</td></tr>')
        . '</tbody></table></div></div></div>';
}

function get_dashboard_stats(): array
{
    $pdo = get_db();
    $user = current_user();

    $stats = [
        'total_requests' => 0,
        'open_requests' => 0,
        'messages' => 0,
        'students' => 0,
        'tf_students' => 0,
        'posts' => 0,
        'monthly_users' => 0,
    ];

    if (!$user) {
        return $stats;
    }

    if (($user['role'] ?? '') === 'admin') {
        $stats['total_requests'] = (int) $pdo->query('SELECT COUNT(*) FROM requests')->fetchColumn();
        $stats['open_requests'] = (int) $pdo->query("SELECT COUNT(*) FROM requests WHERE status IN ('submitted','in_review','in_progress')")->fetchColumn();
        $stats['students'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();
        $stats['tf_students'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'tf_student'")->fetchColumn();
        $stats['posts'] = (int) $pdo->query('SELECT COUNT(*) FROM talent_posts')->fetchColumn();
        $monthlyUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role IN ('student', 'tf_student') AND created_at >= ?");
        $monthlyUsers->execute([date('Y-m-01 00:00:00')]);
        $stats['monthly_users'] = (int) $monthlyUsers->fetchColumn();
    } else {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE user_id = ?');
        $stmt->execute([(int) $user['id']]);
        $stats['total_requests'] = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM requests WHERE user_id = ? AND status IN ('submitted','in_review','in_progress')");
        $stmt->execute([(int) $user['id']]);
        $stats['open_requests'] = (int) $stmt->fetchColumn();
    }

    if (($user['role'] ?? '') === 'admin') {
        $stats['messages'] = (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    } elseif (($user['role'] ?? '') === 'tf_student') {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             WHERE c.admin_id = ? OR (c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin'))"
        );
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
        $stats['messages'] = (int) $stmt->fetchColumn();
    } else {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = ?');
        $stmt->execute([(int) $user['id']]);
        $stats['messages'] = (int) $stmt->fetchColumn();
    }

    return $stats;
}

function get_admin_activity_months(): array
{
    $pdo = get_db();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $monthExpression = $driver === 'mysql'
        ? "DATE_FORMAT(created_at, '%Y-%m')"
        : "strftime('%Y-%m', created_at)";
    $months = [];
    $cursor = new DateTime('first day of this month 00:00:00');
    $cursor->modify('-5 months');
    for ($index = 0; $index < 6; $index++) {
        $months[$cursor->format('Y-m')] = [
            'label' => $cursor->format('M'),
            'users' => 0,
            'posts' => 0,
            'messages' => 0,
        ];
        $cursor->modify('+1 month');
    }

    $monthKeys = array_keys($months);
    $from = $monthKeys[0] . '-01 00:00:00';
    $tables = [
        'users' => 'users',
        'posts' => 'talent_posts',
        'messages' => 'messages',
    ];
    foreach ($tables as $bucket => $table) {
        $stmt = $pdo->prepare(
            "SELECT {$monthExpression} AS month_key, COUNT(*) AS total FROM {$table} WHERE created_at >= ? GROUP BY {$monthExpression}"
        );
        $stmt->execute([$from]);
        foreach ($stmt->fetchAll() as $row) {
            $monthKey = (string) ($row['month_key'] ?? '');
            if (isset($months[$monthKey])) {
                $months[$monthKey][$bucket] = (int) $row['total'];
            }
        }
    }

    return array_values($months);
}

function render_admin_activity_chart(array $months): string
{
    $width = 640;
    $height = 248;
    $padLeft = 36;
    $padRight = 12;
    $padTop = 16;
    $padBottom = 32;
    $plotWidth = $width - $padLeft - $padRight;
    $plotHeight = $height - $padTop - $padBottom;
    $maxValue = 1;
    foreach ($months as $month) {
        $maxValue = max($maxValue, (int) $month['users'], (int) $month['posts'], (int) $month['messages']);
    }

    $series = [
        'users' => ['color' => '#60a5fa', 'label' => 'New accounts'],
        'posts' => ['color' => '#c084fc', 'label' => 'Talent posts'],
        'messages' => ['color' => '#34d399', 'label' => 'Messages'],
    ];
    $count = count($months);
    $baseline = $padTop + $plotHeight;
    $markup = '<svg class="activity-chart-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Community activity for the last 6 months">';
    for ($tick = 0; $tick < 4; $tick++) {
        $value = (int) round($maxValue * (3 - $tick) / 3);
        $y = $padTop + ($plotHeight * $tick / 3);
        $markup .= '<line x1="' . $padLeft . '" y1="' . round($y, 1) . '" x2="' . ($width - $padRight) . '" y2="' . round($y, 1) . '" class="chart-grid"></line>';
        $markup .= '<text x="' . ($padLeft - 8) . '" y="' . round($y + 4, 1) . '" text-anchor="end" class="chart-label">' . $value . '</text>';
    }

    foreach ($series as $key => $meta) {
        $points = [];
        foreach ($months as $index => $month) {
            $x = $count === 1 ? $padLeft + ($plotWidth / 2) : $padLeft + ($index / ($count - 1)) * $plotWidth;
            $y = $baseline - (((int) $month[$key]) / $maxValue) * $plotHeight;
            $points[] = [round($x, 1), round($y, 1)];
        }

        $line = '';
        foreach ($points as $index => $point) {
            $line .= ($index === 0 ? 'M' : 'L') . $point[0] . ' ' . $point[1] . ' ';
        }
        $lastPoint = $points[$count - 1];
        $firstPoint = $points[0];
        $area = trim($line) . ' L' . $lastPoint[0] . ' ' . $baseline . ' L' . $firstPoint[0] . ' ' . $baseline . ' Z';
        $markup .= '<path d="' . $area . '" fill="' . $meta['color'] . '" fill-opacity="0.16"></path>';
        $markup .= '<path d="' . trim($line) . '" fill="none" stroke="' . $meta['color'] . '" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"></path>';
        foreach ($points as $index => $point) {
            $title = $months[$index]['label'] . ' · ' . $meta['label'] . ': ' . (int) $months[$index][$key];
            $markup .= '<circle cx="' . $point[0] . '" cy="' . $point[1] . '" r="3.6" fill="' . $meta['color'] . '"><title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></circle>';
        }
    }

    foreach ($months as $index => $month) {
        $x = $count === 1 ? $padLeft + ($plotWidth / 2) : $padLeft + ($index / ($count - 1)) * $plotWidth;
        $markup .= '<text x="' . round($x, 1) . '" y="' . ($height - 8) . '" text-anchor="middle" class="chart-label">' . htmlspecialchars($month['label'], ENT_QUOTES, 'UTF-8') . '</text>';
    }
    $markup .= '</svg>';

    return $markup;
}

function render_admin_mix_chart(int $students, int $tfStudents): string
{
    $segments = [
        ['value' => $students, 'color' => '#60a5fa', 'label' => 'Students'],
        ['value' => $tfStudents, 'color' => '#c084fc', 'label' => 'TF-students'],
    ];
    $total = $students + $tfStudents;
    $radius = 58;
    $circumference = 2 * M_PI * $radius;
    $rings = '';
    if ($total < 1) {
        $rings = '<circle cx="90" cy="90" r="58" fill="none" stroke="rgba(148,163,184,0.28)" stroke-width="16"></circle>';
    } else {
        $offset = 0.0;
        foreach ($segments as $segment) {
            if ($segment['value'] < 1) {
                continue;
            }
            $length = ($segment['value'] / $total) * $circumference;
            $gap = count(array_filter($segments, static function (array $item): bool {
                return $item['value'] > 0;
            })) > 1 && $length > 6 ? 3.0 : 0.0;
            $visible = max($length - $gap, 0.5);
            $rings .= '<circle cx="90" cy="90" r="58" fill="none" stroke="' . $segment['color'] . '" stroke-width="16" stroke-dasharray="' . round($visible, 2) . ' ' . round($circumference - $visible, 2) . '" stroke-dashoffset="' . round(-$offset, 2) . '" transform="rotate(-90 90 90)"></circle>';
            $offset += $length;
        }
    }

    $legend = '';
    foreach ($segments as $segment) {
        $legend .= '<li><span class="chart-swatch" style="background:' . $segment['color'] . '"></span><span>' . $segment['label'] . '</span><strong>' . (int) $segment['value'] . '</strong></li>';
    }

    return '<div class="mix-chart"><svg viewBox="0 0 180 180" role="img" aria-label="Students and TF-students">' . $rings . '<text x="90" y="86" text-anchor="middle" class="mix-total">' . $total . '</text><text x="90" y="106" text-anchor="middle" class="chart-label">accounts</text></svg><ul class="mix-legend">' . $legend . '</ul></div>';
}

function college_department_options(): array
{
    return [
        'College of Agriculture and Fisheries' => 'College of Agriculture and Fisheries',
        'College of Business and Good Governance' => 'College of Business and Good Governance',
        'College of Civil Engineering' => 'College of Civil Engineering',
        'College of Criminal Justice Education' => 'College of Criminal Justice Education',
        'College of Information and Communication Technology' => 'College of Information and Communication Technology',
        'College of Teacher Education' => 'College of Teacher Education',
        'Basic Education Department' => 'Basic Education Department',
    ];
}

function render_admin_department_chart(array $departmentCounts): string
{
    $departments = college_department_options();
    $counts = array_fill_keys(array_keys($departments), 0);
    $counts['Not specified'] = 0;
    foreach ($departmentCounts as $department => $count) {
        $department = (string) $department;
        if (array_key_exists($department, $counts)) {
            $counts[$department] = (int) $count;
        } else {
            $counts['Not specified'] += (int) $count;
        }
    }

    if ($counts['Not specified'] === 0) {
        unset($counts['Not specified']);
    }

    $width = 960;
    $height = 410;
    $left = 52;
    $right = 24;
    $top = 24;
    $baseline = 270;
    $plotWidth = $width - $left - $right;
    $plotHeight = $baseline - $top;
    $maximum = max(1, max($counts));
    $count = count($counts);
    $points = [];
    $markup = '<svg class="department-chart-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Line graph of student and TF-student registrations by department">';

    for ($tick = 0; $tick <= 4; $tick++) {
        $value = (int) round($maximum * $tick / 4);
        $y = $baseline - ($plotHeight * $tick / 4);
        $markup .= '<line x1="' . $left . '" y1="' . round($y, 1) . '" x2="' . ($width - $right)
            . '" y2="' . round($y, 1) . '" class="chart-grid"></line><text x="' . ($left - 10)
            . '" y="' . round($y + 4, 1) . '" text-anchor="end" class="chart-label">' . $value . '</text>';
    }

    foreach ($counts as $department => $departmentCount) {
        $index = count($points);
        $x = $count === 1 ? $left + ($plotWidth / 2) : $left + ($index / ($count - 1)) * $plotWidth;
        $y = $baseline - (((int) $departmentCount / $maximum) * $plotHeight);
        $points[] = [
            'x' => round($x, 1),
            'y' => round($y, 1),
            'department' => (string) $department,
            'count' => (int) $departmentCount,
        ];
    }

    $line = '';
    foreach ($points as $index => $point) {
        $line .= ($index === 0 ? 'M' : ' L') . $point['x'] . ' ' . $point['y'];
    }
    if ($line !== '') {
        $markup .= '<path d="' . $line . '" class="department-chart-line"></path>';
    }

    foreach ($points as $point) {
        $markup .= '<circle cx="' . $point['x'] . '" cy="' . $point['y'] . '" r="5" class="department-chart-point"><title>'
            . htmlspecialchars($point['department'] . ': ' . $point['count'] . ' registrations', ENT_QUOTES, 'UTF-8')
            . '</title></circle><text x="' . $point['x'] . '" y="' . max(15, $point['y'] - 11)
            . '" text-anchor="middle" class="department-chart-value">' . $point['count'] . '</text>';

        $words = explode(' ', $point['department']);
        $labelLines = [];
        $currentLine = '';
        foreach ($words as $word) {
            $candidate = $currentLine === '' ? $word : $currentLine . ' ' . $word;
            if (strlen($candidate) > 22 && $currentLine !== '') {
                $labelLines[] = $currentLine;
                $currentLine = $word;
            } else {
                $currentLine = $candidate;
            }
        }
        if ($currentLine !== '') {
            $labelLines[] = $currentLine;
        }

        $markup .= '<text x="' . $point['x'] . '" y="' . ($baseline + 22)
            . '" text-anchor="middle" class="department-chart-category">';
        foreach ($labelLines as $lineIndex => $labelLine) {
            $markup .= '<tspan x="' . $point['x'] . '" dy="' . ($lineIndex === 0 ? 0 : 14) . '">'
                . htmlspecialchars($labelLine, ENT_QUOTES, 'UTF-8') . '</tspan>';
        }
        $markup .= '</text>';
    }

    return $markup . '</svg>';
}

function delete_stored_attachment(string $storedPath): void
{
    if ($storedPath === '') {
        return;
    }

    if (strpos($storedPath, '/IT_support/uploads/') === 0) {
        $fileName = basename($storedPath);
        if (!preg_match('/^upload_[A-Za-z0-9_.-]+$/D', $fileName)) {
            return;
        }
        $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'legacy-uploads';
    } else {
        $fileName = basename($storedPath);
        if (!preg_match('/^[a-f0-9]{64}\.bin$/D', $fileName)) {
            return;
        }
        $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'uploads';
    }

    $resolvedFile = private_storage_resolve_file($uploadDirectory, $fileName);
    if ($resolvedFile === false) {
        return;
    }

    unlink($resolvedFile);
}

function display_role(string $role): string
{
    if ($role === 'tf_student') {
        return 'TF-student';
    }
    if ($role === 'admin') {
        return 'Administrator';
    }
    return 'Student';
}

function get_student_friendship(PDO $pdo, int $userId, int $otherUserId): ?array
{
    $userOneId = min($userId, $otherUserId);
    $userTwoId = max($userId, $otherUserId);
    $stmt = $pdo->prepare(
        'SELECT user_one_id, user_two_id, requested_by, status
         FROM student_friendships
         WHERE user_one_id = ? AND user_two_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userOneId, $userTwoId]);
    $friendship = $stmt->fetch();
    return $friendship ?: null;
}

function get_student_friend_counts(int $userId): array
{
    $stmt = get_db()->prepare(
        "SELECT COUNT(*)
         FROM student_friendships
         WHERE status = 'accepted' AND (user_one_id = ? OR user_two_id = ?)"
    );
    $stmt->execute([$userId, $userId]);
    $friendCount = (int) $stmt->fetchColumn();
    return ['following' => $friendCount, 'followers' => $friendCount];
}

function get_incoming_friend_request_count(int $userId): int
{
    $stmt = get_db()->prepare(
        "SELECT COUNT(*)
         FROM student_friendships
         WHERE status = 'pending' AND requested_by <> ?
           AND (user_one_id = ? OR user_two_id = ?)"
    );
    $stmt->execute([$userId, $userId, $userId]);
    return (int) $stmt->fetchColumn();
}

function render_friend_action_form(string $operation, int $targetUserId, string $label, string $buttonClass, bool $confirm = false): string
{
    $confirmMessage = '';
    if ($operation === 'hide') {
        $confirmMessage = 'Hide this friend from your list? Your accepted friendship will remain.';
    } elseif ($operation === 'delete' && $label === 'Cancel request') {
        $confirmMessage = 'Cancel your pending friend request?';
    } elseif ($operation === 'delete') {
        $confirmMessage = 'Delete this pending friend request?';
    }
    $confirmAttribute = $confirm
        ? ' data-confirm="' . htmlspecialchars($confirmMessage !== '' ? $confirmMessage : $label . '?', ENT_QUOTES, 'UTF-8') . '"'
        : '';
    return '<form method="post" class="friend-action-form"' . $confirmAttribute . '>'
        . '<input type="hidden" name="action" value="manage_friendship">'
        . '<input type="hidden" name="operation" value="' . htmlspecialchars($operation, ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="target_user_id" value="' . $targetUserId . '">'
        . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">'
        . '<button class="btn ' . htmlspecialchars($buttonClass, ENT_QUOTES, 'UTF-8') . '" type="submit">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button>'
        . '</form>';
}

function render_friendship_controls(int $viewerId, int $targetUserId, ?string $status, int $requestedBy, bool $isHidden): string
{
    if ($viewerId === $targetUserId) {
        return '';
    }

    if ($status === null) {
        return render_friend_action_form('request', $targetUserId, 'Add', 'btn-primary');
    }
    if ($status === 'pending' && $requestedBy === $viewerId) {
        return '<span class="friend-status">Request sent</span>'
            . render_friend_action_form('delete', $targetUserId, 'Cancel request', 'btn-outline-secondary', true);
    }
    if ($status === 'pending') {
        return render_friend_action_form('accept', $targetUserId, 'Confirm', 'btn-primary')
            . render_friend_action_form('delete', $targetUserId, 'Delete', 'btn-outline-danger', true);
    }
    if ($status === 'accepted' && $isHidden) {
        return '<span class="friend-status">Hidden</span>'
            . render_friend_action_form('restore', $targetUserId, 'Show', 'btn-outline-primary');
    }
    return '<span class="friend-status"><i class="bi bi-people-fill me-1"></i>Friends</span>'
        . render_friend_action_form('hide', $targetUserId, 'Delete', 'btn-outline-danger', true);
}

function render_friend_counts(array $counts): string
{
    return '<div class="friend-profile-counts">'
        . '<div><strong>' . (int) $counts['followers'] . '</strong><span>Followers</span></div>'
        . '<div><strong>' . (int) $counts['following'] . '</strong><span>Following</span></div>'
        . '</div>';
}

function render_profile_friends_preview(int $profileUserId): string
{
    $friends = get_db()->prepare(
        "SELECT u.id, u.role, u.first_name, u.last_name, u.profile_photo_path
         FROM student_friendships f
         INNER JOIN users u
           ON u.id = CASE WHEN f.user_one_id = ? THEN f.user_two_id ELSE f.user_one_id END
         WHERE f.status = 'accepted'
           AND (f.user_one_id = ? OR f.user_two_id = ?)
           AND u.id <> ?
           AND u.approval_status <> 'suspended'
           AND (u.role = 'student' OR (u.role = 'tf_student' AND u.approval_status = 'approved'))
         ORDER BY f.updated_at DESC, u.id
         LIMIT 6"
    );
    $friends->execute([$profileUserId, $profileUserId, $profileUserId, $profileUserId]);
    $cards = '';
    foreach ($friends->fetchAll() as $friend) {
        $friendId = (int) $friend['id'];
        $profilePage = $friend['role'] === 'tf_student' ? 'tf-profile' : 'student-profile';
        $friendUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => $profilePage,
            'user_id' => $friendId,
        ]);
        $name = htmlspecialchars(trim((string) $friend['first_name'] . ' ' . (string) $friend['last_name']), ENT_QUOTES, 'UTF-8');
        if (!empty($friend['profile_photo_path'])) {
            $avatar = '<img src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                'page' => 'student-profile-photo',
                'user_id' => $friendId,
            ]), ENT_QUOTES, 'UTF-8') . '" alt="">';
        } else {
            $avatar = '<span aria-hidden="true">' . htmlspecialchars(strtoupper(substr((string) $friend['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $cards .= '<a class="profile-friend-tile" href="' . htmlspecialchars($friendUrl, ENT_QUOTES, 'UTF-8') . '">'
            . $avatar . '<strong>' . $name . '</strong></a>';
    }

    return $cards !== ''
        ? '<div class="profile-friend-preview-grid">' . $cards . '</div>'
        : '<div class="profile-empty-state">No friends to show yet.</div>';
}

function render_student_profile_page(
    array $profile,
    int $profileUserId,
    string $avatarUrl,
    bool $isOwner,
    string $actionsMarkup,
    string $postsMarkup,
    string $photosMarkup,
    string $friendsMarkup,
    string $editMarkup = ''
): string {
    $fullName = trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name']);
    $escapedName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $initial = htmlspecialchars(strtoupper(substr((string) $profile['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8');
    $role = htmlspecialchars(display_role((string) $profile['role']), ENT_QUOTES, 'UTF-8');
    $department = trim((string) ($profile['college_department'] ?? ''));
    $joined = trim((string) ($profile['created_at'] ?? ''));
    $joined = $joined !== '' ? substr($joined, 0, 10) : 'Not available';
    $friendCount = (int) get_student_friend_counts($profileUserId)['followers'];
    $avatarMarkup = !empty($profile['profile_photo_path']) && !empty($profile['profile_photo_mime']) && $avatarUrl !== ''
        ? '<img class="profile-facebook-avatar" src="' . htmlspecialchars($avatarUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . $escapedName . '">'
        : '<span class="profile-facebook-avatar profile-facebook-avatar-fallback" aria-hidden="true">' . $initial . '</span>';
    if (!empty($profile['cover_photo_path']) && !empty($profile['cover_photo_mime'])) {
        $coverUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => 'student-cover-photo',
            'user_id' => $profileUserId,
        ]);
        $coverMarkup = '<img src="' . htmlspecialchars($coverUrl, ENT_QUOTES, 'UTF-8') . '" alt="">';
    } else {
        $coverMarkup = '<div class="profile-cover-placeholder"><i class="bi bi-image" aria-hidden="true"></i><span>Student profile</span></div>';
    }
    $profileLink = app_base_path() . '/index.php?page=profile';
    $canEditStudentProfile = $isOwner && in_array($profile['role'] ?? '', ['student', 'tf_student'], true);
    $helpCenterMarkup = $canEditStudentProfile
        ? '<section class="profile-facebook-card profile-help-center" id="profile-help-center"><div class="profile-help-center-heading"><span class="profile-help-center-icon"><i class="bi bi-life-preserver" aria-hidden="true"></i></span><div><h2>Help Center</h2><p>Message an admin for help or to report an issue.</p></div></div><form method="post"><input type="hidden" name="action" value="start_report_chat"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><button class="profile-blue-button" type="submit"><i class="bi bi-chat-dots-fill" aria-hidden="true"></i>Contact admin</button></form></section>'
        : '';
    $coverAction = $canEditStudentProfile
        ? '<a class="profile-cover-edit" href="' . htmlspecialchars($profileLink . '#profile-edit-cover', ENT_QUOTES, 'UTF-8') . '"><i class="bi bi-camera-fill" aria-hidden="true"></i><span>Edit cover photo</span></a>'
        : '';
    $bio = trim((string) ($profile['bio'] ?? ''));
    $bioMarkup = $bio !== ''
        ? nl2br(htmlspecialchars($bio, ENT_QUOTES, 'UTF-8'))
        : ($isOwner ? 'Add a short introduction to your profile.' : 'No introduction added yet.');
    $departmentMarkup = $department !== ''
        ? '<li><i class="bi bi-mortarboard-fill" aria-hidden="true"></i><span>Studies ' . htmlspecialchars($department, ENT_QUOTES, 'UTF-8') . '</span></li>'
        : '';
    $emailMarkup = $isOwner && !empty($profile['email'])
        ? '<li><i class="bi bi-envelope-fill" aria-hidden="true"></i><span>' . htmlspecialchars((string) $profile['email'], ENT_QUOTES, 'UTF-8') . '</span></li>'
        : '';
    $editAction = $isOwner
        ? '<a class="profile-blue-button" href="' . htmlspecialchars($profileLink . '#profile-edit', ENT_QUOTES, 'UTF-8') . '"><i class="bi bi-pencil-fill me-1" aria-hidden="true"></i>Edit profile</a>'
        : '';
    $friendsLink = app_base_path() . '/index.php?page=friends';
    $communityLink = app_base_path() . '/index.php?page=community';
    $markup = '<section class="profile-facebook-page"><header class="profile-facebook-header">'
        . '<div class="profile-facebook-cover">' . $coverMarkup . $coverAction . '</div>'
        . '<div class="profile-facebook-identity"><div class="profile-facebook-avatar-wrap">' . $avatarMarkup;
    if ($isOwner) {
        $markup .= '<a class="profile-avatar-edit" href="' . htmlspecialchars($profileLink . '#profile-edit-photo', ENT_QUOTES, 'UTF-8') . '" aria-label="Edit profile photo"><i class="bi bi-camera-fill"></i></a>';
    }
    $markup .= '</div><div class="profile-facebook-user-info"><h1>' . $escapedName . '</h1><p>'
        . $role . ($department !== '' ? ' · ' . htmlspecialchars($department, ENT_QUOTES, 'UTF-8') : '')
        . '</p><div class="profile-facebook-stats"><strong>' . $friendCount . '</strong> friends</div></div>'
        . '<div class="profile-facebook-actions">' . $editAction . $actionsMarkup . '</div></div>'
        . '<nav class="profile-facebook-tabs" aria-label="Profile sections">'
        . '<a href="#profile-posts">Posts</a><a href="#profile-about">About</a>'
        . '<a href="#profile-photos">Photos</a><a href="#profile-friends">Friends</a>'
        . '<a href="#profile-more">More</a></nav></header>'
        . '<div class="profile-facebook-layout"><aside class="profile-facebook-sidebar">'
        . '<section class="profile-facebook-card" id="profile-about"><h2>Intro</h2><p class="profile-intro-bio">' . $bioMarkup . '</p>'
        . '<ul class="profile-about-list">' . $departmentMarkup
        . '<li><i class="bi bi-person-badge-fill" aria-hidden="true"></i><span>' . $role . '</span></li>'
        . '<li><i class="bi bi-calendar3" aria-hidden="true"></i><span>Joined ' . htmlspecialchars($joined, ENT_QUOTES, 'UTF-8') . '</span></li>'
        . $emailMarkup . '</ul>';
    if ($isOwner) {
        $markup .= '<a class="profile-text-link" href="' . htmlspecialchars($profileLink . '#profile-edit', ENT_QUOTES, 'UTF-8') . '">Edit your details</a>';
    }
    $markup .= '</section><section class="profile-facebook-card" id="profile-friends"><div class="profile-section-heading"><div><h2>Friends</h2><p>' . $friendCount . ' connections</p></div>'
        . '<a href="' . htmlspecialchars($friendsLink, ENT_QUOTES, 'UTF-8') . '">See all</a></div>' . $friendsMarkup . '</section>'
        . '<section class="profile-facebook-card" id="profile-photos"><div class="profile-section-heading"><h2>Photos</h2></div>'
        . '<div class="profile-photo-preview-grid">' . $photosMarkup . '</div></section>'
        . '<section class="profile-facebook-card profile-more-card" id="profile-more"><h2>More</h2><p>Connect with classmates and share updates with your community.</p>'
        . '<a class="profile-text-link" href="' . htmlspecialchars($friendsLink, ENT_QUOTES, 'UTF-8') . '">Explore friends</a>'
        . '<a class="profile-text-link" href="' . htmlspecialchars($communityLink, ENT_QUOTES, 'UTF-8') . '">Open Community</a></section>'
        . $helpCenterMarkup
        . '</aside><div class="profile-facebook-main" id="profile-posts">';
    if ($isOwner && in_array($profile['role'] ?? '', ['student', 'tf_student'], true)) {
        $markup .= '<a class="profile-create-post-link" href="' . htmlspecialchars($communityLink, ENT_QUOTES, 'UTF-8') . '"><span class="profile-mini-avatar">' . $initial . '</span><span>What\'s on your mind?</span><i class="bi bi-images" aria-hidden="true"></i></a>';
    }
    $markup .= '<div class="profile-section-heading profile-post-heading"><h2>Posts</h2>';
    if ($isOwner) {
        $markup .= '<a href="' . htmlspecialchars($communityLink, ENT_QUOTES, 'UTF-8') . '">Open Community</a>';
    }
    $markup .= '</div>' . $postsMarkup . '</div></div>' . $editMarkup . '</section>';

    return $markup;
}

function get_recent_requests(): array
{
    $pdo = get_db();
    $user = current_user();

    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->query('SELECT r.*, u.first_name, u.last_name FROM requests r LEFT JOIN users u ON u.id = r.user_id ORDER BY r.updated_at DESC LIMIT 5');
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare('SELECT * FROM requests WHERE user_id = ? ORDER BY updated_at DESC LIMIT 5');
    $stmt->execute([(int) $user['id']]);
    return $stmt->fetchAll();
}

function get_recent_notifications(): array
{
    $pdo = get_db();
    $user = current_user();
    if (!$user) {
        return [];
    }

    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5');
    $stmt->execute([(int) $user['id']]);
    return $stmt->fetchAll();
}

function get_conversation_list(bool $supportOnly = false): array
{
    $pdo = get_db();
    $user = current_user();

    if ($user['role'] === 'admin') {
        $nameExpression = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "CONCAT(u.first_name, ' ', u.last_name)"
            : "u.first_name || ' ' || u.last_name";
        $stmt = $pdo->query(
            "SELECT c.id, c.user_id, c.admin_id, c.title, {$nameExpression} AS participant_name, u.id AS participant_id,
                    u.role AS participant_role, u.profile_photo_path AS participant_photo_path,
                    u.profile_photo_mime AS participant_photo_mime,
                    (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_message,
                    (SELECT created_at FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_message_time
             FROM conversations c LEFT JOIN users u ON u.id = c.user_id ORDER BY c.id DESC"
        );
        return $stmt->fetchAll();
    }

    $nameExpression = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "CONCAT(u.first_name, ' ', u.last_name)"
        : "u.first_name || ' ' || u.last_name";
    if ($user['role'] === 'tf_student') {
        if ($supportOnly) {
            $stmt = $pdo->prepare(
                "SELECT c.id, c.user_id, c.admin_id, c.title,
                        {$nameExpression} AS participant_name, u.id AS participant_id,
                        u.role AS participant_role, u.profile_photo_path AS participant_photo_path,
                        u.profile_photo_mime AS participant_photo_mime,
                        (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_message
                 FROM conversations c
                 LEFT JOIN users u ON u.id = c.admin_id
                 WHERE c.user_id = ? AND u.role = 'admin'
                 ORDER BY c.created_at DESC LIMIT 20"
            );
            $stmt->execute([(int) $user['id']]);
            return $stmt->fetchAll();
        }

        $stmt = $pdo->prepare(
            "SELECT c.id, c.user_id, c.admin_id, c.title,
                    {$nameExpression} AS participant_name, u.id AS participant_id,
                    u.role AS participant_role, u.profile_photo_path AS participant_photo_path,
                    u.profile_photo_mime AS participant_photo_mime,
                    (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_message
             FROM conversations c
             LEFT JOIN users u ON u.id = CASE WHEN c.admin_id = ? THEN c.user_id ELSE c.admin_id END
             WHERE c.admin_id = ?
             ORDER BY c.created_at DESC LIMIT 20"
        );
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
        return $stmt->fetchAll();
    }

    $conversationTypeCondition = $supportOnly
        ? "u.role = 'admin'"
        : "u.role = 'tf_student'";
    $stmt = $pdo->prepare(
        "SELECT c.id, c.user_id, c.admin_id, c.title, {$nameExpression} AS participant_name,
                u.id AS participant_id, u.profile_photo_path AS participant_photo_path,
                u.profile_photo_mime AS participant_photo_mime,
                (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_message
         FROM conversations c LEFT JOIN users u ON u.id = c.admin_id
         WHERE c.user_id = ? AND {$conversationTypeCondition}
         ORDER BY c.created_at DESC LIMIT 20"
    );
    $stmt->execute([(int) $user['id']]);
    return $stmt->fetchAll();
}

function is_support_conversation_for_user(int $conversationId, array $user): bool
{
    if ($conversationId < 1 || !in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
        return false;
    }

    $stmt = get_db()->prepare(
        "SELECT 1
         FROM conversations c
         INNER JOIN users support_user ON support_user.id = c.admin_id AND support_user.role = 'admin'
         WHERE c.id = ? AND c.user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$conversationId, (int) $user['id']]);

    return (bool) $stmt->fetchColumn();
}

function get_conversation_messages(int $conversationId): array
{
    $pdo = get_db();
    $user = current_user();
    if (!$user) {
        return [];
    }

    if ($user['role'] === 'admin') {
        $stmt = $pdo->prepare('SELECT m.*, u.id AS sender_user_id, u.first_name, u.last_name, u.role, u.profile_photo_path, u.profile_photo_mime FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? ORDER BY m.created_at ASC');
        $stmt->execute([$conversationId]);
    } elseif ($user['role'] === 'tf_student') {
        $stmt = $pdo->prepare(
            "SELECT m.*, u.id AS sender_user_id, u.first_name, u.last_name, u.role,
                    u.profile_photo_path, u.profile_photo_mime
             FROM messages m
             LEFT JOIN users u ON u.id = m.sender_id
             INNER JOIN conversations c ON c.id = m.conversation_id
             WHERE m.conversation_id = ?
               AND (c.admin_id = ? OR (c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin')))
             ORDER BY m.created_at ASC"
        );
        $stmt->execute([$conversationId, (int) $user['id'], (int) $user['id']]);
    } else {
        $stmt = $pdo->prepare('SELECT m.*, u.id AS sender_user_id, u.first_name, u.last_name, u.role, u.profile_photo_path, u.profile_photo_mime FROM messages m LEFT JOIN users u ON u.id = m.sender_id INNER JOIN conversations c ON c.id = m.conversation_id WHERE m.conversation_id = ? AND c.user_id = ? ORDER BY m.created_at ASC');
        $stmt->execute([$conversationId, (int) $user['id']]);
    }

    return $stmt->fetchAll();
}

function mark_conversation_messages_read(int $conversationId, array $user): void
{
    if ($conversationId < 1) {
        return;
    }

    $pdo = get_db();
    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->prepare(
            'UPDATE messages SET read_at = CURRENT_TIMESTAMP WHERE conversation_id = ? AND sender_id <> ? AND read_at IS NULL AND EXISTS (SELECT 1 FROM conversations c WHERE c.id = messages.conversation_id AND c.admin_id = ?)'
        );
        $stmt->execute([$conversationId, (int) $user['id'], (int) $user['id']]);
        return;
    }
    if (($user['role'] ?? '') === 'tf_student') {
        $stmt = $pdo->prepare(
            "UPDATE messages SET read_at = CURRENT_TIMESTAMP
             WHERE conversation_id = ? AND sender_id <> ? AND read_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM conversations c
                   WHERE c.id = messages.conversation_id
                     AND (c.admin_id = ? OR (c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin')))
               )"
        );
        $stmt->execute([$conversationId, (int) $user['id'], (int) $user['id'], (int) $user['id']]);
        return;
    }

    $stmt = $pdo->prepare(
        'UPDATE messages SET read_at = CURRENT_TIMESTAMP WHERE conversation_id = ? AND sender_id <> ? AND read_at IS NULL AND EXISTS (SELECT 1 FROM conversations c WHERE c.id = messages.conversation_id AND c.user_id = ?)'
    );
    $stmt->execute([$conversationId, (int) $user['id'], (int) $user['id']]);
}

function get_unread_message_count(bool $supportOnly = false): int
{
    $user = current_user();
    if (!$user) {
        return 0;
    }

    $pdo = get_db();
    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id WHERE c.admin_id = ? AND m.sender_id <> ? AND m.read_at IS NULL'
        );
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
    } elseif (($user['role'] ?? '') === 'tf_student') {
        $stmt = $pdo->prepare($supportOnly
            ? "SELECT COUNT(*) FROM messages m
               INNER JOIN conversations c ON c.id = m.conversation_id
               WHERE c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin')
                 AND m.sender_id <> ? AND m.read_at IS NULL"
            : 'SELECT COUNT(*) FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id WHERE c.admin_id = ? AND m.sender_id <> ? AND m.read_at IS NULL');
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
    } else {
        $recipientRole = $supportOnly ? 'admin' : 'tf_student';
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             INNER JOIN users recipient ON recipient.id = c.admin_id AND recipient.role = ?
             WHERE c.user_id = ? AND m.sender_id <> ? AND m.read_at IS NULL"
        );
        $stmt->execute([$recipientRole, (int) $user['id'], (int) $user['id']]);
        return (int) $stmt->fetchColumn();
    }

    return (int) $stmt->fetchColumn();
}

function get_latest_unread_conversation_route(array $user): array
{
    $pdo = get_db();
    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->prepare(
            'SELECT c.id FROM conversations c
             INNER JOIN messages m ON m.conversation_id = c.id
             WHERE c.admin_id = ? AND m.sender_id <> ? AND m.read_at IS NULL
             ORDER BY m.id DESC LIMIT 1'
        );
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
    } elseif (($user['role'] ?? '') === 'tf_student') {
        $stmt = $pdo->prepare(
            "SELECT c.id,
                    CASE WHEN recipient.role = 'admin' THEN 'help-center' ELSE 'messages' END AS target_page
             FROM conversations c
             INNER JOIN users recipient ON recipient.id = c.admin_id
             INNER JOIN messages m ON m.conversation_id = c.id
             WHERE m.sender_id <> ? AND m.read_at IS NULL
               AND (c.admin_id = ? OR (c.user_id = ? AND recipient.role = 'admin'))
             ORDER BY m.id DESC LIMIT 1"
        );
        $stmt->execute([(int) $user['id'], (int) $user['id'], (int) $user['id']]);
    } else {
        $stmt = $pdo->prepare(
            "SELECT c.id,
                    CASE WHEN recipient.role = 'admin' THEN 'help-center' ELSE 'messages' END AS target_page
             FROM conversations c
             INNER JOIN users recipient ON recipient.id = c.admin_id
             INNER JOIN messages m ON m.conversation_id = c.id
             WHERE c.user_id = ? AND m.sender_id <> ? AND m.read_at IS NULL
             ORDER BY m.id DESC LIMIT 1"
        );
        $stmt->execute([(int) $user['id'], (int) $user['id']]);
    }

    $conversation = $stmt->fetch();
    return [
        'id' => (int) ($conversation['id'] ?? 0),
        'page' => (string) ($conversation['target_page'] ?? 'messages'),
    ];
}

function get_user_list(): array
{
    $pdo = get_db();
    $stmt = $pdo->query('SELECT id, first_name, last_name, email, role, approval_status, college_department, created_at FROM users ORDER BY created_at DESC');
    return $stmt->fetchAll();
}

function detect_file_mime_type(string $filePath): ?string
{
    if (class_exists('finfo')) {
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        if (private_storage_is_database()) {
            $contents = file_get_contents($filePath);
            if ($contents === false) {
                return null;
            }
            $mimeType = $fileInfo->buffer($contents);
        } else {
            $mimeType = $fileInfo->file($filePath);
        }
        return is_string($mimeType) ? $mimeType : null;
    }

    $imageInfo = @getimagesize($filePath);
    return is_array($imageInfo) && isset($imageInfo['mime']) && is_string($imageInfo['mime'])
        ? $imageInfo['mime']
        : null;
}

function store_private_image_upload(string $fieldName, string $directoryName): array
{
    if (
        !isset($_FILES[$fieldName])
        || !is_array($_FILES[$fieldName])
        || !isset($_FILES[$fieldName]['error'], $_FILES[$fieldName]['tmp_name'], $_FILES[$fieldName]['size'])
        || !is_string($_FILES[$fieldName]['tmp_name'])
        || !is_numeric($_FILES[$fieldName]['error'])
        || !is_numeric($_FILES[$fieldName]['size'])
        || (int) $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE
    ) {
        throw new RuntimeException('Choose an image to upload.');
    }

    $file = $_FILES[$fieldName];
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('The image upload failed. Check the server upload-size limits and try again.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Images must be smaller than 5 MB.');
    }

    $mimeType = detect_file_mime_type($file['tmp_name']);
    if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new RuntimeException('Upload a JPG, PNG, or WebP image.');
    }

    if (!preg_match('/^[a-z0-9-]{1,40}$/D', $directoryName)) {
        throw new RuntimeException('Unable to prepare private image storage.');
    }
    $directory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . $directoryName;
    if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))) {
        throw new RuntimeException('Unable to prepare private image storage.');
    }

    $storedName = bin2hex(random_bytes(32)) . '.bin';
    $targetPath = $directory . DIRECTORY_SEPARATOR . $storedName;
    if (!private_storage_save_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException('Unable to save the image securely.');
    }
    if (!chmod($targetPath, 0600)) {
        unlink($targetPath);
        throw new RuntimeException('Unable to secure the uploaded image.');
    }

    return ['path' => $storedName, 'mime' => $mimeType];
}

function output_private_image(string $directoryName, string $storedName, string $mimeType, bool $allowBrowserCache = false): void
{
    if (
        !preg_match('/^[a-f0-9]{64}\.bin$/D', $storedName)
        || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
        || !preg_match('/^[a-z0-9-]{1,40}$/D', $directoryName)
    ) {
        http_response_code(404);
        exit('Image not found.');
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $directory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . $directoryName;
    $imageContents = null;
    if (private_storage_is_database()) {
        $imageContents = file_get_contents($directory . DIRECTORY_SEPARATOR . $storedName);
        if ($imageContents === false) {
            http_response_code(404);
            exit('Image not found.');
        }
        $contentLength = strlen($imageContents);
    } else {
        $resolvedFile = private_storage_resolve_file($directory, $storedName);
        if ($resolvedFile === false) {
            http_response_code(404);
            exit('Image not found.');
        }
        $contentLength = filesize($resolvedFile);
        if ($contentLength === false) {
            http_response_code(404);
            exit('Image not found.');
        }
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline');
    header('Content-Length: ' . (string) $contentLength);
    header('Cache-Control: ' . ($allowBrowserCache ? 'private, max-age=300' : 'private, no-store'));
    header('X-Content-Type-Options: nosniff');
    if ($imageContents !== null) {
        echo $imageContents;
    } else {
        readfile($resolvedFile);
    }
    exit;
}

function store_private_video_upload(string $fieldName, string $directoryName): array
{
    if (
        !isset($_FILES[$fieldName])
        || !is_array($_FILES[$fieldName])
        || !isset($_FILES[$fieldName]['error'], $_FILES[$fieldName]['tmp_name'], $_FILES[$fieldName]['size'])
        || !is_string($_FILES[$fieldName]['tmp_name'])
        || !is_numeric($_FILES[$fieldName]['error'])
        || !is_numeric($_FILES[$fieldName]['size'])
        || (int) $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE
    ) {
        throw new RuntimeException('Choose a video to upload.');
    }

    $file = $_FILES[$fieldName];
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('The video upload failed. Check the server upload-size limits and try again.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 25 * 1024 * 1024) {
        throw new RuntimeException('Videos must be 25 MB or smaller.');
    }

    $mimeType = detect_file_mime_type($file['tmp_name']);
    if (!in_array($mimeType, ['video/mp4', 'video/webm'], true)) {
        throw new RuntimeException('Upload an MP4 or WebM video.');
    }
    if (!preg_match('/^[a-z0-9-]{1,40}$/D', $directoryName)) {
        throw new RuntimeException('Unable to prepare private video storage.');
    }
    $directory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . $directoryName;
    if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))) {
        throw new RuntimeException('Unable to prepare private video storage.');
    }

    $storedName = bin2hex(random_bytes(32)) . '.bin';
    $targetPath = $directory . DIRECTORY_SEPARATOR . $storedName;
    if (!private_storage_save_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException('Unable to save the video securely.');
    }
    if (!chmod($targetPath, 0600)) {
        unlink($targetPath);
        throw new RuntimeException('Unable to secure the uploaded video.');
    }

    return ['path' => $storedName, 'mime' => $mimeType];
}

function output_private_video(string $directoryName, string $storedName, string $mimeType): void
{
    if (
        !preg_match('/^[a-f0-9]{64}\.bin$/D', $storedName)
        || !in_array($mimeType, ['video/mp4', 'video/webm'], true)
        || !preg_match('/^[a-z0-9-]{1,40}$/D', $directoryName)
    ) {
        http_response_code(404);
        exit('Video not found.');
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $directory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . $directoryName;
    $videoContents = null;
    if (private_storage_is_database()) {
        $videoContents = file_get_contents($directory . DIRECTORY_SEPARATOR . $storedName);
        if ($videoContents === false) {
            http_response_code(404);
            exit('Video not found.');
        }
        $fileSize = strlen($videoContents);
    } else {
        $resolvedFile = private_storage_resolve_file($directory, $storedName);
        if ($resolvedFile === false) {
            http_response_code(404);
            exit('Video not found.');
        }
        $fileSize = filesize($resolvedFile);
    }
    if ($fileSize === false || $fileSize < 1) {
        http_response_code(404);
        exit('Video not found.');
    }
    $start = 0;
    $end = $fileSize - 1;
    $rangeHeader = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($rangeHeader !== '') {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/D', $rangeHeader, $range)) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }
        if ($range[1] === '') {
            $suffixLength = (int) $range[2];
            if ($suffixLength < 1) {
                http_response_code(416);
                header('Content-Range: bytes */' . $fileSize);
                exit;
            }
            $start = max(0, $fileSize - $suffixLength);
        } else {
            $start = (int) $range[1];
            if ($range[2] !== '') {
                $end = min($fileSize - 1, (int) $range[2]);
            }
        }
        if ($start > $end || $start >= $fileSize) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
    }

    $handle = null;
    if ($videoContents === null) {
        $handle = fopen($resolvedFile, 'rb');
        if ($handle === false || fseek($handle, $start) !== 0) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            http_response_code(404);
            exit('Video not found.');
        }
    }
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . (string) ($end - $start + 1));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $remaining = $end - $start + 1;
    if ($videoContents !== null) {
        $offset = $start;
        while ($remaining > 0) {
            $chunk = substr($videoContents, $offset, min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            echo $chunk;
            $offset += strlen($chunk);
            $remaining -= strlen($chunk);
        }
    } else {
        while ($remaining > 0 && !feof($handle)) {
            $chunk = fread($handle, min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($handle);
    }
    exit;
}

function list_requests_for_user(): array
{
    $pdo = get_db();
    $user = current_user();

    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->query(
            'SELECT r.*, u.first_name AS requester_first_name, u.last_name AS requester_last_name
             FROM requests r
             LEFT JOIN users u ON u.id = r.user_id
             ORDER BY r.updated_at DESC'
        );
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare('SELECT * FROM requests WHERE user_id = ? ORDER BY updated_at DESC');
    $stmt->execute([(int) $user['id']]);
    return $stmt->fetchAll();
}

function file_manager_path(string $relativePath): string
{
    $root = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'file-manager';
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('Unable to prepare private file-manager storage.');
    }

    if (private_storage_is_database()) {
        $current = $root;
        $relativePath = str_replace('\\', '/', $relativePath);
        foreach ($relativePath === '' ? [] : explode('/', $relativePath) as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || !preg_match('/^[A-Za-z0-9 _.-]{1,80}$/D', $segment)
            ) {
                throw new RuntimeException('The requested folder path is invalid.');
            }
            $current .= DIRECTORY_SEPARATOR . $segment;
            if (!is_dir($current)) {
                throw new RuntimeException('The requested folder was not found.');
            }
        }

        return $current;
    }

    $resolvedPrivateRoot = realpath(APP_PRIVATE_ROOT);
    $resolvedRoot = realpath($root);
    if (
        $resolvedPrivateRoot === false
        || $resolvedRoot === false
        || is_link($root)
        || strcasecmp($resolvedRoot, $resolvedPrivateRoot . DIRECTORY_SEPARATOR . 'file-manager') !== 0
    ) {
        throw new RuntimeException('Unable to access private file-manager storage.');
    }

    $current = $resolvedRoot;
    $relativePath = str_replace('\\', '/', $relativePath);
    foreach ($relativePath === '' ? [] : explode('/', $relativePath) as $segment) {
        if (
            $segment === ''
            || $segment === '.'
            || $segment === '..'
            || !preg_match('/^[A-Za-z0-9 _.-]{1,80}$/D', $segment)
        ) {
            throw new RuntimeException('The requested folder path is invalid.');
        }
        $current .= DIRECTORY_SEPARATOR . $segment;
    }

    $resolvedPath = realpath($current);
    if (
        $resolvedPath === false
        || !is_dir($resolvedPath)
        || (
            strcasecmp($resolvedPath, $resolvedRoot) !== 0
            && strpos(strtolower($resolvedPath), strtolower($resolvedRoot . DIRECTORY_SEPARATOR)) !== 0
        )
    ) {
        throw new RuntimeException('The requested folder was not found.');
    }

    return $resolvedPath;
}

function file_manager_redirect(string $relativePath): void
{
    $location = (APP_BASE_URL !== '' ? APP_BASE_URL : '')
        . app_base_path()
        . '/index.php?page=file-manager&path='
        . rawurlencode($relativePath);
    header('Location: ' . $location);
    exit;
}

function render_shell(string $title, string $content, string $activePage = 'dashboard'): void
{
    $user = current_user();
    $unreadMessages = $user ? get_unread_message_count(false) : 0;
    $unreadHelpCenterMessages = $user && in_array($user['role'] ?? '', ['student', 'tf_student'], true)
        ? get_unread_message_count(true)
        : 0;
    $incomingFriendRequests = $user && in_array($user['role'] ?? '', ['student', 'tf_student'], true)
        ? get_incoming_friend_request_count((int) $user['id'])
        : 0;
    $moderationWarningAccounts = 0;
    if ($user && ($user['role'] ?? '') === 'admin') {
        $moderationWarningAccounts = (int) get_db()->query(
            'SELECT COUNT(*) FROM tf_student_moderation WHERE warning_count > 0'
        )->fetchColumn();
    }
    $flash = get_flash();
    $updatedContent = preg_replace_callback(
        '/(href|src)="\/IT_support\//',
        static function (array $matches): string {
            return $matches[1] . '="' . app_base_path() . '/';
        },
        $content
    );
    if ($updatedContent === null) {
        throw new RuntimeException('Unable to build application asset and navigation URLs.');
    }
    $content = $updatedContent;

    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    if (strpos($scriptName, '/') !== 0 || strpos($scriptName, "\r") !== false || strpos($scriptName, "\n") !== false) {
        $scriptName = '/index.php';
    }
    $appBasePath = app_base_path();
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta http-equiv="Content-Security-Policy" content="default-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data:; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; connect-src 'self' https://cdn.jsdelivr.net;">
        <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></title>
        <link rel="icon" href="<?= htmlspecialchars($appBasePath . '/favicon.ico?v=' . (int) filemtime(APP_ROOT . '/favicon.ico'), ENT_QUOTES, 'UTF-8'); ?>" sizes="any">
        <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars($appBasePath . '/assets/images/favicon-32.png?v=' . (int) filemtime(APP_ROOT . '/assets/images/favicon-32.png'), ENT_QUOTES, 'UTF-8'); ?>">
        <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars($appBasePath . '/assets/images/favicon-180.png?v=' . (int) filemtime(APP_ROOT . '/assets/images/favicon-180.png'), ENT_QUOTES, 'UTF-8'); ?>">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
        <link rel="stylesheet" href="<?= htmlspecialchars($appBasePath . '/assets/css/style.css?v=' . (int) filemtime(APP_ROOT . '/assets/css/style.css'), ENT_QUOTES, 'UTF-8'); ?>">
    </head>
    <body data-theme="dark" data-user-id="<?= (int) ($user['id'] ?? 0); ?>" data-user-role="<?= htmlspecialchars((string) ($user['role'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-app-base="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="app-shell">
            <?php if ($user): ?>
                <aside class="sidebar">
                    <div class="brand-row">
                        <div class="brand-mark">D</div>
                        <div>
                            <div class="brand-name">DevConnect</div>
                            <small>Student Portal</small>
                        </div>
                    </div>

                    <nav class="nav-menu">
                        <a class="nav-link <?= $activePage === 'dashboard' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=dashboard', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-grid-1x2-fill"></i> Dashboard</a>
                        <a class="nav-link <?= $activePage === 'messages' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=messages', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-chat-dots-fill"></i> Messages<?php if ($unreadMessages > 0): ?><span class="message-unread-badge" aria-label="<?= $unreadMessages; ?> unread messages"><?= $unreadMessages > 9 ? '9+' : $unreadMessages; ?></span><?php endif; ?></a>
                        <?php if (($user['role'] ?? '') !== 'admin'): ?>
                            <a class="nav-link <?= $activePage === 'help-center' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=help-center', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-life-preserver"></i> Help Center<?php if ($unreadHelpCenterMessages > 0): ?><span class="message-unread-badge" aria-label="<?= $unreadHelpCenterMessages; ?> unread help center messages"><?= $unreadHelpCenterMessages > 9 ? '9+' : $unreadHelpCenterMessages; ?></span><?php endif; ?></a>
                            <a class="nav-link <?= $activePage === 'friends' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=friends', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-people-fill"></i> Friends<?php if ($incomingFriendRequests > 0): ?><span class="message-unread-badge" aria-label="<?= $incomingFriendRequests; ?> friend requests"><?= $incomingFriendRequests > 9 ? '9+' : $incomingFriendRequests; ?></span><?php endif; ?></a>
                            <a class="nav-link <?= $activePage === 'talents' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=talents', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-stars"></i> <?= ($user['role'] ?? '') === 'tf_student' ? 'Talent posts' : 'Discover TF-students' ?></a>
                            <?php if (($user['role'] ?? '') === 'student' || ($user['approval_status'] ?? '') === 'approved'): ?>
                                <a class="nav-link <?= $activePage === 'community' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=community', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-chat-square-heart-fill"></i> Community</a>
                            <?php endif; ?>
                        <?php endif; ?>
                        <a class="nav-link <?= $activePage === 'requests' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=requests', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-list-task"></i> My System Requests</a>
                        <a class="nav-link <?= $activePage === 'profile' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=profile', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-person-circle"></i> Profile</a>
                        <?php if (($user['role'] ?? '') === 'admin'): ?>
                            <a class="nav-link <?= $activePage === 'admin' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=admin', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-shield-lock"></i> Admin</a>
                            <a class="nav-link <?= $activePage === 'moderation' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=moderation', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-exclamation-triangle"></i> Posting warnings<?php if ($moderationWarningAccounts > 0): ?><span class="message-unread-badge" aria-label="<?= $moderationWarningAccounts; ?> TF-students with warnings"><?= $moderationWarningAccounts > 9 ? '9+' : $moderationWarningAccounts; ?></span><?php endif; ?></a>
                            <a class="nav-link <?= $activePage === 'community-moderation' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=community-moderation', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-shield-check"></i> Community reports</a>
                            <a class="nav-link <?= $activePage === 'file-manager' ? 'active' : '' ?>" href="<?= htmlspecialchars($appBasePath . '/index.php?page=file-manager', ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-folder2-open"></i> File manager</a>
                        <?php endif; ?>
                    </nav>

                    <div class="sidebar-card">
                        <a class="sidebar-profile-link" href="<?= htmlspecialchars($appBasePath . '/index.php?page=profile', ENT_QUOTES, 'UTF-8'); ?>" aria-label="Open your profile">
                            <?php if (!empty($user['profile_photo_path']) && !empty($user['profile_photo_mime'])): ?>
                                <img class="sidebar-profile-photo" src="<?= htmlspecialchars($appBasePath . '/index.php?' . http_build_query(['page' => 'profile-photo', 'user_id' => (int) $user['id']]), ENT_QUOTES, 'UTF-8'); ?>" alt="">
                            <?php else: ?>
                                <span class="sidebar-profile-photo sidebar-profile-fallback"><?= htmlspecialchars(strtoupper(substr((string) $user['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="sidebar-account-info">
                            <div class="small-label">Account</div>
                            <a class="sidebar-profile-name" href="<?= htmlspecialchars($appBasePath . '/index.php?page=profile', ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($user['first_name'] . ' ' . $user['last_name'], ENT_QUOTES, 'UTF-8'); ?></a>
                            <div class="text-muted"><?= htmlspecialchars(display_role($user['role']), ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                </aside>
            <?php endif; ?>

            <main class="main-panel">
                <?php if ($user): ?>
                    <header class="topbar">
                        <div>
                            <div class="topbar-label">Operations Center</div>
                            <h3><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h3>
                        </div>
                        <div class="topbar-actions">
                            <button class="theme-toggle" type="button" aria-label="Toggle theme"><i class="bi bi-moon-stars"></i></button>
                        </div>
                    </header>
                <?php endif; ?>

                <div class="page-content page-<?= htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if ($flash): ?>
                        <div class="alert alert-<?= htmlspecialchars($flash['type'], ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="alert">
                            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <?php if (($user['role'] ?? '') === 'tf_student' && ($user['approval_status'] ?? 'pending') !== 'approved'): ?>
                        <div class="alert alert-<?= ($user['approval_status'] ?? '') === 'rejected' ? 'danger' : 'warning'; ?>" role="status">
                            <?= ($user['approval_status'] ?? '') === 'rejected'
                                ? 'Your TF-student account was not approved. Please contact an administrator for more information.'
                                : 'Your TF-student account is awaiting administrator approval. Read the posting rules on this Talent posts page; payment and posting unlock after approval.'; ?>
                            <?php if (($user['approval_status'] ?? '') === 'pending'): ?>
                                <a class="alert-link ms-1" href="#posting-rules">Go to posting rules</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?= $content; ?>
                </div>
            </main>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
        <script src="<?= htmlspecialchars($appBasePath . '/assets/js/app.js?v=' . (int) filemtime(APP_ROOT . '/assets/js/app.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    </body>
    </html>
    <?php
}

$page = $_GET['page'] ?? (is_logged_in() ? 'dashboard' : 'home');
if ($page === 'community-image') {
    $imageViewer = current_user();
    if (!$imageViewer || !in_array($imageViewer['role'] ?? '', ['student', 'tf_student', 'admin'], true)) {
        require_login();
    }
    if (($imageViewer['role'] ?? '') !== 'admin') {
        community_member();
    }
    $postId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$postId || $postId < 1) {
        http_response_code(404);
        exit('Image not found.');
    }

    $imageQuery = get_db()->prepare(
        'SELECT image_path, image_mime FROM community_posts
         WHERE id = ? AND is_removed = 0 AND (visibility = ? OR user_id = ?) LIMIT 1'
    );
    $imageQuery->execute([$postId, 'public', (int) $imageViewer['id']]);
    $image = $imageQuery->fetch();
    if (!$image || empty($image['image_path']) || empty($image['image_mime'])) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('community-attachments', (string) $image['image_path'], (string) $image['image_mime']);
}
if ($page === 'community-video') {
    $videoViewer = current_user();
    if (!$videoViewer || !in_array($videoViewer['role'] ?? '', ['student', 'tf_student', 'admin'], true)) {
        require_login();
    }
    if (($videoViewer['role'] ?? '') !== 'admin') {
        community_member();
    }
    $postId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$postId || $postId < 1) {
        http_response_code(404);
        exit('Video not found.');
    }
    $videoQuery = get_db()->prepare(
        'SELECT video_path, video_mime FROM community_posts
         WHERE id = ? AND is_removed = 0 AND (visibility = ? OR user_id = ?) LIMIT 1'
    );
    $videoQuery->execute([$postId, 'public', (int) $videoViewer['id']]);
    $video = $videoQuery->fetch();
    if (!$video || empty($video['video_path']) || empty($video['video_mime'])) {
        http_response_code(404);
        exit('Video not found.');
    }
    output_private_video('community-attachments', (string) $video['video_path'], (string) $video['video_mime']);
}
if ($page === 'community-avatar') {
    $avatarViewer = current_user();
    if (!$avatarViewer || !in_array($avatarViewer['role'] ?? '', ['student', 'tf_student', 'admin'], true)) {
        require_login();
    }
    if (($avatarViewer['role'] ?? '') !== 'admin') {
        community_member();
    }
    $postId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$postId || $postId < 1) {
        http_response_code(404);
        exit('Avatar not found.');
    }
    $avatarQuery = get_db()->prepare(
        'SELECT cp.anonymous_avatar_path, cp.anonymous_avatar_mime
         FROM community_posts p
         JOIN community_profiles cp ON cp.user_id = p.user_id
         WHERE p.id = ? AND p.is_anonymous = 1 AND p.is_removed = 0
           AND (p.visibility = ? OR p.user_id = ?) LIMIT 1'
    );
    $avatarQuery->execute([$postId, 'public', (int) $avatarViewer['id']]);
    $avatar = $avatarQuery->fetch();
    if (!$avatar || empty($avatar['anonymous_avatar_path']) || empty($avatar['anonymous_avatar_mime'])) {
        http_response_code(404);
        exit('Avatar not found.');
    }
    output_private_image(
        'community-anonymous-avatars',
        (string) $avatar['anonymous_avatar_path'],
        (string) $avatar['anonymous_avatar_mime']
    );
}
if ($page === 'community-own-avatar') {
    community_member();
    $user = current_user();
    $avatarQuery = get_db()->prepare(
        'SELECT anonymous_avatar_path, anonymous_avatar_mime FROM community_profiles WHERE user_id = ? LIMIT 1'
    );
    $avatarQuery->execute([(int) $user['id']]);
    $avatar = $avatarQuery->fetch();
    if (!$avatar || empty($avatar['anonymous_avatar_path']) || empty($avatar['anonymous_avatar_mime'])) {
        http_response_code(404);
        exit('Avatar not found.');
    }
    output_private_image(
        'community-anonymous-avatars',
        (string) $avatar['anonymous_avatar_path'],
        (string) $avatar['anonymous_avatar_mime']
    );
}
if ($page === 'tf-payment-proof') {
    require_admin();
    $userId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
    if (!$userId || $userId < 1) {
        http_response_code(404);
        exit('Image not found.');
    }

    $proofQuery = get_db()->prepare('SELECT proof_path, proof_mime FROM tf_student_payments WHERE user_id = ? LIMIT 1');
    $proofQuery->execute([$userId]);
    $proof = $proofQuery->fetch();
    if (!$proof) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('tf-student-payment-proofs', (string) $proof['proof_path'], (string) $proof['proof_mime']);
}
if ($page === 'tf-profile-photo') {
    require_login();
    $profileUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
        ? (int) $_GET['user_id']
        : 0;
    if ($profileUserId < 1) {
        http_response_code(404);
        exit('Image not found.');
    }

    $profilePhotoQuery = get_db()->prepare(
        "SELECT profile_photo_path, profile_photo_mime
         FROM users
         WHERE id = ? AND role = 'tf_student' AND approval_status = 'approved'
         LIMIT 1"
    );
    $profilePhotoQuery->execute([$profileUserId]);
    $profilePhoto = $profilePhotoQuery->fetch();
    if (!$profilePhoto || empty($profilePhoto['profile_photo_path']) || empty($profilePhoto['profile_photo_mime'])) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('tf-student-profile-photos', (string) $profilePhoto['profile_photo_path'], (string) $profilePhoto['profile_photo_mime'], true);
}
if ($page === 'student-profile-photo') {
    require_login();
    $profileUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
        ? (int) $_GET['user_id']
        : 0;
    if ($profileUserId < 1) {
        http_response_code(404);
        exit('Image not found.');
    }

    $profilePhotoQuery = get_db()->prepare(
        "SELECT profile_photo_path, profile_photo_mime
         FROM users
         WHERE id = ?
           AND (role = 'student' OR (role = 'tf_student' AND approval_status = 'approved'))
         LIMIT 1"
    );
    $profilePhotoQuery->execute([$profileUserId]);
    $profilePhoto = $profilePhotoQuery->fetch();
    if (!$profilePhoto || empty($profilePhoto['profile_photo_path']) || empty($profilePhoto['profile_photo_mime'])) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('tf-student-profile-photos', (string) $profilePhoto['profile_photo_path'], (string) $profilePhoto['profile_photo_mime'], true);
}
if ($page === 'student-cover-photo') {
    require_login();
    $viewer = current_user();
    $profileUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
        ? (int) $_GET['user_id']
        : 0;
    if ($profileUserId < 1 || !$viewer) {
        http_response_code(404);
        exit('Image not found.');
    }

    $coverQuery = get_db()->prepare(
        "SELECT role, approval_status, cover_photo_path, cover_photo_mime
         FROM users
         WHERE id = ? AND role IN ('student', 'tf_student')
         LIMIT 1"
    );
    $coverQuery->execute([$profileUserId]);
    $cover = $coverQuery->fetch();
    if (
        !$cover
        || (
            $cover['role'] === 'tf_student'
            && $cover['approval_status'] !== 'approved'
            && $profileUserId !== (int) $viewer['id']
        )
        || empty($cover['cover_photo_path'])
        || empty($cover['cover_photo_mime'])
    ) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('student-cover-photos', (string) $cover['cover_photo_path'], (string) $cover['cover_photo_mime']);
}
if ($page === 'profile-photo') {
    require_login();
    $user = current_user();
    if (!$user) {
        http_response_code(404);
        exit('Image not found.');
    }

    $targetUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
        ? (int) $_GET['user_id']
        : (int) $user['id'];
    if ($targetUserId < 1) {
        http_response_code(404);
        exit('Image not found.');
    }

    $pdo = get_db();
    $canViewOtherProfile = $targetUserId === (int) $user['id'];
    if (!$canViewOtherProfile) {
        $relationship = $pdo->prepare(
            "SELECT 1
             FROM conversations
             WHERE (user_id = ? AND admin_id = ?)
                OR (user_id = ? AND admin_id = ?)
             LIMIT 1"
        );
        $relationship->execute([
            (int) $user['id'],
            $targetUserId,
            $targetUserId,
            (int) $user['id'],
        ]);
        $canViewOtherProfile = (bool) $relationship->fetchColumn();
    }
    if (!$canViewOtherProfile) {
        http_response_code(403);
        exit('You do not have permission to view this profile photo.');
    }

    $profilePhotoQuery = $pdo->prepare(
        'SELECT profile_photo_path, profile_photo_mime FROM users WHERE id = ? LIMIT 1'
    );
    $profilePhotoQuery->execute([$targetUserId]);
    $profilePhoto = $profilePhotoQuery->fetch();
    if (!$profilePhoto || empty($profilePhoto['profile_photo_path']) || empty($profilePhoto['profile_photo_mime'])) {
        http_response_code(404);
        exit('Image not found.');
    }
    output_private_image('tf-student-profile-photos', (string) $profilePhoto['profile_photo_path'], (string) $profilePhoto['profile_photo_mime'], true);
}
if ($page === 'tf-payment-qr') {
    require_login();
    $user = current_user();
    if (
        ($user['role'] ?? '') !== 'admin'
        && ($user['role'] ?? '') !== 'tf_student'
    ) {
        http_response_code(403);
        exit('You do not have permission to view this image.');
    }

    $qrQuery = get_db()->query('SELECT qr_path, qr_mime FROM tf_payment_settings WHERE id = 1 LIMIT 1');
    $qr = $qrQuery->fetch();
    if ($qr && !empty($qr['qr_path']) && !empty($qr['qr_mime'])) {
        output_private_image('tf-student-payment-qr', (string) $qr['qr_path'], (string) $qr['qr_mime']);
    }

    $defaultQrPath = APP_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'gcash-payment-qr.jpg';
    if (!is_file($defaultQrPath)) {
        http_response_code(404);
        exit('Image not found.');
    }
    header('Content-Type: image/jpeg');
    header('Content-Disposition: inline');
    header('Content-Length: ' . (string) filesize($defaultQrPath));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($defaultQrPath);
    exit;
}
if ($page === 'attachment') {
    require_login();
    $user = current_user();
    $messageId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$messageId || $messageId < 1) {
        http_response_code(404);
        exit('Attachment not found.');
    }

    $pdo = get_db();
    if ($user['role'] === 'admin') {
        $stmt = $pdo->prepare('SELECT m.attachment_name, m.attachment_path FROM messages m WHERE m.id = ? LIMIT 1');
        $stmt->execute([$messageId]);
    } elseif ($user['role'] === 'tf_student') {
        $stmt = $pdo->prepare(
            "SELECT m.attachment_name, m.attachment_path
             FROM messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             WHERE m.id = ? AND (c.admin_id = ? OR (c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin')))
             LIMIT 1"
        );
        $stmt->execute([$messageId, (int) $user['id'], (int) $user['id']]);
    } else {
        $stmt = $pdo->prepare('SELECT m.attachment_name, m.attachment_path FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? AND c.user_id = ? LIMIT 1');
        $stmt->execute([$messageId, (int) $user['id']]);
    }
    $attachment = $stmt->fetch();
    $storedPath = (string) ($attachment['attachment_path'] ?? '');

    if ($storedPath === '') {
        http_response_code(404);
        exit('Attachment not found.');
    }

    if (strpos($storedPath, '/IT_support/uploads/') === 0) {
        $fileName = basename($storedPath);
        if (!preg_match('/^upload_[A-Za-z0-9_.-]+$/D', $fileName)) {
            http_response_code(404);
            exit('Attachment not found.');
        }
        $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'legacy-uploads';
    } else {
        $fileName = basename($storedPath);
        if (!preg_match('/^[a-f0-9]{64}\.bin$/D', $fileName)) {
            http_response_code(404);
            exit('Attachment not found.');
        }
        $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'uploads';
    }

    $resolvedFile = private_storage_resolve_file($uploadDirectory, $fileName);
    if ($resolvedFile === false) {
        http_response_code(404);
        exit('Attachment not found.');
    }

    $downloadName = (string) ($attachment['attachment_name'] ?? 'download');
    $downloadName = preg_replace('/[\x00-\x1F\x7F"\\\\\/]/', '_', $downloadName) ?: 'download';
    $mimeType = detect_file_mime_type($resolvedFile) ?: 'application/octet-stream';
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('Content-Length: ' . (string) filesize($resolvedFile));
    header('Cache-Control: private, no-store');
    readfile($resolvedFile);
    exit;
}

if ($page === 'file-manager' && isset($_GET['download'])) {
    require_admin();
    try {
        $relativePath = !isset($_GET['path']) || is_string($_GET['path']) ? (string) ($_GET['path'] ?? '') : "\0";
        $directory = file_manager_path($relativePath);
        $fileName = is_string($_GET['download']) ? $_GET['download'] : '';
        if (
            $fileName === ''
            || $fileName[0] === '.'
            || basename($fileName) !== $fileName
            || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $fileName)
        ) {
            throw new RuntimeException('The requested file was not found.');
        }

        $resolvedFile = private_storage_resolve_file($directory, $fileName);
        if ($resolvedFile === false) {
            throw new RuntimeException('The requested file was not found.');
        }

        $downloadName = preg_replace('/[\x00-\x1F\x7F"\\\\\/]/', '_', $fileName) ?: 'download';
        $mimeType = detect_file_mime_type($resolvedFile) ?: 'application/octet-stream';
        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        header('Content-Length: ' . (string) filesize($resolvedFile));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($resolvedFile);
        exit;
    } catch (RuntimeException $exception) {
        http_response_code(404);
        exit(htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
}

if (isset($_GET['ajax']) && in_array($page, ['messages', 'help-center'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    $user = current_user();
    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    if ($page === 'help-center' && !in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $conversationId = (int) ($_GET['conversation_id'] ?? 0);
    $conversations = get_conversation_list($page === 'help-center');
    if ($conversationId > 0) {
        $authorizedConversation = false;
        foreach ($conversations as $conversation) {
            if ((int) $conversation['id'] === $conversationId) {
                $authorizedConversation = true;
                break;
            }
        }
        if (!$authorizedConversation) {
            http_response_code(404);
            echo json_encode(['error' => 'Conversation not found']);
            exit;
        }
    }
    if ($conversationId > 0) {
        mark_conversation_messages_read($conversationId, $user);
    }
    $messages = $conversationId > 0 ? get_conversation_messages($conversationId) : [];
    $unreadMessages = get_unread_message_count(false);
    $unreadHelpCenterMessages = in_array($user['role'] ?? '', ['student', 'tf_student'], true)
        ? get_unread_message_count(true)
        : 0;
    $latestUnread = $unreadMessages + $unreadHelpCenterMessages > 0
        ? get_latest_unread_conversation_route($user)
        : ['id' => 0, 'page' => 'messages'];
    echo json_encode([
        'messages' => $messages,
        'unread_count' => $unreadMessages + $unreadHelpCenterMessages,
        'messages_unread_count' => $unreadMessages,
        'help_center_unread_count' => $unreadHelpCenterMessages,
        'latest_unread_conversation_id' => $latestUnread['id'],
        'latest_unread_page' => $latestUnread['page'],
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        verify_csrf($_POST['csrf_token'] ?? '');

        switch ($action) {
            case 'community_save_settings':
            case 'community_set_relation':
            case 'community_remove_relation':
            case 'community_create_post':
            case 'community_edit_post':
            case 'community_delete_post':
            case 'community_add_comment':
            case 'community_edit_comment':
            case 'community_delete_comment':
            case 'community_toggle_reaction':
            case 'community_toggle_comment_reaction':
            case 'community_report':
            case 'community_authorize_identity':
            case 'community_moderate_remove':
            case 'community_suspend_user':
            case 'community_restore_user':
                handle_community_action((string) $action);
                break;

            case 'logout':
                $_SESSION = [];
                if (ini_get('session.use_cookies')) {
                    $cookieParams = session_get_cookie_params();
                    setcookie(session_name(), '', [
                        'expires' => time() - 42000,
                        'path' => $cookieParams['path'],
                        'domain' => $cookieParams['domain'],
                        'secure' => $cookieParams['secure'],
                        'httponly' => $cookieParams['httponly'],
                        'samesite' => $cookieParams['samesite'] ?? 'Lax',
                    ]);
                }
                session_destroy();
                redirect('login');
                break;

            case 'login':
                if (rate_limit_exceeded('login', 5, 60)) {
                    record_security_alert('login_rate_limit', 'Login requests exceeded the allowed rate.');
                    throw new RuntimeException('Too many login attempts. Please wait before trying again.');
                }

                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');

                $pdo = get_db();
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $user = $stmt->fetch();

                if (
                    $user
                    && in_array($user['role'], ['student', 'tf_student', 'admin'], true)
                    && !(in_array($user['role'], ['student', 'tf_student'], true) && ($user['approval_status'] ?? '') === 'suspended')
                    && password_verify($password, $user['password_hash'])
                ) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $user['id'];
                    $_SESSION['role'] = $user['role'];
                    $pdo->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?')->execute([$user['id']]);
                    log_audit((int) $user['id'], 'login', 'Successful login');
                    flash('success', 'Welcome back, ' . htmlspecialchars($user['first_name'], ENT_QUOTES, 'UTF-8') . '!');
                    redirect('dashboard');
                }

                if (rate_limit_exceeded('failed_login_alert', 3, 300)) {
                    record_security_alert('repeated_failed_login', 'Repeated login attempts failed from this IP address.');
                }
                flash('danger', 'Invalid credentials. Please check your email and password.');
                redirect('login');
                break;

            case 'register':
                if (rate_limit_exceeded('register', 3, 300)) {
                    throw new RuntimeException('Too many registration attempts.');
                }

                $firstName = trim((string) ($_POST['first_name'] ?? ''));
                $lastName = trim((string) ($_POST['last_name'] ?? ''));
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                $role = (string) ($_POST['role'] ?? '');
                $collegeDepartment = (string) ($_POST['college_department'] ?? '');

                if ($password !== $confirmPassword || strlen($password) < 12) {
                    throw new RuntimeException('Passwords must match and be at least 12 characters long.');
                }
                if (!in_array($role, ['student', 'tf_student'], true)) {
                    throw new RuntimeException('Choose either Student or TF-student as your account type.');
                }
                if (!array_key_exists($collegeDepartment, college_department_options())) {
                    throw new RuntimeException('Choose your college or department.');
                }
                if (
                    $firstName === ''
                    || $lastName === ''
                    || strlen($firstName) > 120
                    || strlen($lastName) > 120
                    || strlen($email) > 255
                    || !filter_var($email, FILTER_VALIDATE_EMAIL)
                ) {
                    throw new RuntimeException('Enter a valid email address and names no longer than 120 characters.');
                }

                $pdo = get_db();
                $existing = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $existing->execute([$email]);
                if ($existing->fetch()) {
                    throw new RuntimeException('An account with that email already exists.');
                }

                $approvalStatus = $role === 'tf_student' ? 'pending' : 'approved';
                $profilePhoto = null;
                if (isset($_FILES['profile_photo']) && is_array($_FILES['profile_photo']) && (int) ($_FILES['profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $profilePhoto = store_private_image_upload('profile_photo', 'tf-student-profile-photos');
                }

                try {
                    $stmt = $pdo->prepare(
                        'INSERT INTO users (role, first_name, last_name, email, password_hash, email_verified, approval_status, college_department, verification_token, profile_photo_path, profile_photo_mime) VALUES (?, ?, ?, ?, ?, 1, ?, ?, NULL, ?, ?)'
                    );
                    $stmt->execute([
                        $role,
                        $firstName,
                        $lastName,
                        $email,
                        hash_password($password),
                        $approvalStatus,
                        $collegeDepartment,
                        $profilePhoto['path'] ?? null,
                        $profilePhoto['mime'] ?? null,
                    ]);
                } catch (Throwable $exception) {
                    if ($profilePhoto !== null) {
                        $savedPhoto = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-profile-photos' . DIRECTORY_SEPARATOR . $profilePhoto['path'];
                        if (is_file($savedPhoto) && !unlink($savedPhoto)) {
                            error_log('Unable to remove an unlinked TF-student profile photo.');
                        }
                    }
                    throw $exception;
                }

                $user = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $user->execute([$email]);
                $createdUser = $user->fetch();

                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $createdUser['id'];
                $_SESSION['role'] = $createdUser['role'];
                log_audit((int) $createdUser['id'], 'register', 'New ' . $role . ' account created');
                flash(
                    $approvalStatus === 'pending' ? 'warning' : 'success',
                    $approvalStatus === 'pending'
                        ? 'Registration received. An administrator must approve your TF-student account. After approval, accept the posting rules and submit your one-time ₱20 GCash payment proof.'
                        : 'Registration successful. Your new DevConnect workspace is ready.'
                );
                redirect('dashboard');
                break;

            case 'create_post':
                require_login();
                $user = current_user();
                if (($user['role'] ?? '') !== 'tf_student') {
                    throw new RuntimeException('Only TF-students can publish talent posts.');
                }
                if (($user['approval_status'] ?? 'pending') !== 'approved') {
                    throw new RuntimeException('Your TF-student account must be approved by an administrator before you can publish talent posts.');
                }

                $pdo = get_db();
                $warningCount = get_tf_student_warning_count($pdo, (int) $user['id']);
                if ($warningCount >= 3) {
                    log_audit((int) $user['id'], 'content_moderation_post_lock', 'Attempted to publish while the three-warning posting lock was active');
                    throw new RuntimeException('Posting is locked after 3 content warnings. You can still message the admin to request a review.');
                }
                $rules = $pdo->prepare('SELECT rules_version FROM tf_student_rules WHERE user_id = ? LIMIT 1');
                $rules->execute([(int) $user['id']]);
                if ((int) $rules->fetchColumn() !== 1) {
                    throw new RuntimeException('Read and accept the community posting rules before you publish.');
                }
                $payment = $pdo->prepare("SELECT status FROM tf_student_payments WHERE user_id = ? AND status = 'approved' LIMIT 1");
                $payment->execute([(int) $user['id']]);
                if (!$payment->fetchColumn()) {
                    throw new RuntimeException('Your one-time ₱20 payment must be verified by an administrator before you can publish.');
                }

                $title = trim((string) ($_POST['title'] ?? ''));
                $description = trim((string) ($_POST['description'] ?? ''));
                if ($title === '' || strlen($title) > 160 || $description === '' || strlen($description) > 5000) {
                    throw new RuntimeException('Add a post title (up to 160 characters) and description (up to 5,000 characters).');
                }

                $moderationReason = detect_prohibited_talent_content($title, $description);
                if ($moderationReason !== null) {
                    $warningCount = increment_tf_student_warning_count($pdo, (int) $user['id']);
                    log_audit(
                        (int) $user['id'],
                        'content_moderation_block',
                        'Warning ' . $warningCount . '/3: blocked a TF-student post matching moderation rule ' . $moderationReason
                    );
                    $adminId = admin_user_id();
                    if ($adminId !== null) {
                        create_notification(
                            $adminId,
                            $user['first_name'] . ' ' . $user['last_name'] . ' received content warning ' . $warningCount . ' of 3. Review Posting warnings in Admin.'
                        );
                    }
                    flash(
                        'danger',
                        $warningCount >= 3
                            ? 'Hindi nailathala ang post. Ito ang iyong ikatlong warning, kaya naka-lock na ang posting access. Maaari ka pa ring mag-message sa admin para humiling ng review.'
                            : 'Hindi nailathala ang post dahil posibleng lumalabag ito sa rules laban sa sexual content o ilegal na pagbebenta. Warning ' . $warningCount . ' of 3. Pakibago ang post bago subukan muli.'
                    );
                    redirect('talents');
                }

                $stmt = $pdo->prepare('INSERT INTO talent_posts (user_id, title, description) VALUES (?, ?, ?)');
                $stmt->execute([(int) $user['id'], $title, $description]);
                log_audit((int) $user['id'], 'create_talent_post', 'Published talent post: ' . $title);
                flash('success', 'Your talent post is now visible to students.');
                redirect('talents');
                break;

            case 'toggle_post_reaction':
                require_login();
                $user = current_user();
                $postId = (int) ($_POST['post_id'] ?? 0);
                $reactionType = $_POST['reaction_type'] ?? '';
                $reactionTypes = talent_reaction_types();
                if ($postId < 1 || !is_string($reactionType) || !isset($reactionTypes[$reactionType])) {
                    throw new RuntimeException('That talent post could not be found.');
                }

                $pdo = get_db();
                get_interactable_talent_post($pdo, $postId);
                $existingReaction = $pdo->prepare('SELECT reaction_type FROM talent_post_reactions WHERE post_id = ? AND user_id = ? LIMIT 1');
                $existingReaction->execute([$postId, (int) $user['id']]);
                $currentReactionType = $existingReaction->fetchColumn();
                if ($currentReactionType === $reactionType) {
                    $removeReaction = $pdo->prepare('DELETE FROM talent_post_reactions WHERE post_id = ? AND user_id = ?');
                    $removeReaction->execute([$postId, (int) $user['id']]);
                    flash('success', 'Your reaction was removed.');
                } else {
                    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                        $saveReaction = $pdo->prepare(
                            'INSERT INTO talent_post_reactions (post_id, user_id, reaction_type) VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE reaction_type = VALUES(reaction_type), created_at = CURRENT_TIMESTAMP'
                        );
                    } else {
                        $saveReaction = $pdo->prepare(
                            'INSERT INTO talent_post_reactions (post_id, user_id, reaction_type) VALUES (?, ?, ?)
                             ON CONFLICT(post_id, user_id) DO UPDATE SET reaction_type = excluded.reaction_type, created_at = CURRENT_TIMESTAMP'
                        );
                    }
                    $saveReaction->execute([$postId, (int) $user['id'], $reactionType]);
                    flash('success', 'Your ' . $reactionTypes[$reactionType]['label'] . ' reaction was saved.');
                }
                redirect('talents');
                break;

            case 'add_post_comment':
                require_login();
                $user = current_user();
                $postId = (int) ($_POST['post_id'] ?? 0);
                $body = $_POST['body'] ?? '';
                $parentCommentId = (int) ($_POST['parent_comment_id'] ?? 0);
                if ($postId < 1 || $parentCommentId < 0 || !is_string($body)) {
                    throw new RuntimeException('Add a comment to a valid talent post.');
                }
                $body = trim($body);
                $characterCount = preg_match_all('/./us', $body, $commentCharacters);
                if ($body === '' || $characterCount === false || $characterCount > 2000) {
                    throw new RuntimeException('Comments must contain 1 to 2,000 characters.');
                }

                $pdo = get_db();
                get_interactable_talent_post($pdo, $postId);
                if ($parentCommentId > 0) {
                    $parentQuery = $pdo->prepare('SELECT id, parent_comment_id FROM talent_post_comments WHERE id = ? AND post_id = ? LIMIT 1');
                    $parentQuery->execute([$parentCommentId, $postId]);
                    $parentComment = $parentQuery->fetch();
                    if (!$parentComment) {
                        throw new RuntimeException('The comment you are replying to could not be found.');
                    }

                    $depth = 0;
                    while ($parentComment) {
                        $depth++;
                        if ($depth > 5) {
                            throw new RuntimeException('Replies can be nested up to 5 levels.');
                        }
                        $ancestorId = (int) ($parentComment['parent_comment_id'] ?? 0);
                        if ($ancestorId < 1) {
                            break;
                        }
                        $parentQuery->execute([$ancestorId, $postId]);
                        $parentComment = $parentQuery->fetch();
                        if (!$parentComment) {
                            throw new RuntimeException('The comment thread is no longer available.');
                        }
                    }
                }

                $addComment = $pdo->prepare('INSERT INTO talent_post_comments (post_id, user_id, parent_comment_id, body) VALUES (?, ?, ?, ?)');
                $addComment->execute([$postId, (int) $user['id'], $parentCommentId > 0 ? $parentCommentId : null, $body]);
                flash('success', $parentCommentId > 0 ? 'Your reply was added.' : 'Your comment was added.');
                redirect('talents');
                break;

            case 'accept_tf_student_rules':
                require_login();
                $user = current_user();
                $acceptedRules = $_POST['accept_rules'] ?? '';
                if (
                    ($user['role'] ?? '') !== 'tf_student'
                    || !is_string($acceptedRules)
                    || $acceptedRules !== '1'
                ) {
                    throw new RuntimeException('Only TF-students can accept the posting rules.');
                }

                $pdo = get_db();
                $existingRules = $pdo->prepare('SELECT user_id FROM tf_student_rules WHERE user_id = ? LIMIT 1');
                $existingRules->execute([(int) $user['id']]);
                if ($existingRules->fetchColumn()) {
                    $saveRules = $pdo->prepare('UPDATE tf_student_rules SET rules_version = 1, accepted_at = CURRENT_TIMESTAMP WHERE user_id = ?');
                    $saveRules->execute([(int) $user['id']]);
                } else {
                    $saveRules = $pdo->prepare('INSERT INTO tf_student_rules (user_id, rules_version) VALUES (?, 1)');
                    $saveRules->execute([(int) $user['id']]);
                }
                log_audit((int) $user['id'], 'accept_tf_student_posting_rules', 'Accepted community posting rules v1');
                flash('success', 'Rules accepted. Next, submit your one-time ₱20 payment proof.');
                redirect('talents');
                break;

            case 'submit_tf_student_payment':
                require_login();
                $user = current_user();
                if (
                    ($user['role'] ?? '') !== 'tf_student'
                    || ($user['approval_status'] ?? 'pending') !== 'approved'
                ) {
                    throw new RuntimeException('Only approved TF-students can submit a posting payment.');
                }

                $pdo = get_db();
                $rules = $pdo->prepare('SELECT rules_version FROM tf_student_rules WHERE user_id = ? LIMIT 1');
                $rules->execute([(int) $user['id']]);
                if ((int) $rules->fetchColumn() !== 1) {
                    throw new RuntimeException('Accept the community posting rules before submitting payment.');
                }
                $paymentSettings = $pdo->query('SELECT gcash_number, qr_path FROM tf_payment_settings WHERE id = 1 LIMIT 1')->fetch();
                if (!$paymentSettings || (empty($paymentSettings['gcash_number']) && empty($paymentSettings['qr_path']))) {
                    throw new RuntimeException('The administrator has not configured GCash payment details yet.');
                }
                $existingPayment = $pdo->prepare('SELECT status, proof_path FROM tf_student_payments WHERE user_id = ? LIMIT 1');
                $existingPayment->execute([(int) $user['id']]);
                $previousPayment = $existingPayment->fetch();
                if ($previousPayment && in_array($previousPayment['status'], ['pending', 'approved'], true)) {
                    throw new RuntimeException(
                        $previousPayment['status'] === 'approved'
                            ? 'Your one-time posting payment is already approved.'
                            : 'Your payment proof is waiting for admin review.'
                    );
                }

                $referenceInput = $_POST['reference_number'] ?? '';
                if (!is_string($referenceInput)) {
                    throw new RuntimeException('The GCash reference number is invalid.');
                }
                $referenceNumber = trim($referenceInput);
                if (strlen($referenceNumber) > 120) {
                    throw new RuntimeException('The GCash reference number must be 120 characters or fewer.');
                }
                $uploadedProof = store_private_image_upload('payment_proof', 'tf-student-payment-proofs');
                try {
                    if ($previousPayment) {
                        $savePayment = $pdo->prepare(
                            "UPDATE tf_student_payments
                             SET status = 'pending', reference_number = ?, proof_path = ?, proof_mime = ?, admin_note = NULL,
                                 submitted_at = CURRENT_TIMESTAMP, reviewed_at = NULL, reviewed_by = NULL
                             WHERE user_id = ? AND status = 'rejected'"
                        );
                        $savePayment->execute([
                            $referenceNumber !== '' ? $referenceNumber : null,
                            $uploadedProof['path'],
                            $uploadedProof['mime'],
                            (int) $user['id'],
                        ]);
                        if ($savePayment->rowCount() !== 1) {
                            throw new RuntimeException('Your payment status changed. Refresh the page and try again.');
                        }
                    } else {
                        $savePayment = $pdo->prepare(
                            "INSERT INTO tf_student_payments (user_id, status, reference_number, proof_path, proof_mime)
                             VALUES (?, 'pending', ?, ?, ?)"
                        );
                        $savePayment->execute([
                            (int) $user['id'],
                            $referenceNumber !== '' ? $referenceNumber : null,
                            $uploadedProof['path'],
                            $uploadedProof['mime'],
                        ]);
                    }
                } catch (Throwable $exception) {
                    $orphanedProof = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-proofs' . DIRECTORY_SEPARATOR . $uploadedProof['path'];
                    if (is_file($orphanedProof) && !unlink($orphanedProof)) {
                        error_log('Unable to remove an unlinked payment proof image.');
                    }
                    throw $exception;
                }
                if ($previousPayment && $previousPayment['proof_path'] !== $uploadedProof['path']) {
                    $oldProof = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-proofs' . DIRECTORY_SEPARATOR . $previousPayment['proof_path'];
                    if (is_file($oldProof) && !unlink($oldProof)) {
                        error_log('Unable to remove the replaced payment proof image.');
                    }
                }
                log_audit((int) $user['id'], 'submit_tf_student_payment', 'Submitted one-time ₱20 GCash payment proof');
                flash('success', 'Payment proof submitted. Posting will be enabled after an administrator verifies it.');
                redirect('talents');
                break;

            case 'delete_post':
                require_login();
                $user = current_user();
                $isAdmin = ($user['role'] ?? '') === 'admin';
                if (!$isAdmin && ($user['role'] ?? '') !== 'tf_student') {
                    throw new RuntimeException('Only the TF-student who wrote a post or an administrator can delete it.');
                }

                $postId = (int) ($_POST['post_id'] ?? 0);
                if ($postId < 1) {
                    throw new RuntimeException('That talent post could not be found.');
                }

                $returnPage = 'talents';
                if ($isAdmin) {
                    $returnPage = (string) ($_POST['return_page'] ?? 'admin');
                    if (!in_array($returnPage, ['admin', 'moderation'], true)) {
                        throw new RuntimeException('The moderation page could not be found.');
                    }
                }

                $pdo = get_db();
                $stmt = $pdo->prepare($isAdmin
                    ? 'DELETE FROM talent_posts WHERE id = ?'
                    : 'DELETE FROM talent_posts WHERE id = ? AND user_id = ?');
                $stmt->execute($isAdmin ? [$postId] : [$postId, (int) $user['id']]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('That talent post could not be found, or you do not have permission to delete it.');
                }

                log_audit((int) $user['id'], $isAdmin ? 'admin_delete_talent_post' : 'delete_talent_post', 'Deleted talent post #' . $postId);
                flash('success', 'Talent post deleted.');
                redirect($returnPage);
                break;

            case 'delete_blocked_post_attempts':
                require_admin();
                $targetUserId = (int) ($_POST['user_id'] ?? 0);
                if ($targetUserId < 1) {
                    throw new RuntimeException('Choose a valid TF-student account.');
                }

                $pdo = get_db();
                $pdo->beginTransaction();
                try {
                    $deleteAttempts = $pdo->prepare(
                        'DELETE FROM audit_logs WHERE user_id = ? AND action = ?'
                    );
                    $deleteAttempts->execute([$targetUserId, 'content_moderation_block']);
                    $deletedAttemptCount = $deleteAttempts->rowCount();
                    if ($deletedAttemptCount < 1) {
                        throw new RuntimeException('No blocked post attempts were found for that TF-student.');
                    }

                    log_audit(
                        (int) current_user()['id'],
                        'admin_delete_blocked_post_attempts',
                        'Cleared ' . $deletedAttemptCount . ' blocked post attempt log(s) for TF-student #' . $targetUserId
                    );
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                flash('success', 'Blocked post attempts cleared for TF-student #' . $targetUserId . '.');
                redirect('admin');
                break;

            case 'start_chat':
                require_login();
                $user = current_user();
                if (($user['role'] ?? '') !== 'student') {
                    throw new RuntimeException('Only student accounts can start a chat with a TF-student.');
                }

                $tfStudentId = (int) ($_POST['tf_student_id'] ?? 0);
                $pdo = get_db();
                $tfStudent = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'tf_student' AND approval_status = 'approved' LIMIT 1");
                $tfStudent->execute([$tfStudentId]);
                if (!$tfStudent->fetch()) {
                    throw new RuntimeException('That TF-student account was not found.');
                }

                $conversation = $pdo->prepare('SELECT id FROM conversations WHERE user_id = ? AND admin_id = ? LIMIT 1');
                $conversation->execute([(int) $user['id'], $tfStudentId]);
                $existingConversation = $conversation->fetch();
                if ($existingConversation) {
                    $conversationId = (int) $existingConversation['id'];
                } else {
                    $insertConversation = $pdo->prepare('INSERT INTO conversations (user_id, admin_id, title) VALUES (?, ?, ?)');
                    $insertConversation->execute([(int) $user['id'], $tfStudentId, 'Student and TF-student chat']);
                    $conversationId = (int) $pdo->lastInsertId();
                }

                redirect('messages', ['conversation_id' => $conversationId]);
                break;

            case 'start_payment_chat':
                require_login();
                $user = current_user();
                if (($user['role'] ?? '') !== 'tf_student') {
                    throw new RuntimeException('Only TF-students can start a payment-support conversation.');
                }

                $adminId = admin_user_id();
                if ($adminId === null) {
                    throw new RuntimeException('Messaging is unavailable because no administrator account has been configured.');
                }
                $pdo = get_db();
                $conversation = $pdo->prepare(
                    "SELECT id FROM conversations
                     WHERE user_id = ? AND admin_id = ? AND title = 'TF-student payment support'
                     LIMIT 1"
                );
                $conversation->execute([(int) $user['id'], $adminId]);
                $existingConversation = $conversation->fetch();
                if ($existingConversation) {
                    $conversationId = (int) $existingConversation['id'];
                } else {
                    $insertConversation = $pdo->prepare(
                        'INSERT INTO conversations (user_id, admin_id, title) VALUES (?, ?, ?)'
                    );
                    $insertConversation->execute([(int) $user['id'], $adminId, 'TF-student payment support']);
                    $conversationId = (int) $pdo->lastInsertId();
                }

                redirect('help-center', ['conversation_id' => $conversationId]);
                break;

            case 'start_moderation_chat':
                require_login();
                $user = current_user();
                if (($user['role'] ?? '') !== 'tf_student') {
                    throw new RuntimeException('Only TF-students can request a posting moderation review.');
                }

                $adminId = admin_user_id();
                if ($adminId === null) {
                    throw new RuntimeException('Messaging is unavailable because no administrator account has been configured.');
                }
                $pdo = get_db();
                $conversation = $pdo->prepare(
                    "SELECT id FROM conversations
                     WHERE user_id = ? AND admin_id = ? AND title = 'TF-student moderation review'
                     LIMIT 1"
                );
                $conversation->execute([(int) $user['id'], $adminId]);
                $existingConversation = $conversation->fetch();
                if ($existingConversation) {
                    $conversationId = (int) $existingConversation['id'];
                } else {
                    $insertConversation = $pdo->prepare(
                        'INSERT INTO conversations (user_id, admin_id, title) VALUES (?, ?, ?)'
                    );
                    $insertConversation->execute([(int) $user['id'], $adminId, 'TF-student moderation review']);
                    $conversationId = (int) $pdo->lastInsertId();
                }

                redirect('help-center', ['conversation_id' => $conversationId]);
                break;

            case 'start_report_chat':
                require_login();
                $user = current_user();
                if (!in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
                    throw new RuntimeException('Only student and TF-student accounts can report to an administrator.');
                }

                $adminId = admin_user_id();
                if ($adminId === null) {
                    throw new RuntimeException('Reporting is unavailable because no administrator account has been configured.');
                }

                $pdo = get_db();
                $conversation = $pdo->prepare(
                    "SELECT id FROM conversations
                     WHERE user_id = ? AND admin_id = ? AND title = 'Report to admin'
                     LIMIT 1"
                );
                $conversation->execute([(int) $user['id'], $adminId]);
                $existingConversation = $conversation->fetch();
                if ($existingConversation) {
                    $conversationId = (int) $existingConversation['id'];
                } else {
                    $insertConversation = $pdo->prepare(
                        'INSERT INTO conversations (user_id, admin_id, title) VALUES (?, ?, ?)'
                    );
                    $insertConversation->execute([(int) $user['id'], $adminId, 'Report to admin']);
                    $conversationId = (int) $pdo->lastInsertId();
                }

                redirect('help-center', ['conversation_id' => $conversationId]);
                break;

            case 'manage_friendship':
                require_login();
                $user = current_user();
                if (!in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
                    throw new RuntimeException('Only student and TF-student accounts can manage friend requests.');
                }
                $viewerId = (int) $user['id'];
                $targetUserId = filter_var($_POST['target_user_id'] ?? null, FILTER_VALIDATE_INT);
                $operation = isset($_POST['operation']) && is_string($_POST['operation'])
                    ? $_POST['operation']
                    : '';
                if (!$targetUserId || $targetUserId < 1 || $targetUserId === $viewerId) {
                    throw new RuntimeException('Choose a valid student account.');
                }
                if (!in_array($operation, ['request', 'accept', 'delete', 'hide', 'restore'], true)) {
                    throw new RuntimeException('Choose a valid friend-request action.');
                }

                $pdo = get_db();
                $targetQuery = $pdo->prepare(
                    "SELECT id, first_name, last_name
                     FROM users
                     WHERE id = ?
                       AND (role = 'student' OR (role = 'tf_student' AND approval_status = 'approved'))
                     LIMIT 1"
                );
                $targetQuery->execute([$targetUserId]);
                $targetUser = $targetQuery->fetch();
                if (!$targetUser) {
                    throw new RuntimeException('That student account is not available.');
                }
                $userOneId = min($viewerId, $targetUserId);
                $userTwoId = max($viewerId, $targetUserId);
                $friendship = get_student_friendship($pdo, $viewerId, $targetUserId);

                if ($operation === 'request') {
                    if ($friendship) {
                        throw new RuntimeException(
                            $friendship['status'] === 'accepted'
                                ? 'You are already friends with this student.'
                                : ((int) $friendship['requested_by'] === $viewerId
                                    ? 'Your friend request is already waiting for a response.'
                                    : 'This student already sent you a request. Confirm or delete it instead.')
                        );
                    }
                    $insertFriendship = $pdo->prepare(
                        "INSERT INTO student_friendships
                            (user_one_id, user_two_id, requested_by, status)
                         VALUES (?, ?, ?, 'pending')"
                    );
                    $insertFriendship->execute([$userOneId, $userTwoId, $viewerId]);
                    flash('success', 'Friend request sent to ' . $targetUser['first_name'] . '.');
                } elseif ($operation === 'accept') {
                    if (
                        !$friendship
                        || $friendship['status'] !== 'pending'
                        || (int) $friendship['requested_by'] !== $targetUserId
                    ) {
                        throw new RuntimeException('That incoming friend request is no longer available.');
                    }
                    $acceptFriendship = $pdo->prepare(
                        "UPDATE student_friendships
                         SET status = 'accepted', updated_at = CURRENT_TIMESTAMP
                         WHERE user_one_id = ? AND user_two_id = ? AND status = 'pending' AND requested_by = ?"
                    );
                    $acceptFriendship->execute([$userOneId, $userTwoId, $targetUserId]);
                    if ($acceptFriendship->rowCount() !== 1) {
                        throw new RuntimeException('The friend request could not be confirmed. Refresh and try again.');
                    }
                    $clearHidden = $pdo->prepare(
                        'DELETE FROM hidden_student_friends
                         WHERE (owner_user_id = ? AND hidden_user_id = ?)
                            OR (owner_user_id = ? AND hidden_user_id = ?)'
                    );
                    $clearHidden->execute([$viewerId, $targetUserId, $targetUserId, $viewerId]);
                    flash('success', 'You and ' . $targetUser['first_name'] . ' are now friends.');
                } elseif ($operation === 'delete') {
                    if (!$friendship || $friendship['status'] !== 'pending') {
                        throw new RuntimeException('That pending friend request is no longer available.');
                    }
                    $deleteAllowed = (int) $friendship['requested_by'] === $viewerId
                        || (int) $friendship['requested_by'] === $targetUserId;
                    if (!$deleteAllowed) {
                        throw new RuntimeException('You cannot delete that friend request.');
                    }
                    $deleteFriendship = $pdo->prepare(
                        "DELETE FROM student_friendships
                         WHERE user_one_id = ? AND user_two_id = ? AND status = 'pending'"
                    );
                    $deleteFriendship->execute([$userOneId, $userTwoId]);
                    flash('success', (int) $friendship['requested_by'] === $viewerId
                        ? 'Friend request cancelled.'
                        : 'Friend request deleted.');
                } elseif ($operation === 'hide') {
                    if (!$friendship || $friendship['status'] !== 'accepted') {
                        throw new RuntimeException('Only an accepted friend can be hidden from your list.');
                    }
                    $alreadyHidden = $pdo->prepare(
                        'SELECT 1 FROM hidden_student_friends WHERE owner_user_id = ? AND hidden_user_id = ? LIMIT 1'
                    );
                    $alreadyHidden->execute([$viewerId, $targetUserId]);
                    if (!$alreadyHidden->fetchColumn()) {
                        $hideFriend = $pdo->prepare(
                            'INSERT INTO hidden_student_friends (owner_user_id, hidden_user_id) VALUES (?, ?)'
                        );
                        $hideFriend->execute([$viewerId, $targetUserId]);
                    }
                    flash('success', $targetUser['first_name'] . ' was hidden from your friends list. Your friendship remains accepted.');
                } else {
                    if (!$friendship || $friendship['status'] !== 'accepted') {
                        throw new RuntimeException('That accepted friendship is no longer available.');
                    }
                    $restoreFriend = $pdo->prepare(
                        'DELETE FROM hidden_student_friends WHERE owner_user_id = ? AND hidden_user_id = ?'
                    );
                    $restoreFriend->execute([$viewerId, $targetUserId]);
                    flash('success', $targetUser['first_name'] . ' is visible in your friends list again.');
                }
                log_audit($viewerId, 'manage_friendship', $operation . ' student #' . $targetUserId);
                redirect('friends');
                break;

            case 'restore_tf_student_posting':
                require_admin();
                $userId = (int) ($_POST['user_id'] ?? 0);
                if ($userId < 1) {
                    throw new RuntimeException('Choose a valid TF-student account to restore.');
                }
                $pdo = get_db();
                $targetUser = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'tf_student' LIMIT 1");
                $targetUser->execute([$userId]);
                if (!$targetUser->fetch()) {
                    throw new RuntimeException('That TF-student account could not be found.');
                }
                $restore = $pdo->prepare(
                    'UPDATE tf_student_moderation SET warning_count = 0, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND warning_count >= 3'
                );
                $restore->execute([$userId]);
                if ($restore->rowCount() !== 1) {
                    throw new RuntimeException('That TF-student does not currently have a three-warning posting lock.');
                }
                create_notification($userId, 'An administrator reviewed your request and restored your talent-post access.');
                log_audit(
                    (int) current_user()['id'],
                    'restore_tf_student_posting',
                    'Restored talent-post access for TF-student #' . $userId . ' after review'
                );
                flash('success', 'Posting access restored after review.');
                redirect('moderation');
                break;

            case 'send_message':
                require_login();
                $user = current_user();
                if (rate_limit_exceeded('message', 20, 60)) {
                    throw new RuntimeException('You are sending messages too quickly.');
                }

                $body = trim((string) ($_POST['message'] ?? ''));
                $conversationId = (int) ($_POST['conversation_id'] ?? 0);
                $recipientId = (int) ($_POST['recipient_id'] ?? 0);
                $pdo = get_db();

                if ($user['role'] === 'admin') {
                    if ($conversationId > 0) {
                        $selected = $pdo->prepare('SELECT user_id FROM conversations WHERE id = ? AND admin_id = ? LIMIT 1');
                        $selected->execute([$conversationId, (int) $user['id']]);
                        $conversation = $selected->fetch();
                        if (!$conversation) {
                            throw new RuntimeException('Conversation not found or access denied.');
                        }
                        $recipientId = (int) $conversation['user_id'];
                    } else {
                        $recipientId = $recipientId > 0 ? $recipientId : 0;
                        if ($recipientId < 1) {
                            throw new RuntimeException('Select a student conversation before sending a message.');
                        }
                    }
                } elseif ($user['role'] === 'tf_student') {
                    if ($conversationId < 1) {
                        throw new RuntimeException('Open a student conversation before sending a message.');
                    }
                    $selected = $pdo->prepare(
                        "SELECT user_id, admin_id FROM conversations
                         WHERE id = ?
                           AND (admin_id = ? OR (user_id = ? AND admin_id IN (SELECT id FROM users WHERE role = 'admin')))
                         LIMIT 1"
                    );
                    $selected->execute([$conversationId, (int) $user['id'], (int) $user['id']]);
                    $conversation = $selected->fetch();
                    if (!$conversation) {
                        throw new RuntimeException('Conversation not found or access denied.');
                    }
                    $recipientId = (int) $conversation['admin_id'] === (int) $user['id']
                        ? (int) $conversation['user_id']
                        : (int) $conversation['admin_id'];
                } else {
                    if ($conversationId > 0) {
                        $selected = $pdo->prepare('SELECT admin_id FROM conversations WHERE id = ? AND user_id = ? LIMIT 1');
                        $selected->execute([$conversationId, (int) $user['id']]);
                        $conversation = $selected->fetch();
                        if (!$conversation) {
                            throw new RuntimeException('Conversation not found or access denied.');
                        }
                        $recipientId = (int) $conversation['admin_id'];
                    }
                    if ($recipientId < 1) {
                        $recipientId = admin_user_id() ?? 0;
                    }
                    if ($recipientId < 1) {
                        throw new RuntimeException('Messaging is not available yet because no recipient account has been configured.');
                    }

                    $recipient = $pdo->prepare("SELECT role FROM users WHERE id = ? AND (role = 'admin' OR (role = 'tf_student' AND approval_status = 'approved')) LIMIT 1");
                    $recipient->execute([$recipientId]);
                    if (!$recipient->fetch()) {
                        throw new RuntimeException('Choose a valid TF-student or support recipient.');
                    }
                    if ($conversationId > 0 && (int) $conversation['admin_id'] !== $recipientId) {
                        throw new RuntimeException('Conversation recipient does not match.');
                    }
                }

                if ($conversationId === 0 && $user['role'] !== 'tf_student') {
                    $existing = $pdo->prepare('SELECT id FROM conversations WHERE user_id = ? AND admin_id = ? LIMIT 1');
                    $existing->execute([(int) $user['id'], $recipientId]);
                    $row = $existing->fetch();
                    $conversationId = $row ? (int) $row['id'] : 0;
                }

                if ($conversationId === 0) {
                    $insertConversation = $pdo->prepare('INSERT INTO conversations (user_id, admin_id, title) VALUES (?, ?, ?)');
                    $insertConversation->execute([(int) $user['id'], $recipientId, 'New conversation']);
                    $conversationId = (int) $pdo->lastInsertId();
                }

                $attachmentName = null;
                $attachmentPath = null;
                if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $file = $_FILES['attachment'];
                    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                        throw new RuntimeException('The attachment could not be uploaded.');
                    }
                    if ((int) $file['size'] < 1 || (int) $file['size'] > 10 * 1024 * 1024) {
                        throw new RuntimeException('Attachments must be smaller than 10 MB.');
                    }

                    $originalName = basename(str_replace('\\', '/', (string) $file['name']));
                    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                    $allowedTypes = [
                        'jpg' => ['image/jpeg'],
                        'jpeg' => ['image/jpeg'],
                        'png' => ['image/png'],
                        'gif' => ['image/gif'],
                        'webp' => ['image/webp'],
                        'pdf' => ['application/pdf'],
                        'doc' => ['application/msword'],
                        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                        'txt' => ['text/plain'],
                    ];
                    if (!isset($allowedTypes[$extension])) {
                        throw new RuntimeException('This attachment type is not allowed.');
                    }

                    $detectedType = detect_file_mime_type($file['tmp_name']);
                    if (!in_array($detectedType, $allowedTypes[$extension], true)) {
                        throw new RuntimeException('The attachment content does not match its file type.');
                    }

                    $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'uploads';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
                        throw new RuntimeException('Unable to prepare secure attachment storage.');
                    }
                    $storedName = bin2hex(random_bytes(32)) . '.bin';
                    $targetPath = $uploadDirectory . DIRECTORY_SEPARATOR . $storedName;
                    if (!private_storage_save_uploaded_file($file['tmp_name'], $targetPath)) {
                        throw new RuntimeException('Unable to save the attachment securely.');
                    }
                    chmod($targetPath, 0600);
                    $attachmentName = preg_replace('/[\x00-\x1F\x7F"\\\\\/]/', '_', $originalName) ?: 'download';
                    $attachmentPath = $storedName;
                }

                if (trim($body) === '' && empty($attachmentPath)) {
                    throw new RuntimeException('Please enter a message or attach a file.');
                }

                $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, sender_id, body, attachment_name, attachment_path) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$conversationId, (int) $user['id'], $body, $attachmentName, $attachmentPath]);

                create_notification($recipientId, 'You have a new message from ' . $user['first_name'] . ' ' . $user['last_name'] . '.');
                log_audit((int) $user['id'], 'send_message', 'Sent message in conversation #' . $conversationId . ' to user #' . $recipientId);
                redirect(
                    is_support_conversation_for_user($conversationId, $user) ? 'help-center' : 'messages',
                    ['conversation_id' => $conversationId]
                );
                break;

            case 'delete_message':
                require_login();
                $user = current_user();
                $messageId = (int) ($_POST['message_id'] ?? 0);
                if ($messageId < 1) {
                    throw new RuntimeException('That message could not be found.');
                }

                $pdo = get_db();
                $role = (string) ($user['role'] ?? '');
                if ($role === 'admin') {
                    $stmt = $pdo->prepare('SELECT id, conversation_id, attachment_path FROM messages WHERE id = ? LIMIT 1');
                    $stmt->execute([$messageId]);
                } elseif ($role === 'tf_student') {
                    $stmt = $pdo->prepare(
                        "SELECT m.id, m.conversation_id, m.attachment_path
                         FROM messages m
                         INNER JOIN conversations c ON c.id = m.conversation_id
                         WHERE m.id = ? AND m.sender_id = ?
                           AND (c.admin_id = ? OR (c.user_id = ? AND c.admin_id IN (SELECT id FROM users WHERE role = 'admin')))
                         LIMIT 1"
                    );
                    $stmt->execute([$messageId, (int) $user['id'], (int) $user['id'], (int) $user['id']]);
                } elseif ($role === 'student') {
                    $stmt = $pdo->prepare('SELECT m.id, m.conversation_id, m.attachment_path FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? AND m.sender_id = ? AND c.user_id = ? LIMIT 1');
                    $stmt->execute([$messageId, (int) $user['id'], (int) $user['id']]);
                } else {
                    throw new RuntimeException('You do not have permission to delete that message.');
                }

                $message = $stmt->fetch();
                if (!$message) {
                    throw new RuntimeException('That message could not be found, or you can only delete your own messages.');
                }

                delete_stored_attachment((string) ($message['attachment_path'] ?? ''));
                $delete = $pdo->prepare('DELETE FROM messages WHERE id = ?');
                $delete->execute([(int) $message['id']]);
                log_audit((int) $user['id'], 'delete_message', 'Deleted message #' . (int) $message['id'] . ' in conversation #' . (int) $message['conversation_id']);
                flash('success', 'Message deleted.');
                redirect(
                    is_support_conversation_for_user((int) $message['conversation_id'], $user) ? 'help-center' : 'messages',
                    ['conversation_id' => (int) $message['conversation_id']]
                );
                break;

            case 'create_request':
                require_login();
                $user = current_user();
                $title = trim((string) ($_POST['title'] ?? ''));
                $description = trim((string) ($_POST['description'] ?? ''));
                $priority = (string) ($_POST['priority'] ?? 'normal');

                if ($title === '' || $description === '') {
                    throw new RuntimeException('Title and description are required.');
                }
                if (strlen($title) > 255 || strlen($description) > 10000 || !in_array($priority, ['normal', 'high', 'urgent'], true)) {
                    throw new RuntimeException('Requests must have a title up to 255 characters, a description up to 10,000 characters, and a valid priority.');
                }

                $pdo = get_db();
                $stmt = $pdo->prepare('INSERT INTO requests (user_id, title, description, priority, status) VALUES (?, ?, ?, ?, "submitted")');
                $stmt->execute([(int) $user['id'], $title, $description, $priority]);
                create_notification((int) $user['id'], 'Your request "' . $title . '" was submitted successfully.');
                log_audit((int) $user['id'], 'create_request', 'Created request: ' . $title);
                flash('success', 'Your request has been submitted.');
                redirect('requests');
                break;

            case 'update_request_status':
                require_admin();
                $requestId = (int) ($_POST['request_id'] ?? 0);
                $status = (string) ($_POST['status'] ?? 'submitted');
                $note = trim((string) ($_POST['admin_note'] ?? ''));
                if ($requestId < 1 || !in_array($status, ['submitted', 'in_review', 'in_progress', 'completed', 'rejected'], true) || strlen($note) > 5000) {
                    throw new RuntimeException('The request status update is invalid.');
                }

                $pdo = get_db();
                $request = $pdo->prepare('SELECT user_id, title FROM requests WHERE id = ? LIMIT 1');
                $request->execute([$requestId]);
                $row = $request->fetch();
                if (!$row) {
                    throw new RuntimeException('Request not found.');
                }

                $stmt = $pdo->prepare('UPDATE requests SET status = ?, admin_note = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                $stmt->execute([$status, $note, $requestId]);

                create_notification((int) $row['user_id'], 'The status of request "' . $row['title'] . '" has been updated to ' . $status . '.');
                log_audit((int) current_user()['id'], 'update_request_status', 'Updated request #' . $requestId . ' to ' . $status);
                flash('success', 'Request status updated.');
                redirect('admin');
                break;

            case 'review_tf_student':
                require_admin();
                $userId = (int) ($_POST['user_id'] ?? 0);
                $approvalStatus = (string) ($_POST['approval_status'] ?? '');
                if ($userId < 1 || !in_array($approvalStatus, ['approved', 'rejected'], true)) {
                    throw new RuntimeException('The TF-student approval decision is invalid.');
                }

                $pdo = get_db();
                $pendingUser = $pdo->prepare(
                    "SELECT id, first_name, last_name FROM users WHERE id = ? AND role = 'tf_student' AND approval_status = 'pending' LIMIT 1"
                );
                $pendingUser->execute([$userId]);
                $tfStudent = $pendingUser->fetch();
                if (!$tfStudent) {
                    throw new RuntimeException('That TF-student application is no longer pending.');
                }

                $decision = $approvalStatus === 'approved' ? 'approved' : 'not approved';
                $pdo->beginTransaction();
                try {
                    $updateApproval = $pdo->prepare(
                        "UPDATE users SET approval_status = ? WHERE id = ? AND role = 'tf_student' AND approval_status = 'pending'"
                    );
                    $updateApproval->execute([$approvalStatus, $userId]);
                    if ($updateApproval->rowCount() !== 1) {
                        throw new RuntimeException('That TF-student application is no longer pending.');
                    }
                    create_notification(
                        $userId,
                        $approvalStatus === 'approved'
                            ? 'Your TF-student account has been approved. Read and accept the posting rules, then submit your one-time ₱20 GCash payment proof for verification before posting.'
                            : 'Your TF-student account was not approved. Please contact an administrator for more information.'
                    );
                    log_audit(
                        (int) current_user()['id'],
                        'review_tf_student',
                        'TF-student account #' . $userId . ' ' . $decision
                    );
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                flash('success', 'TF-student account ' . $decision . '.');
                redirect('admin');
                break;

            case 'review_tf_student_payment':
                require_admin();
                $userId = (int) ($_POST['user_id'] ?? 0);
                $status = (string) ($_POST['payment_status'] ?? '');
                $adminNoteInput = $_POST['admin_note'] ?? '';
                if (!is_string($adminNoteInput)) {
                    throw new RuntimeException('The payment review note is invalid.');
                }
                $adminNote = trim($adminNoteInput);
                if ($userId < 1 || !in_array($status, ['approved', 'rejected'], true) || strlen($adminNote) > 500) {
                    throw new RuntimeException('The payment review decision is invalid.');
                }

                $pdo = get_db();
                $pendingPayment = $pdo->prepare(
                    "SELECT p.user_id FROM tf_student_payments p
                     INNER JOIN users u ON u.id = p.user_id
                     WHERE p.user_id = ? AND p.status = 'pending' AND u.role = 'tf_student'
                     LIMIT 1"
                );
                $pendingPayment->execute([$userId]);
                if (!$pendingPayment->fetch()) {
                    throw new RuntimeException('That payment proof is no longer waiting for review.');
                }

                $pdo->beginTransaction();
                try {
                    $updatePayment = $pdo->prepare(
                        'UPDATE tf_student_payments SET status = ?, admin_note = ?, reviewed_at = CURRENT_TIMESTAMP, reviewed_by = ? WHERE user_id = ? AND status = \'pending\''
                    );
                    $updatePayment->execute([$status, $adminNote !== '' ? $adminNote : null, (int) current_user()['id'], $userId]);
                    if ($updatePayment->rowCount() !== 1) {
                        throw new RuntimeException('That payment proof is no longer waiting for review.');
                    }
                    create_notification(
                        $userId,
                        $status === 'approved'
                            ? 'Your one-time ₱20 posting payment was verified. You can now publish talent posts.'
                            : 'Your posting payment proof was not approved. Check the admin note and submit a new proof.'
                    );
                    log_audit((int) current_user()['id'], 'review_tf_student_payment', 'TF-student #' . $userId . ' payment ' . $status);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                flash('success', 'TF-student payment ' . $status . '.');
                redirect('admin');
                break;

            case 'verify_tf_student_chat_payment':
                require_admin();
                $conversationId = (int) ($_POST['conversation_id'] ?? 0);
                if ($conversationId < 1) {
                    throw new RuntimeException('Open the TF-student payment conversation first.');
                }

                $pdo = get_db();
                $supportConversation = $pdo->prepare(
                    "SELECT c.user_id
                     FROM conversations c
                     INNER JOIN users u ON u.id = c.user_id
                     WHERE c.id = ? AND c.admin_id = ? AND c.title = 'TF-student payment support'
                       AND u.role = 'tf_student'
                     LIMIT 1"
                );
                $supportConversation->execute([$conversationId, (int) current_user()['id']]);
                $tfStudentId = (int) $supportConversation->fetchColumn();
                if ($tfStudentId < 1) {
                    throw new RuntimeException('That is not a TF-student payment-support conversation.');
                }

                $latestImageQuery = $pdo->prepare(
                    'SELECT attachment_path FROM messages WHERE conversation_id = ? AND sender_id = ? AND attachment_path IS NOT NULL AND attachment_path <> \'\' ORDER BY id DESC LIMIT 1'
                );
                $latestImageQuery->execute([$conversationId, $tfStudentId]);
                $attachmentPath = (string) $latestImageQuery->fetchColumn();
                if (!preg_match('/^[a-f0-9]{64}\.bin$/D', $attachmentPath)) {
                    throw new RuntimeException('Ask the TF-student to attach their GCash payment screenshot in this conversation first.');
                }

                $uploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'uploads';
                $resolvedAttachment = private_storage_resolve_file($uploadDirectory, $attachmentPath);
                if ($resolvedAttachment === false) {
                    throw new RuntimeException('The payment screenshot could not be found in private storage.');
                }

                $proofMime = detect_file_mime_type($resolvedAttachment);
                if (!in_array($proofMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    throw new RuntimeException('The latest student attachment is not a JPG, PNG, or WebP payment screenshot.');
                }

                $proofDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-proofs';
                if (is_link($proofDirectory) || (!is_dir($proofDirectory) && !mkdir($proofDirectory, 0700, true) && !is_dir($proofDirectory))) {
                    throw new RuntimeException('Unable to prepare private payment-proof storage.');
                }
                $proofName = bin2hex(random_bytes(32)) . '.bin';
                $proofPath = $proofDirectory . DIRECTORY_SEPARATOR . $proofName;
                if (!copy($resolvedAttachment, $proofPath)) {
                    throw new RuntimeException('Unable to save the payment screenshot for review.');
                }
                if (!chmod($proofPath, 0600)) {
                    unlink($proofPath);
                    throw new RuntimeException('Unable to secure the payment screenshot.');
                }

                $oldProofQuery = $pdo->prepare('SELECT status, proof_path FROM tf_student_payments WHERE user_id = ? LIMIT 1');
                $oldProofQuery->execute([$tfStudentId]);
                $existingPayment = $oldProofQuery->fetch();
                if ($existingPayment && $existingPayment['status'] === 'approved') {
                    unlink($proofPath);
                    throw new RuntimeException('This TF-student already has verified posting access.');
                }

                try {
                    if ($existingPayment) {
                        $savePayment = $pdo->prepare(
                            "UPDATE tf_student_payments
                             SET status = 'approved', proof_path = ?, proof_mime = ?, admin_note = 'Verified from payment-support message',
                                 reviewed_at = CURRENT_TIMESTAMP, reviewed_by = ?
                             WHERE user_id = ? AND status <> 'approved'"
                        );
                        $savePayment->execute([$proofName, $proofMime, (int) current_user()['id'], $tfStudentId]);
                        if ($savePayment->rowCount() !== 1) {
                            throw new RuntimeException('This TF-student payment status changed. Refresh and try again.');
                        }
                    } else {
                        $savePayment = $pdo->prepare(
                            "INSERT INTO tf_student_payments (user_id, status, proof_path, proof_mime, admin_note, reviewed_at, reviewed_by)
                             VALUES (?, 'approved', ?, ?, 'Verified from payment-support message', CURRENT_TIMESTAMP, ?)"
                        );
                        $savePayment->execute([$tfStudentId, $proofName, $proofMime, (int) current_user()['id']]);
                    }
                } catch (Throwable $exception) {
                    if (is_file($proofPath) && !unlink($proofPath)) {
                        error_log('Unable to remove an unlinked payment screenshot.');
                    }
                    throw $exception;
                }
                if ($existingPayment && !empty($existingPayment['proof_path']) && $existingPayment['proof_path'] !== $proofName) {
                    $oldProofPath = $proofDirectory . DIRECTORY_SEPARATOR . $existingPayment['proof_path'];
                    if (preg_match('/^[a-f0-9]{64}\.bin$/D', $existingPayment['proof_path']) && is_file($oldProofPath) && !unlink($oldProofPath)) {
                        error_log('Unable to remove the replaced payment proof image.');
                    }
                }

                create_notification($tfStudentId, 'Your ₱20 posting payment was verified from your message to the admin. You can now publish talent posts.');
                log_audit((int) current_user()['id'], 'verify_tf_student_chat_payment', 'Verified TF-student #' . $tfStudentId . ' payment from message attachment');
                flash('success', 'Payment verified from the student’s latest image attachment. Posting is now enabled.');
                redirect('messages', ['conversation_id' => $conversationId]);
                break;

            case 'update_tf_payment_settings':
                require_admin();
                $recipientNameInput = $_POST['recipient_name'] ?? '';
                $gcashNumberInput = $_POST['gcash_number'] ?? '';
                if (!is_string($recipientNameInput) || !is_string($gcashNumberInput)) {
                    throw new RuntimeException('The GCash recipient name or number is invalid.');
                }
                $recipientName = trim($recipientNameInput);
                $gcashNumber = trim($gcashNumberInput);
                if (strlen($recipientName) > 120 || strlen($gcashNumber) > 40) {
                    throw new RuntimeException('The GCash recipient name or number is too long.');
                }
                if ($gcashNumber !== '' && !preg_match('/^[0-9+ ()-]{6,40}$/D', $gcashNumber)) {
                    throw new RuntimeException('Enter a valid GCash number using digits, spaces, +, parentheses, or hyphens.');
                }

                $pdo = get_db();
                $currentSettingsQuery = $pdo->query('SELECT recipient_name, gcash_number, qr_path, qr_mime FROM tf_payment_settings WHERE id = 1 LIMIT 1');
                $currentSettings = $currentSettingsQuery->fetch() ?: null;
                $newQr = null;
                if (isset($_FILES['gcash_qr'])) {
                    if (!is_array($_FILES['gcash_qr']) || !isset($_FILES['gcash_qr']['error'])) {
                        throw new RuntimeException('The GCash QR upload is invalid.');
                    }
                    if ((int) $_FILES['gcash_qr']['error'] !== UPLOAD_ERR_NO_FILE) {
                        $newQr = store_private_image_upload('gcash_qr', 'tf-student-payment-qr');
                    }
                }
                $qrPath = $newQr['path'] ?? ($currentSettings['qr_path'] ?? null);
                $qrMime = $newQr['mime'] ?? ($currentSettings['qr_mime'] ?? null);
                $defaultQrPath = APP_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'gcash-payment-qr.jpg';
                if ($gcashNumber === '' && $qrPath === null && !is_file($defaultQrPath)) {
                    if ($newQr !== null) {
                        $newQrPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-qr' . DIRECTORY_SEPARATOR . $newQr['path'];
                        if (is_file($newQrPath) && !unlink($newQrPath)) {
                            error_log('Unable to remove an unused GCash QR image.');
                        }
                    }
                    throw new RuntimeException('Add a GCash number or upload a GCash QR image before saving.');
                }

                try {
                    if ($currentSettings) {
                        $saveSettings = $pdo->prepare(
                            'UPDATE tf_payment_settings SET recipient_name = ?, gcash_number = ?, qr_path = ?, qr_mime = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
                        );
                        $saveSettings->execute([$recipientName, $gcashNumber, $qrPath, $qrMime]);
                    } else {
                        $saveSettings = $pdo->prepare(
                            'INSERT INTO tf_payment_settings (id, recipient_name, gcash_number, qr_path, qr_mime) VALUES (1, ?, ?, ?, ?)'
                        );
                        $saveSettings->execute([$recipientName, $gcashNumber, $qrPath, $qrMime]);
                    }
                } catch (Throwable $exception) {
                    if ($newQr !== null) {
                        $newQrPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-qr' . DIRECTORY_SEPARATOR . $newQr['path'];
                        if (is_file($newQrPath) && !unlink($newQrPath)) {
                            error_log('Unable to remove an unsaved GCash QR image.');
                        }
                    }
                    throw $exception;
                }
                if ($newQr !== null && !empty($currentSettings['qr_path']) && $currentSettings['qr_path'] !== $newQr['path']) {
                    $oldQrPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-qr' . DIRECTORY_SEPARATOR . $currentSettings['qr_path'];
                    if (is_file($oldQrPath) && !unlink($oldQrPath)) {
                        error_log('Unable to remove the replaced GCash QR image.');
                    }
                }
                log_audit((int) current_user()['id'], 'update_tf_payment_settings', 'Updated GCash posting payment instructions');
                flash('success', 'GCash payment instructions saved.');
                redirect('admin');
                break;

            case 'delete_user':
                require_admin();
                $actor = current_user();
                $userId = (int) ($_POST['user_id'] ?? 0);
                if ($userId < 1) {
                    throw new RuntimeException('That account could not be found.');
                }
                if ($userId === (int) $actor['id']) {
                    throw new RuntimeException('You cannot delete the account you are currently using.');
                }

                $pdo = get_db();
                $account = $pdo->prepare('SELECT id, role, first_name, last_name, email FROM users WHERE id = ? LIMIT 1');
                $account->execute([$userId]);
                $target = $account->fetch();
                if (!$target) {
                    throw new RuntimeException('That account could not be found.');
                }
                if (($target['role'] ?? '') === 'admin') {
                    $remainingAdmins = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id <> ?");
                    $remainingAdmins->execute([$userId]);
                    if ((int) $remainingAdmins->fetchColumn() < 1) {
                        throw new RuntimeException('The last administrator account cannot be deleted.');
                    }
                }

                $pdo->beginTransaction();
                try {
                    $profilePhotoQuery = $pdo->prepare('SELECT profile_photo_path FROM users WHERE id = ? LIMIT 1');
                    $profilePhotoQuery->execute([$userId]);
                    $profilePhotoPath = $profilePhotoQuery->fetchColumn();
                    $paymentProofQuery = $pdo->prepare('SELECT proof_path FROM tf_student_payments WHERE user_id = ? LIMIT 1');
                    $paymentProofQuery->execute([$userId]);
                    $paymentProofPath = $paymentProofQuery->fetchColumn();
                    $attachmentQuery = $pdo->prepare(
                        'SELECT attachment_path FROM messages WHERE attachment_path IS NOT NULL AND attachment_path <> \'\' AND (sender_id = ? OR conversation_id IN (SELECT id FROM conversations WHERE user_id = ? OR admin_id = ?))'
                    );
                    $attachmentQuery->execute([$userId, $userId, $userId]);
                    $attachmentPaths = $attachmentQuery->fetchAll(PDO::FETCH_COLUMN);
                    $deleteMessages = $pdo->prepare(
                        'DELETE FROM messages WHERE sender_id = ? OR conversation_id IN (SELECT id FROM conversations WHERE user_id = ? OR admin_id = ?)'
                    );
                    $deleteMessages->execute([$userId, $userId, $userId]);
                    $deleteConversations = $pdo->prepare('DELETE FROM conversations WHERE user_id = ? OR admin_id = ?');
                    $deleteConversations->execute([$userId, $userId]);
                    $pdo->prepare('DELETE FROM talent_posts WHERE user_id = ?')->execute([$userId]);
                    $pdo->prepare('DELETE FROM tf_student_rules WHERE user_id = ?')->execute([$userId]);
                    $pdo->prepare('DELETE FROM tf_student_payments WHERE user_id = ?')->execute([$userId]);
                    $pdo->prepare('DELETE FROM requests WHERE user_id = ?')->execute([$userId]);
                    $pdo->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$userId]);
                    $pdo->prepare('UPDATE audit_logs SET user_id = NULL WHERE user_id = ?')->execute([$userId]);
                    $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = ?');
                    $deleteUser->execute([$userId]);
                    if ($deleteUser->rowCount() !== 1) {
                        throw new RuntimeException('That account could not be deleted.');
                    }
                    log_audit(
                        (int) $actor['id'],
                        'delete_user',
                        'Deleted ' . $target['role'] . ' account #' . $userId . ' (' . $target['email'] . ')'
                    );
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                foreach ($attachmentPaths as $attachmentPath) {
                    delete_stored_attachment((string) $attachmentPath);
                }
                if (is_string($profilePhotoPath) && preg_match('/^[a-f0-9]{64}\.bin$/D', $profilePhotoPath)) {
                    $profilePhotoFile = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-profile-photos' . DIRECTORY_SEPARATOR . $profilePhotoPath;
                    if (is_file($profilePhotoFile) && !unlink($profilePhotoFile)) {
                        error_log('Unable to remove a deleted user profile photo.');
                    }
                }
                if (is_string($paymentProofPath) && preg_match('/^[a-f0-9]{64}\.bin$/D', $paymentProofPath)) {
                    $paymentProofFile = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-payment-proofs' . DIRECTORY_SEPARATOR . $paymentProofPath;
                    if (is_file($paymentProofFile) && !unlink($paymentProofFile)) {
                        error_log('Unable to remove a deleted TF-student payment proof image.');
                    }
                }

                flash('success', $target['first_name'] . ' ' . $target['last_name'] . ' was deleted.');
                redirect('admin');
                break;

            case 'change_password':
                require_login();
                $user = current_user();
                $currentPassword = (string) ($_POST['current_password'] ?? '');
                $newPassword = (string) ($_POST['new_password'] ?? '');
                $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

                if (!password_verify($currentPassword, $user['password_hash'])) {
                    throw new RuntimeException('Current password is incorrect.');
                }
                if ($newPassword !== $confirmPassword || strlen($newPassword) < 12) {
                    throw new RuntimeException('New password must match and be at least 12 characters long.');
                }

                $pdo = get_db();
                $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $stmt->execute([hash_password($newPassword), (int) $user['id']]);
                log_audit((int) $user['id'], 'change_password', 'Password updated');
                flash('success', 'Password updated successfully.');
                redirect('profile');
                break;

            case 'update_profile_bio':
                require_login();
                $user = current_user();
                if (!in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
                    throw new RuntimeException('Only student and TF-student accounts can update a profile bio.');
                }
                if (!isset($_POST['bio']) || !is_string($_POST['bio'])) {
                    throw new RuntimeException('Enter a valid bio and try again.');
                }
                $bio = trim($_POST['bio']);
                if (preg_match('//u', $bio) !== 1 || preg_match_all('/./us', $bio, $bioCharacters) === false) {
                    throw new RuntimeException('The bio contains invalid text. Please review it and try again.');
                }
                if (count($bioCharacters[0]) > 500) {
                    throw new RuntimeException('Your bio must be 500 characters or fewer.');
                }
                $saveBio = get_db()->prepare('UPDATE users SET bio = ? WHERE id = ?');
                $saveBio->execute([$bio, (int) $user['id']]);
                log_audit((int) $user['id'], 'update_profile_bio', 'Updated profile bio');
                flash('success', 'Your bio was updated.');
                redirect('profile');
                break;

            case 'update_profile_photo':
                require_login();
                $user = current_user();
                if (!$user) {
                    throw new RuntimeException('Please sign in again to update your profile photo.');
                }

                $newPhoto = store_private_image_upload('profile_photo', 'tf-student-profile-photos');
                try {
                    $savePhoto = get_db()->prepare(
                        'UPDATE users SET profile_photo_path = ?, profile_photo_mime = ? WHERE id = ?'
                    );
                    $savePhoto->execute([$newPhoto['path'], $newPhoto['mime'], (int) $user['id']]);
                    if ($savePhoto->rowCount() !== 1 && ($user['profile_photo_path'] ?? null) !== $newPhoto['path']) {
                        throw new RuntimeException('Your profile photo could not be updated.');
                    }
                } catch (Throwable $exception) {
                    $newPhotoPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-profile-photos' . DIRECTORY_SEPARATOR . $newPhoto['path'];
                    if (is_file($newPhotoPath) && !unlink($newPhotoPath)) {
                        error_log('Unable to remove an unsaved profile photo.');
                    }
                    throw $exception;
                }

                if (!empty($user['profile_photo_path']) && preg_match('/^[a-f0-9]{64}\.bin$/D', $user['profile_photo_path']) && $user['profile_photo_path'] !== $newPhoto['path']) {
                    $oldPhotoPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'tf-student-profile-photos' . DIRECTORY_SEPARATOR . $user['profile_photo_path'];
                    if (is_file($oldPhotoPath) && !unlink($oldPhotoPath)) {
                        error_log('Unable to remove the replaced profile photo.');
                    }
                }
                log_audit((int) $user['id'], 'update_profile_photo', 'Updated profile photo');
                flash('success', 'Profile photo updated.');
                redirect('profile');
                break;

            case 'update_profile_cover':
                require_login();
                $user = current_user();
                if (!$user || !in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
                    throw new RuntimeException('Only student and TF-student accounts can update a cover photo.');
                }

                $removeCover = ($_POST['remove_cover_photo'] ?? '') === '1';
                $newCover = $removeCover
                    ? null
                    : store_private_image_upload('cover_photo', 'student-cover-photos');
                $coverPath = $removeCover ? null : $newCover['path'];
                $coverMime = $removeCover ? null : $newCover['mime'];
                try {
                    $saveCover = get_db()->prepare(
                        'UPDATE users SET cover_photo_path = ?, cover_photo_mime = ? WHERE id = ?'
                    );
                    $saveCover->execute([$coverPath, $coverMime, (int) $user['id']]);
                    if (
                        $saveCover->rowCount() !== 1
                        && (($user['cover_photo_path'] ?? null) !== $coverPath
                            || ($user['cover_photo_mime'] ?? null) !== $coverMime)
                    ) {
                        throw new RuntimeException('Your cover photo could not be updated.');
                    }
                } catch (Throwable $exception) {
                    if ($newCover !== null) {
                        $newCoverPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'student-cover-photos'
                            . DIRECTORY_SEPARATOR . $newCover['path'];
                        if (is_file($newCoverPath) && !unlink($newCoverPath)) {
                            error_log('Unable to remove an unsaved profile cover photo.');
                        }
                    }
                    throw $exception;
                }

                if (
                    !empty($user['cover_photo_path'])
                    && preg_match('/^[a-f0-9]{64}\.bin$/D', $user['cover_photo_path'])
                    && $user['cover_photo_path'] !== $coverPath
                ) {
                    $oldCoverPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'student-cover-photos'
                        . DIRECTORY_SEPARATOR . $user['cover_photo_path'];
                    if (is_file($oldCoverPath) && !unlink($oldCoverPath)) {
                        error_log('Unable to remove the replaced profile cover photo.');
                    }
                }
                log_audit((int) $user['id'], 'update_profile_cover', $removeCover ? 'Removed profile cover photo' : 'Updated profile cover photo');
                flash('success', $removeCover ? 'Your cover photo was removed.' : 'Your cover photo was updated.');
                redirect('profile');
                break;

            case 'file_manager_upload':
            case 'file_manager_create_folder':
            case 'file_manager_delete':
                require_admin();
                $relativePath = !isset($_POST['path']) || is_string($_POST['path']) ? (string) ($_POST['path'] ?? '') : "\0";
                $directory = file_manager_path($relativePath);

                if ($action === 'file_manager_create_folder') {
                    $folderName = isset($_POST['folder_name']) && is_string($_POST['folder_name'])
                        ? trim($_POST['folder_name'])
                        : '';
                    if (
                        !preg_match('/^[A-Za-z0-9 _.-]{1,80}$/D', $folderName)
                        || $folderName === '.'
                        || $folderName === '..'
                        || $folderName[0] === '.'
                        || preg_match('/[ .]$/', $folderName)
                    ) {
                        throw new RuntimeException('Folder names must be 1 to 80 characters and use letters, numbers, spaces, dots, hyphens, or underscores.');
                    }

                    $newFolderPath = $directory . DIRECTORY_SEPARATOR . $folderName;
                    if (file_exists($newFolderPath) || !mkdir($newFolderPath, 0700)) {
                        throw new RuntimeException('That folder already exists or could not be created.');
                    }
                    flash('success', 'Folder created.');
                    file_manager_redirect($relativePath);
                }

                if ($action === 'file_manager_delete') {
                    $fileName = isset($_POST['file_name']) && is_string($_POST['file_name'])
                        ? $_POST['file_name']
                        : '';
                    if (
                        $fileName === ''
                        || $fileName[0] === '.'
                        || basename($fileName) !== $fileName
                        || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $fileName)
                    ) {
                        throw new RuntimeException('The selected file is invalid.');
                    }

                    $filePath = $directory . DIRECTORY_SEPARATOR . $fileName;
                    if (is_link($filePath)) {
                        throw new RuntimeException('The file could not be deleted.');
                    }
                    if (is_dir($filePath)) {
                        $folderContents = scandir($filePath);
                        if ($folderContents === false || count(array_diff($folderContents, ['.', '..'])) > 0) {
                            throw new RuntimeException('Only empty folders can be deleted.');
                        }
                        if (!rmdir($filePath)) {
                            throw new RuntimeException('The folder could not be deleted.');
                        }
                        flash('success', 'Empty folder deleted.');
                    } elseif (is_file($filePath) && unlink($filePath)) {
                        flash('success', 'File deleted.');
                    } else {
                        throw new RuntimeException('The selected file could not be deleted.');
                    }
                    file_manager_redirect($relativePath);
                }

                if (
                    !isset($_FILES['file'])
                    || !is_array($_FILES['file'])
                    || !isset($_FILES['file']['error'], $_FILES['file']['tmp_name'], $_FILES['file']['size'], $_FILES['file']['name'])
                    || !is_string($_FILES['file']['tmp_name'])
                    || !is_string($_FILES['file']['name'])
                    || !is_numeric($_FILES['file']['error'])
                    || !is_numeric($_FILES['file']['size'])
                    || (int) $_FILES['file']['error'] === UPLOAD_ERR_NO_FILE
                ) {
                    throw new RuntimeException('Choose a file to upload.');
                }
                $file = $_FILES['file'];
                if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    throw new RuntimeException('The file upload failed. Check the server upload-size limits and try again.');
                }
                if ((int) $file['size'] < 1 || (int) $file['size'] > 10 * 1024 * 1024) {
                    throw new RuntimeException('Files must be smaller than 10 MB.');
                }

                $fileName = basename(str_replace('\\', '/', (string) $file['name']));
                $fileName = preg_replace('/[^\pL\pN._ ()-]/u', '_', $fileName);
                if ($fileName !== null) {
                    $fileName = rtrim($fileName, " .");
                }
                if (
                    $fileName === null
                    || $fileName === ''
                    || $fileName[0] === '.'
                    || $fileName === '.'
                    || $fileName === '..'
                    || strlen($fileName) > 180
                ) {
                    throw new RuntimeException('The uploaded filename is invalid or too long.');
                }

                $targetPath = $directory . DIRECTORY_SEPARATOR . $fileName;
                if (file_exists($targetPath) || !private_storage_save_uploaded_file($file['tmp_name'], $targetPath)) {
                    throw new RuntimeException('A file with that name already exists, or the file could not be saved.');
                }
                if (!chmod($targetPath, 0600)) {
                    unlink($targetPath);
                    throw new RuntimeException('Unable to secure the uploaded file.');
                }
                flash('success', 'File uploaded.');
                file_manager_redirect($relativePath);

            default:
                throw new RuntimeException('Unsupported action.');
        }
    } catch (Throwable $exception) {
        if ($exception instanceof PDOException) {
            error_log('DevConnect database error: ' . $exception->getMessage());
            flash('danger', 'The request could not be completed. Please try again later.');
        } elseif ($exception instanceof RuntimeException) {
            flash('danger', $exception->getMessage());
        } else {
            error_log('DevConnect application error: ' . $exception->getMessage());
            flash('danger', 'The request could not be completed. Please try again later.');
        }
        $returnPage = (string) ($_POST['action'] ?? 'dashboard');
        switch ($returnPage) {
            case 'logout':
            case 'login':
                $returnPage = 'login';
                break;
            case 'register':
                $returnPage = 'register';
                break;
            case 'review_tf_student':
            case 'review_tf_student_payment':
            case 'update_tf_payment_settings':
            case 'delete_user':
            case 'delete_blocked_post_attempts':
                $returnPage = 'admin';
                break;
            case 'restore_tf_student_posting':
                $returnPage = 'moderation';
                break;
            case 'create_post':
            case 'toggle_post_reaction':
            case 'add_post_comment':
            case 'accept_tf_student_rules':
            case 'submit_tf_student_payment':
                $returnPage = 'talents';
                break;
            case 'community_save_settings':
                $returnPage = 'community-settings';
                break;
            case 'community_set_relation':
                $returnPage = 'community';
                break;
            case 'community_remove_relation':
                $returnPage = 'community-settings';
                break;
            case 'community_create_post':
            case 'community_edit_post':
            case 'community_delete_post':
            case 'community_add_comment':
            case 'community_edit_comment':
            case 'community_delete_comment':
            case 'community_toggle_reaction':
            case 'community_toggle_comment_reaction':
            case 'community_report':
                $returnPage = 'community';
                break;
            case 'community_authorize_identity':
            case 'community_moderate_remove':
            case 'community_suspend_user':
            case 'community_restore_user':
                $returnPage = 'community-moderation';
                break;
            case 'delete_post':
                $currentUser = current_user();
                if (($currentUser['role'] ?? '') === 'admin') {
                    $returnPage = (string) ($_POST['return_page'] ?? 'admin');
                    if (!in_array($returnPage, ['admin', 'moderation'], true)) {
                        $returnPage = 'admin';
                    }
                } else {
                    $returnPage = 'talents';
                }
                break;
            case 'start_chat':
                $returnPage = 'talents';
                break;
            case 'start_payment_chat':
            case 'start_moderation_chat':
                $returnPage = 'help-center';
                break;
            case 'start_report_chat':
                $returnPage = 'help-center';
                break;
            case 'manage_friendship':
                $returnPage = 'friends';
                break;
            case 'update_profile_bio':
            case 'update_profile_cover':
                $returnPage = 'profile';
                break;
            case 'verify_tf_student_chat_payment':
                $returnPage = 'messages';
                break;
            case 'send_message':
            case 'delete_message':
                $currentUser = current_user();
                $conversationId = (int) ($_POST['conversation_id'] ?? 0);
                $returnPage = $currentUser && is_support_conversation_for_user($conversationId, $currentUser)
                    ? 'help-center'
                    : 'messages';
                break;
            case 'create_request':
            case 'update_request':
                $returnPage = 'requests';
                break;
            case 'file_manager_upload':
            case 'file_manager_create_folder':
            case 'file_manager_delete':
                $returnPage = 'file-manager';
                break;
            default:
                $returnPage = 'dashboard';
        }
        $redirectQuery = [];
        if (in_array($returnPage, ['messages', 'help-center'], true)) {
            $conversationId = (int) ($_POST['conversation_id'] ?? 0);
            if ($conversationId > 0) {
                $redirectQuery['conversation_id'] = $conversationId;
            }
        }
        redirect($returnPage, $redirectQuery);
    }
}

if (!is_logged_in() && !in_array($page, ['home', 'login', 'register'], true)) {
    $page = 'login';
}

$logoPath = APP_ROOT . '/assets/images/Student Support Connected Badge.png';
$logoMtime = is_file($logoPath) ? filemtime($logoPath) : false;
$logoVersion = $logoMtime === false ? '0' : (string) $logoMtime;

switch ($page) {
    case 'home':
        $content = '<main class="public-home">' .
            '<header class="public-nav"><a class="public-brand" href="/IT_support/index.php"><img class="public-brand-logo" src="/IT_support/assets/images/Student%20Support%20Connected%20Badge.png?v=' . $logoVersion . '" alt="Student Support Connected"><span>DevConnect</span></a><nav><a href="#features">How it helps</a><a href="/IT_support/index.php?page=login">Sign in</a><a class="public-nav-cta" href="/IT_support/index.php?page=register">Join the community <i class="bi bi-arrow-up-right"></i></a></nav></header>' .
            '<section class="landing-hero"><div class="landing-copy"><img class="landing-badge" src="/IT_support/assets/images/Student%20Support%20Connected%20Badge.png?v=' . $logoVersion . '" alt="Student Support Connected — learn and grow together"><span class="landing-kicker"><span class="online-dot"></span> STUDENTS HELPING STUDENTS</span><h1>Learn together.<br><span>Grow through</span> sharing.</h1><p>Discover what talented fellow students can teach, connect directly with TF-students, and find support for your next step.</p><div class="landing-actions"><a class="landing-primary" href="/IT_support/index.php?page=register">Join DevConnect <i class="bi bi-arrow-right"></i></a><a class="landing-secondary" href="/IT_support/index.php?page=login">Sign in to your portal</a></div><div class="landing-proof"><span><i class="bi bi-stars"></i> Skills shared by students</span><span><i class="bi bi-chat-heart"></i> Peer-to-peer conversations</span></div></div><div class="landing-visual"><div class="visual-glow"></div><div class="preview-window"><div class="preview-topbar"><span class="preview-dots"><i></i><i></i><i></i></span><span>DevConnect community</span><span class="preview-online">● Learning together</span></div><div class="preview-body"><aside class="preview-sidebar"><span class="preview-logo">D</span><span class="preview-nav active"><i class="bi bi-stars"></i></span><span class="preview-nav"><i class="bi bi-chat-dots-fill"></i></span><span class="preview-nav"><i class="bi bi-people-fill"></i></span></aside><div class="preview-content"><div class="preview-greeting"><small>STUDENT TALENT BOARD</small><strong>Share what you know.</strong></div><div class="preview-metrics"><div><small>Discover</small><b><i class="bi bi-lightbulb"></i></b><strong>Find new skills</strong></div><div><small>Connect</small><b><i class="bi bi-chat-left-text"></i></b><strong>Learn from peers</strong></div></div><div class="preview-conversation"><span class="preview-avatar">T</span><div><strong>TF-student talent post</strong><small>Helpful knowledge, shared by students.</small></div><i class="bi bi-arrow-up-right"></i></div><div class="preview-progress"><span>Our purpose</span><strong><i></i> Student growth</strong><div><i></i></div></div></div></div></div><div class="floating-note"><span><i class="bi bi-check-lg"></i></span><div><strong>Your skills matter</strong><small>Share them with your community</small></div></div></div></section>' .
            '<section class="landing-features" id="features"><div class="features-intro"><span class="eyebrow">BUILT FOR STUDENTS</span><h2>Knowledge grows<br>when we share it.</h2></div><article><span class="feature-icon"><i class="bi bi-stars"></i></span><h3>Show what you can do</h3><p>TF-students can share their strengths, skills, and helpful knowledge in posts.</p></article><article><span class="feature-icon"><i class="bi bi-search-heart"></i></span><h3>Find peer support</h3><p>Students can explore TF-student posts and find someone with the skills they need.</p></article><article><span class="feature-icon"><i class="bi bi-chat-square-heart"></i></span><h3>Start a conversation</h3><p>Message TF-students directly to ask questions and learn from one another.</p></article></section>' .
            '<footer class="landing-footer"><span>DevConnect · A community for student growth</span><a href="/IT_support/index.php?page=login">Already have an account? Sign in</a></footer>' .
            '</main>';
        render_shell('DevConnect | Student Support', $content, 'home');
        break;

    case 'login':
        $content = '<div class="auth-shell premium-auth">' .
            '<div class="auth-panel">' .
            '<div class="auth-hero">' .
            '<img class="auth-logo" src="/IT_support/assets/images/Student%20Support%20Connected%20Badge.png?v=' . $logoVersion . '" alt="Student Support Connected badge">' .
            '<div class="eyebrow">Student support portal</div>' .
            '<h1>DevConnect</h1>' .
            '<p>Learn from your peers, share your strengths, and build a supportive community for students.</p>' .
            '<div class="feature-list"><span>Share your skills</span><span>Discover talent</span><span>Message peers</span></div>' .
            '</div>' .
            '<div class="auth-card">' .
            '<div class="eyebrow">Secure access</div>' .
            '<h2>Sign in to DevConnect</h2>' .
            '<p class="secondary-text">Continue learning and connecting with your student community.</p>' .
            '<form method="post" class="mt-4">' .
            '<input type="hidden" name="action" value="login">' .
            '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">' .
            '<div class="mb-3"><label class="form-label" for="login-email">Email address</label><input id="login-email" class="form-control auth-input" type="email" name="email" autocomplete="username" placeholder="you@example.com" required></div>' .
            '<div class="mb-3"><label class="form-label" for="login-password">Password</label><div class="password-field"><input id="login-password" class="form-control auth-input" type="password" name="password" autocomplete="current-password" placeholder="Enter your password" required><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button></div></div>' .
            '<button class="btn btn-primary" type="submit">Sign in</button>' .
            '</form>' .
            '<div class="auth-footer"><span>Need an account?</span> <a href="/IT_support/index.php?page=register">Create one</a></div>' .
            '<a class="btn auth-back" href="/IT_support/index.php?page=home"><i class="bi bi-arrow-left"></i> Back to website</a>' .
            '</div>' .
            '</div>' .
            '</div>';
        render_shell('Welcome back', $content, 'dashboard');
        break;

    case 'register':
        $departmentOptions = '';
        foreach (college_department_options() as $departmentValue => $departmentLabel) {
            $departmentOptions .= '<option value="' . htmlspecialchars($departmentValue, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($departmentLabel, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $content = '<div class="auth-shell premium-auth">' .
            '<div class="auth-panel auth-panel-register">' .
            '<div class="auth-hero">' .
            '<div class="brand-badge">D</div>' .
            '<div class="eyebrow">Create your account</div>' .
            '<h1>Welcome to DevConnect</h1>' .
            '<p>Join a peer-learning community where students can discover new skills and TF-students can share what they know.</p>' .
            '<div class="feature-list"><span>Student community</span><span>Share your strengths</span><span>Peer messaging</span></div>' .
            '</div>' .
            '<div class="auth-card">' .
            '<div class="eyebrow">Register</div>' .
            '<h2>Create your account</h2>' .
            '<form method="post" enctype="multipart/form-data" class="mt-4">' .
            '<input type="hidden" name="action" value="register">' .
            '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">' .
            '<div class="row g-3"><div class="col-md-6"><label class="form-label" for="register-first-name">First name</label><input id="register-first-name" class="form-control auth-input" type="text" name="first_name" autocomplete="given-name" required></div><div class="col-md-6"><label class="form-label" for="register-last-name">Last name</label><input id="register-last-name" class="form-control auth-input" type="text" name="last_name" autocomplete="family-name" required></div></div>' .
            '<div class="mb-3 mt-3"><label class="form-label" for="register-role">I am joining as</label><select id="register-role" class="form-select auth-input" name="role" required><option value="student">Student — I want to discover and learn</option><option value="tf_student">TF-student — I want to share what I am good at</option></select><small class="form-text">TF-students need admin account approval, must accept the posting rules, and must have their one-time ₱20 payment verified before posting.</small></div>' .
            '<div class="mb-3"><label class="form-label" for="register-department">Course</label><select id="register-department" class="form-select auth-input" name="college_department" required><option value="">Select your course</option>' . $departmentOptions . '</select></div>' .
            '<div class="mb-3"><label class="form-label" for="register-profile-photo">Profile photo <span class="text-muted">(optional; JPG, PNG, or WebP, max 5 MB)</span></label><input id="register-profile-photo" class="form-control auth-input" type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp"></div>' .
            '<div class="mb-3"><label class="form-label" for="register-email">Email address</label><input id="register-email" class="form-control auth-input" type="email" name="email" autocomplete="email" required></div>' .
            '<div class="row g-3"><div class="col-md-6"><label class="form-label" for="register-password">Password</label><div class="password-field"><input id="register-password" class="form-control auth-input" type="password" name="password" autocomplete="new-password" minlength="12" required><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button></div></div><div class="col-md-6"><label class="form-label" for="register-confirm-password">Confirm password</label><div class="password-field"><input id="register-confirm-password" class="form-control auth-input" type="password" name="confirm_password" autocomplete="new-password" minlength="12" required><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button></div></div></div>' .
            '<button class="btn btn-primary mt-4" type="submit">Create account</button>' .
            '</form>' .
            '<div class="auth-footer"><span>Already registered?</span> <a href="/IT_support/index.php?page=login">Log in</a></div>' .
            '</div>' .
            '</div>' .
            '</div>';
        render_shell('Register account', $content, 'dashboard');
        break;

    case 'talents':
        require_login();
        $user = current_user();
        $pdo = get_db();
        $moderationWarningCount = ($user['role'] ?? '') === 'tf_student'
            ? get_tf_student_warning_count($pdo, (int) $user['id'])
            : 0;
        $posts = $pdo->query(
            "SELECT p.id, p.user_id, p.title, p.description, p.created_at, u.first_name, u.last_name,
                    u.profile_photo_path, u.profile_photo_mime
             FROM talent_posts p
             INNER JOIN users u ON u.id = p.user_id
             WHERE u.role = 'tf_student' AND u.approval_status = 'approved'
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT 100"
        )->fetchAll();

        $visiblePosts = [];
        foreach ($posts as $post) {
            $moderationReason = detect_prohibited_talent_content((string) $post['title'], (string) $post['description']);
            if (
                $moderationReason !== null
                && (($user['role'] ?? '') !== 'tf_student' || (int) $post['user_id'] !== (int) $user['id'])
            ) {
                continue;
            }
            $post['_moderation_reason'] = $moderationReason;
            $visiblePosts[] = $post;
        }

        $reactionsByPost = [];
        $commentsByPost = [];
        if ($visiblePosts !== []) {
            $postIds = array_map(static function (array $post): int {
                return (int) $post['id'];
            }, $visiblePosts);
            $postPlaceholders = implode(',', array_fill(0, count($postIds), '?'));

            $reactionQuery = $pdo->prepare(
                "SELECT r.post_id, r.user_id, r.reaction_type, u.first_name, u.last_name
                 FROM talent_post_reactions r
                 INNER JOIN users u ON u.id = r.user_id
                 WHERE r.post_id IN ({$postPlaceholders})
                 ORDER BY r.created_at, r.user_id"
            );
            $reactionQuery->execute($postIds);
            foreach ($reactionQuery->fetchAll() as $reaction) {
                $reactionPostId = (int) $reaction['post_id'];
                if (!isset($reactionsByPost[$reactionPostId])) {
                    $reactionsByPost[$reactionPostId] = ['count' => 0, 'names' => [], 'by_type' => [], 'reacted' => null];
                }
                $reactionsByPost[$reactionPostId]['count']++;
                $reactionType = (string) $reaction['reaction_type'];
                $reactionsByPost[$reactionPostId]['names'][] = talent_reaction_types()[$reactionType]['emoji'] . ' ' . $reaction['first_name'] . ' ' . $reaction['last_name'];
                $reactionsByPost[$reactionPostId]['by_type'][$reactionType] = ($reactionsByPost[$reactionPostId]['by_type'][$reactionType] ?? 0) + 1;
                if ((int) $reaction['user_id'] === (int) $user['id']) {
                    $reactionsByPost[$reactionPostId]['reacted'] = $reactionType;
                }
            }

            $commentQuery = $pdo->prepare(
                "SELECT c.id, c.post_id, c.parent_comment_id, c.body, c.created_at, u.id AS user_id, u.first_name, u.last_name
                 FROM talent_post_comments c
                 INNER JOIN users u ON u.id = c.user_id
                 WHERE c.post_id IN ({$postPlaceholders})
                 ORDER BY c.created_at, c.id"
            );
            $commentQuery->execute($postIds);
            foreach ($commentQuery->fetchAll() as $comment) {
                $commentsByPost[(int) $comment['post_id']][(int) ($comment['parent_comment_id'] ?? 0)][] = $comment;
            }
        }

        $postCards = '';
        foreach ($visiblePosts as $post) {
            $author = htmlspecialchars($post['first_name'] . ' ' . $post['last_name'], ENT_QUOTES, 'UTF-8');
            $profileUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => 'tf-profile',
                'user_id' => (int) $post['user_id'],
            ]);
            $avatarMarkup = !empty($post['profile_photo_path']) && !empty($post['profile_photo_mime'])
                ? '<img class="talent-avatar" src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'tf-profile-photo',
                    'user_id' => (int) $post['user_id'],
                ]), ENT_QUOTES, 'UTF-8') . '" alt="">'
                : '<span class="talent-avatar">' . htmlspecialchars(strtoupper(substr($post['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
            $moderationWarning = $post['_moderation_reason'] !== null
                ? '<div class="alert alert-warning" role="alert">Na-flag ng system ang post na ito bilang posibleng lumalabag sa community rules. Hindi ito nakikita ng ibang students. Pakibago o burahin ito.</div>'
                : '';
            $postCards .= '<article class="talent-card">' . $moderationWarning . '<div class="talent-card-heading"><a class="talent-avatar-link" href="' . htmlspecialchars($profileUrl, ENT_QUOTES, 'UTF-8') . '" aria-label="View ' . $author . '\'s profile">' . $avatarMarkup . '</a><div><strong><a class="talent-profile-name" href="' . htmlspecialchars($profileUrl, ENT_QUOTES, 'UTF-8') . '">' . $author . '</a></strong><small>TF-student · ' . htmlspecialchars($post['created_at'], ENT_QUOTES, 'UTF-8') . '</small></div></div><h3>' . htmlspecialchars($post['title'], ENT_QUOTES, 'UTF-8') . '</h3><p>' . nl2br(htmlspecialchars($post['description'], ENT_QUOTES, 'UTF-8')) . '</p>';
            $postId = (int) $post['id'];
            $postReactions = $reactionsByPost[$postId] ?? ['count' => 0, 'names' => [], 'by_type' => [], 'reacted' => null];
            $postComments = $commentsByPost[$postId] ?? [];
            $reactionTypes = talent_reaction_types();
            $reactionNames = $postReactions['names'] !== []
                ? htmlspecialchars(implode(', ', $postReactions['names']), ENT_QUOTES, 'UTF-8')
                : 'No reactions yet.';
            $reactionSummary = '';
            foreach ($postReactions['by_type'] as $reactionType => $reactionCount) {
                $reactionSummary .= '<span class="talent-reaction-count" title="' . htmlspecialchars($reactionTypes[$reactionType]['label'], ENT_QUOTES, 'UTF-8') . '">' . $reactionTypes[$reactionType]['emoji'] . ' ' . (int) $reactionCount . '</span>';
            }
            $currentReaction = $postReactions['reacted'];
            $reactionButton = $currentReaction !== null ? $reactionTypes[$currentReaction]['label'] : 'Like';
            $reactionEmoji = $currentReaction !== null ? $reactionTypes[$currentReaction]['emoji'] : '👍';
            $commentCount = 0;
            foreach ($postComments as $threadComments) {
                $commentCount += count($threadComments);
            }
            $socialMarkup = '<section class="talent-social"><div class="talent-social-summary"><details class="talent-reaction-list"><summary><span class="talent-reaction-counts">' . $reactionSummary . '</span><span class="visually-hidden">' . (int) $postReactions['count'] . ' reactions</span></summary><p>' . $reactionNames . '</p></details><a class="talent-comment-link" href="#post-comments-' . $postId . '"><i class="bi bi-chat"></i> ' . $commentCount . ' ' . ($commentCount === 1 ? 'comment' : 'comments') . '</a></div><div class="talent-social-actions"><form method="post" class="talent-reaction-picker"><input type="hidden" name="action" value="toggle_post_reaction"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="post_id" value="' . $postId . '"><button class="talent-reaction-button' . ($currentReaction !== null ? ' reacted' : '') . '" type="button" aria-expanded="false"><span aria-hidden="true">' . $reactionEmoji . '</span> ' . htmlspecialchars($reactionButton, ENT_QUOTES, 'UTF-8') . '</button><div class="talent-reaction-menu" role="group" aria-label="Choose a reaction" hidden>';
            foreach ($reactionTypes as $reactionType => $reaction) {
                $socialMarkup .= '<button type="submit" name="reaction_type" value="' . htmlspecialchars($reactionType, ENT_QUOTES, 'UTF-8') . '" aria-label="' . htmlspecialchars($reaction['label'], ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($reaction['label'], ENT_QUOTES, 'UTF-8') . '">' . $reaction['emoji'] . '</button>';
            }
            $socialMarkup .= '</div></form><a class="talent-comment-link" href="#post-comments-' . $postId . '"><i class="bi bi-chat"></i> Comment</a></div><div class="talent-comments" id="post-comments-' . $postId . '">';
            if ($commentCount === 0) {
                $socialMarkup .= '<p class="talent-no-comments">No comments yet. Start the conversation.</p>';
            } else {
                $socialMarkup .= render_talent_comment_threads($postComments, 0, $postId, csrf_token());
            }
            $socialMarkup .= '<form method="post" class="talent-comment-form"><input type="hidden" name="action" value="add_post_comment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="post_id" value="' . $postId . '"><label class="visually-hidden" for="comment-' . $postId . '">Write a comment</label><textarea class="form-control" id="comment-' . $postId . '" name="body" rows="2" maxlength="2000" placeholder="Write a comment..." required></textarea><button class="btn btn-primary btn-sm" type="submit">Comment</button></form></div></section>';
            $postActions = '';
            if (($user['role'] ?? '') === 'tf_student' && (int) $post['user_id'] === (int) $user['id']) {
                $postActions .= '<form method="post" class="talent-delete-form" data-confirm="Delete this talent post? Students will no longer see it."><input type="hidden" name="action" value="delete_post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="post_id" value="' . (int) $post['id'] . '"><button class="btn btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i> Delete post</button></form>';
            }
            if ($postActions !== '') {
                $postCards .= '<div class="talent-card-actions">' . $postActions . '</div>';
            }
            $postCards .= $socialMarkup;
            $postCards .= '</article>';
        }

        $createPostForm = '';
        $postingSteps = '';
        $postingStatus = '';
        $paymentContactSection = '';
        if (($user['role'] ?? '') === 'tf_student') {
            $paymentSettingsQuery = $pdo->query('SELECT recipient_name, gcash_number, qr_path FROM tf_payment_settings WHERE id = 1 LIMIT 1');
            $paymentSettingsForContact = $paymentSettingsQuery->fetch() ?: [];
            $contactPaymentQuery = $pdo->prepare('SELECT status, admin_note, submitted_at FROM tf_student_payments WHERE user_id = ? LIMIT 1');
            $contactPaymentQuery->execute([(int) $user['id']]);
            $contactPayment = $contactPaymentQuery->fetch() ?: [];
            $contactPaymentStatus = (string) ($contactPayment['status'] ?? '');
            $defaultQrPath = APP_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'gcash-payment-qr.jpg';
            $gcashNumber = trim((string) ($paymentSettingsForContact['gcash_number'] ?? ''));
            $gcashQrVisible = !empty($paymentSettingsForContact['qr_path']) || is_file($defaultQrPath);
            if ($contactPaymentStatus !== 'approved') {
                $paymentContactSection = '<section class="posting-gate payment-contact-gate"><div class="posting-gate-heading"><span class="eyebrow">GCash payment details</span><h2>One-time TF-student posting fee: ₱20</h2><p>Send the payment using the number or QR below. Then message the admin with your payment screenshot so it can be verified.</p></div><div class="payment-contact-details"><div><p class="payment-contact-number"><strong>GCash number:</strong> <span>' . htmlspecialchars($gcashNumber, ENT_QUOTES, 'UTF-8') . '</span></p>';
                if (!empty($paymentSettingsForContact['recipient_name'])) {
                    $paymentContactSection .= '<p><strong>Account name:</strong> ' . htmlspecialchars((string) $paymentSettingsForContact['recipient_name'], ENT_QUOTES, 'UTF-8') . '</p>';
                }
                $paymentContactSection .= '<form method="post" class="payment-support-form"><input type="hidden" name="action" value="start_payment_chat"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><button class="btn btn-primary" type="submit"><i class="bi bi-chat-dots me-1"></i> Message admin and send payment screenshot</button></form></div>';
                if ($gcashQrVisible) {
                    $qrUrl = app_base_path() . '/index.php?page=tf-payment-qr';
                    $paymentContactSection .= '<img class="payment-qr-image" src="' . htmlspecialchars($qrUrl, ENT_QUOTES, 'UTF-8') . '" alt="GCash payment QR code">';
                }
                $paymentContactSection .= '</div><p class="small text-muted mb-0 mt-3">In Messages, attach a screenshot of the successful GCash transfer. Do not send your GCash PIN or password.</p></section>';
            }

            $rulesQuery = $pdo->prepare('SELECT rules_version FROM tf_student_rules WHERE user_id = ? LIMIT 1');
            $rulesQuery->execute([(int) $user['id']]);
            $rulesAccepted = (int) $rulesQuery->fetchColumn() === 1;
            if (!$rulesAccepted) {
                    $rules = [
                        ['title' => 'Keep posts helpful and student-focused', 'body' => 'Share skills, learning resources, and offers to help fellow students. Keep your title and description respectful and relevant to the student community.'],
                        ['title' => 'No sexual or explicit content', 'body' => 'Do not post sexual, pornographic, explicit, or sexually exploitative material, requests, or links.'],
                        ['title' => 'No threats, harassment, or hate', 'body' => 'Do not threaten, bully, harass, discriminate against, or reveal another person’s private information.'],
                        ['title' => 'No illegal or dangerous activity', 'body' => 'Do not promote illegal activity, illegal drugs, weapons, violence, or instructions that could put people at risk.'],
                        ['title' => 'No scams, spam, or deceptive claims', 'body' => 'Do not post fraud, impersonation, repeated advertising, or false claims about your skills or services.'],
                        ['title' => 'Respect the community', 'body' => 'Posts that break these rules may be removed, and accounts may lose posting access or be suspended.'],
                    ];
                    $ruleCards = '';
                    foreach ($rules as $index => $rule) {
                        $ruleCards .= '<article class="posting-rule-step" data-rule-step><span class="eyebrow">Rule ' . ($index + 1) . ' of ' . count($rules) . '</span><h3>' . htmlspecialchars($rule['title'], ENT_QUOTES, 'UTF-8') . '</h3><p>' . htmlspecialchars($rule['body'], ENT_QUOTES, 'UTF-8') . '</p>';
                        if ($index === count($rules) - 1) {
                            $ruleCards .= '<label class="form-check posting-rules-check"><input class="form-check-input" type="checkbox" name="accept_rules" value="1" required><span class="form-check-label">I have read and agree to follow these rules.</span></label>';
                        }
                        $ruleCards .= '</article>';
                    }
                    $nextStepDescription = ($user['approval_status'] ?? 'pending') === 'approved'
                        ? 'After you finish, you can continue to the one-time ₱20 payment step.'
                        : 'After you finish, an administrator must approve your account before you can pay and post.';
                    $postingSteps = '<section class="posting-gate" id="posting-rules"><div class="posting-gate-heading"><span class="eyebrow">Before you post</span><h2>Community posting rules</h2><p>Read each rule using Next. ' . $nextStepDescription . '</p></div><form method="post" class="posting-rule-card" data-rules-wizard data-step-count="' . count($rules) . '">' . $ruleCards . '<input type="hidden" name="action" value="accept_tf_student_rules"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><div class="posting-rule-controls"><span data-rule-progress>Rule 1 of ' . count($rules) . '</span><button class="btn btn-outline-primary" type="button" data-rule-next>Next <i class="bi bi-arrow-right"></i></button><button class="btn btn-primary" type="submit" data-rule-done>Done <i class="bi bi-check-lg"></i></button></div></form></section>';
            } elseif (($user['approval_status'] ?? 'pending') !== 'approved') {
                $postingStatus = '<div class="alert alert-warning" role="status">Rules accepted. Your TF-student account is waiting for administrator approval. Payment and posting unlock after approval.</div>';
            } else {
                    $paymentSettings = $paymentSettingsForContact;
                    $payment = $contactPayment;
                    $paymentStatus = (string) ($payment['status'] ?? '');
                    if ($paymentStatus !== 'approved') {
                        $paymentInstructions = '<div class="posting-payment-info"><p>Use the GCash details above, then attach your payment screenshot in the admin conversation. The admin will verify it before posting is unlocked.</p>';
                        $paymentInstructions .= '</div>';
                        if ($paymentStatus === 'pending') {
                            $postingStatus = '<section class="posting-gate"><div class="posting-gate-heading"><span class="eyebrow">Payment submitted</span><h2>Waiting for admin verification</h2><p>Your ₱20 proof was submitted on ' . htmlspecialchars((string) $payment['submitted_at'], ENT_QUOTES, 'UTF-8') . '. You will be notified after it is reviewed.</p></div>' . $paymentInstructions . '</section>';
                        } else {
                            $rejectionNote = $paymentStatus === 'rejected' && !empty($payment['admin_note'])
                                ? '<div class="alert alert-danger" role="alert">Admin note: ' . htmlspecialchars($payment['admin_note'], ENT_QUOTES, 'UTF-8') . '</div>'
                                : '';
                            $paymentConfigured = !empty($paymentSettings['gcash_number']) || !empty($paymentSettings['qr_path']) || is_file($defaultQrPath);
                            $paymentForm = $paymentConfigured
                                ? '<form method="post" enctype="multipart/form-data" class="posting-payment-form"><input type="hidden" name="action" value="submit_tf_student_payment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><label class="form-label" for="gcash-reference">GCash reference number (optional)</label><input class="form-control" id="gcash-reference" name="reference_number" maxlength="120"><label class="form-label mt-3" for="payment-proof">Payment screenshot (JPG, PNG, or WebP; max 5 MB)</label><input class="form-control" id="payment-proof" name="payment_proof" type="file" accept="image/jpeg,image/png,image/webp" required><button class="btn btn-primary mt-3" type="submit">Submit payment proof</button></form>'
                                : '<div class="alert alert-warning" role="status">The admin has not added GCash payment details yet. Please check again later.</div>';
                            $postingStatus = '<section class="posting-gate"><div class="posting-gate-heading"><span class="eyebrow">Posting access · Step 2 of 2</span><h2>Pay ₱20 once to unlock posting</h2></div>' . $paymentInstructions . $rejectionNote . $paymentForm . '</section>';
                        }
                    } else {
                        $createPostForm = '<section class="talent-compose"><div><span class="eyebrow">Share your strengths</span><h2>What are you good at?</h2><p>Write a helpful post so other students can discover what you know. Sexual or explicit content, threats, harassment, illegal activity, and scams are not allowed.</p></div><form method="post"><input type="hidden" name="action" value="create_post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><label class="form-label" for="talent-title">Post title</label><input class="form-control" id="talent-title" name="title" maxlength="160" required placeholder="For example: I can help with algebra"><label class="form-label mt-3" for="talent-description">What can you share?</label><textarea class="form-control" id="talent-description" name="description" rows="4" maxlength="5000" required placeholder="Describe your skills, experience, or how you can help another student."></textarea><button class="btn btn-primary mt-3" type="submit"><i class="bi bi-plus-lg me-1"></i> Publish post</button></form></section>';
                }
            }
            if ($moderationWarningCount >= 3) {
                $postingStatus = '<section class="posting-gate"><div class="posting-gate-heading"><span class="eyebrow">Posting access paused</span><h2>Posting locked after 3 warnings</h2><p>An administrator must review your account before posting is restored. You can still message the admin; no additional payment is required for this review.</p></div><form method="post"><input type="hidden" name="action" value="start_moderation_chat"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><button class="btn btn-primary" type="submit"><i class="bi bi-chat-dots me-1"></i> Message admin to request review</button></form></section>';
                $createPostForm = '';
            }
        }
        $intro = ($user['role'] ?? '') === 'tf_student'
            ? '<span class="eyebrow">Your student community</span><h1>Talent posts</h1><p>' . (($user['approval_status'] ?? 'pending') === 'approved' ? 'Share your strengths and help fellow students learn something new.' : 'Your account must be approved by an administrator before you can publish talent posts.') . '</p>'
            : '<span class="eyebrow">Learn from your peers</span><h1>Discover TF-students</h1><p>Explore what fellow students are good at, then start a private conversation to learn more.</p>';
        $content = '<section class="talent-page"><header class="talent-page-heading">' . $intro . '</header>' . $postingStatus . $postingSteps . $paymentContactSection . $createPostForm . '<div class="talent-feed-heading"><h2>Community posts</h2><span>' . count($posts) . ' recent posts</span></div><div class="talent-feed">' . ($postCards !== '' ? $postCards : '<div class="talent-empty"><i class="bi bi-stars"></i><h3>No talent posts yet</h3><p>TF-student posts will appear here when they share what they know.</p></div>') . '</div></section>';
        render_shell('Discover student talents', $content, 'talents');
        break;

    case 'tf-profile':
        require_login();
        $profileViewer = current_user();
        $profileUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
            ? (int) $_GET['user_id']
            : 0;
        if ($profileUserId < 1) {
            http_response_code(404);
            exit('TF-student profile not found.');
        }

        $pdo = get_db();
        $profileQuery = $pdo->prepare(
            "SELECT id, role, first_name, last_name, email, bio, college_department, created_at,
                    profile_photo_path, profile_photo_mime, cover_photo_path, cover_photo_mime
             FROM users
             WHERE id = ? AND role = 'tf_student' AND approval_status = 'approved'
             LIMIT 1"
        );
        $profileQuery->execute([$profileUserId]);
        $profile = $profileQuery->fetch();
        if (!$profile) {
            http_response_code(404);
            exit('TF-student profile not found.');
        }
        $profileFriendship = get_student_friendship($pdo, (int) $profileViewer['id'], $profileUserId);
        $profileFriendControls = in_array($profileViewer['role'] ?? '', ['student', 'tf_student'], true)
            ? render_friendship_controls(
                (int) $profileViewer['id'],
                $profileUserId,
                $profileFriendship ? (string) $profileFriendship['status'] : null,
                $profileFriendship ? (int) $profileFriendship['requested_by'] : 0,
                false
            )
            : '';
        if ($profileFriendship && $profileFriendship['status'] === 'accepted') {
            $profileHiddenQuery = $pdo->prepare(
                'SELECT 1 FROM hidden_student_friends WHERE owner_user_id = ? AND hidden_user_id = ? LIMIT 1'
            );
            $profileHiddenQuery->execute([(int) $profileViewer['id'], $profileUserId]);
            $profileIsHidden = (bool) $profileHiddenQuery->fetchColumn();
            $profileFriendControls = in_array($profileViewer['role'] ?? '', ['student', 'tf_student'], true)
                ? render_friendship_controls(
                    (int) $profileViewer['id'],
                    $profileUserId,
                    (string) $profileFriendship['status'],
                    (int) $profileFriendship['requested_by'],
                    $profileIsHidden
                )
                : '';
        }

        $profilePostsQuery = $pdo->prepare(
            'SELECT id, title, description, created_at FROM talent_posts WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 1000'
        );
        $profilePostsQuery->execute([$profileUserId]);
        $profilePosts = array_values(array_filter(
            $profilePostsQuery->fetchAll(),
            static function (array $profilePost): bool {
                return detect_prohibited_talent_content(
                    (string) $profilePost['title'],
                    (string) $profilePost['description']
                ) === null;
            }
        ));
        $profilePostCount = count($profilePosts);
        $postsPerPage = 30;
        $profilePage = isset($_GET['page_num']) && is_scalar($_GET['page_num'])
            ? max(1, (int) $_GET['page_num'])
            : 1;
        $profilePageCount = max(1, (int) ceil($profilePostCount / $postsPerPage));
        $profilePage = min($profilePage, $profilePageCount);
        $postOffset = ($profilePage - 1) * $postsPerPage;
        $profilePosts = array_slice($profilePosts, $postOffset, $postsPerPage);

        $profileMessageButton = ($profileViewer['role'] ?? '') === 'student'
            ? '<form method="post" class="tf-profile-message-form"><input type="hidden" name="action" value="start_chat"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="tf_student_id" value="' . $profileUserId . '"><button class="btn btn-primary" type="submit"><i class="bi bi-chat-dots me-1"></i> Message TF-student</button></form>'
            : '';
        $profilePostCards = '';
        foreach ($profilePosts as $profilePost) {
            $profilePostCards .= '<article class="talent-card"><small class="tf-profile-post-date">TF-student · ' . htmlspecialchars((string) $profilePost['created_at'], ENT_QUOTES, 'UTF-8') . '</small><h2>' . htmlspecialchars((string) $profilePost['title'], ENT_QUOTES, 'UTF-8') . '</h2><p>' . nl2br(htmlspecialchars((string) $profilePost['description'], ENT_QUOTES, 'UTF-8')) . '</p></article>';
        }

        $profilePagination = '';
        if ($profilePageCount > 1) {
            $profilePagination = '<nav class="tf-profile-pagination" aria-label="Profile post pages">';
            if ($profilePage > 1) {
                $profilePagination .= '<a class="btn btn-outline-primary" href="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'tf-profile',
                    'user_id' => $profileUserId,
                    'page_num' => $profilePage - 1,
                ]), ENT_QUOTES, 'UTF-8') . '">Previous</a>';
            }
            $profilePagination .= '<span>Page ' . $profilePage . ' of ' . $profilePageCount . '</span>';
            if ($profilePage < $profilePageCount) {
                $profilePagination .= '<a class="btn btn-outline-primary" href="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'tf-profile',
                    'user_id' => $profileUserId,
                    'page_num' => $profilePage + 1,
                ]), ENT_QUOTES, 'UTF-8') . '">Next</a>';
            }
            $profilePagination .= '</nav>';
        }

        $profileIsOwner = (int) $profileViewer['id'] === $profileUserId;
        $profileAvatarUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => 'student-profile-photo',
            'user_id' => $profileUserId,
        ]);
        $communityProfileContent = render_community_profile_content($profileUserId, $profileIsOwner);
        $talentPostMarkup = '<section class="profile-talent-history"><h3>Skills and services</h3>'
            . ($profilePostCards !== ''
                ? '<div class="profile-talent-list">' . $profilePostCards . '</div>' . $profilePagination
                : '<div class="profile-empty-state">No talent posts to show yet.</div>')
            . '</section>';
        $profileActions = '<div class="profile-button-group">' . $profileMessageButton . $profileFriendControls . '</div>';
        $content = render_student_profile_page(
            $profile,
            $profileUserId,
            $profileAvatarUrl,
            $profileIsOwner,
            $profileActions,
            $talentPostMarkup . $communityProfileContent['posts'],
            $communityProfileContent['photos'],
            render_profile_friends_preview($profileUserId)
        );
        render_shell('TF-student profile', $content, 'talents');
        break;

    case 'student-profile':
        require_login();
        $profileViewer = current_user();
        $profileUserId = isset($_GET['user_id']) && (is_string($_GET['user_id']) || is_numeric($_GET['user_id']))
            ? (int) $_GET['user_id']
            : 0;
        if ($profileUserId < 1) {
            http_response_code(404);
            exit('Student profile not found.');
        }
        $pdo = get_db();
        $profileQuery = $pdo->prepare(
            "SELECT id, role, first_name, last_name, email, bio, college_department, created_at,
                    profile_photo_path, profile_photo_mime, cover_photo_path, cover_photo_mime
             FROM users
             WHERE id = ? AND role = 'student'
             LIMIT 1"
        );
        $profileQuery->execute([$profileUserId]);
        $profile = $profileQuery->fetch();
        if (!$profile) {
            http_response_code(404);
            exit('Student profile not found.');
        }

        $profileFriendship = get_student_friendship($pdo, (int) $profileViewer['id'], $profileUserId);
        $profileIsHidden = false;
        if ($profileFriendship && $profileFriendship['status'] === 'accepted') {
            $profileHiddenQuery = $pdo->prepare(
                'SELECT 1 FROM hidden_student_friends WHERE owner_user_id = ? AND hidden_user_id = ? LIMIT 1'
            );
            $profileHiddenQuery->execute([(int) $profileViewer['id'], $profileUserId]);
            $profileIsHidden = (bool) $profileHiddenQuery->fetchColumn();
        }
        $profileFriendControls = in_array($profileViewer['role'] ?? '', ['student', 'tf_student'], true)
            ? render_friendship_controls(
                (int) $profileViewer['id'],
                $profileUserId,
                $profileFriendship ? (string) $profileFriendship['status'] : null,
                $profileFriendship ? (int) $profileFriendship['requested_by'] : 0,
                $profileIsHidden
            )
            : '';
        $profileIsOwner = (int) $profileViewer['id'] === $profileUserId;
        $profileAvatarUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => 'student-profile-photo',
            'user_id' => $profileUserId,
        ]);
        $communityProfileContent = render_community_profile_content($profileUserId, $profileIsOwner);
        $profileActions = '<div class="profile-button-group">' . $profileFriendControls . '</div>';
        $content = render_student_profile_page(
            $profile,
            $profileUserId,
            $profileAvatarUrl,
            $profileIsOwner,
            $profileActions,
            $communityProfileContent['posts'],
            $communityProfileContent['photos'],
            render_profile_friends_preview($profileUserId)
        );
        render_shell('Student profile', $content, 'friends');
        break;

    case 'friends':
        require_login();
        $user = current_user();
        if (!in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
            redirect('dashboard');
        }
        $viewerId = (int) $user['id'];
        $directoryQuery = get_db()->prepare(
            "SELECT u.id, u.role, u.first_name, u.last_name, u.college_department,
                    u.profile_photo_path, u.profile_photo_mime,
                    f.status AS friendship_status, f.requested_by,
                    h.hidden_user_id
             FROM users u
             LEFT JOIN student_friendships f
               ON ((f.user_one_id = ? AND f.user_two_id = u.id)
                   OR (f.user_two_id = ? AND f.user_one_id = u.id))
             LEFT JOIN hidden_student_friends h
               ON h.owner_user_id = ? AND h.hidden_user_id = u.id
             WHERE u.id <> ?
               AND (u.role = 'student' OR (u.role = 'tf_student' AND u.approval_status = 'approved'))
             ORDER BY u.first_name, u.last_name, u.id"
        );
        $directoryQuery->execute([$viewerId, $viewerId, $viewerId, $viewerId]);
        $directoryUsers = $directoryQuery->fetchAll();
        $directoryCards = '';
        $incomingCount = 0;
        $visibleFriendCount = 0;
        foreach ($directoryUsers as $directoryUser) {
            $targetId = (int) $directoryUser['id'];
            $friendshipStatus = $directoryUser['friendship_status'] !== null
                ? (string) $directoryUser['friendship_status']
                : null;
            $requestedBy = (int) ($directoryUser['requested_by'] ?? 0);
            $isHidden = !empty($directoryUser['hidden_user_id']);
            if ($friendshipStatus === 'pending' && $requestedBy !== $viewerId) {
                $friendState = 'incoming';
                $incomingCount++;
            } elseif ($friendshipStatus === 'pending') {
                $friendState = 'outgoing';
            } elseif ($friendshipStatus === 'accepted' && $isHidden) {
                $friendState = 'hidden';
            } elseif ($friendshipStatus === 'accepted') {
                $friendState = 'friend';
                $visibleFriendCount++;
            } else {
                $friendState = 'available';
            }
            $targetProfilePage = $directoryUser['role'] === 'tf_student' ? 'tf-profile' : 'student-profile';
            $targetProfileUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => $targetProfilePage,
                'user_id' => $targetId,
            ]);
            $avatar = !empty($directoryUser['profile_photo_path']) && !empty($directoryUser['profile_photo_mime'])
                ? '<img class="friend-card-avatar" src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'student-profile-photo',
                    'user_id' => $targetId,
                ]), ENT_QUOTES, 'UTF-8') . '" alt="">'
                : '<span class="friend-card-avatar friend-card-avatar-fallback">'
                    . htmlspecialchars(strtoupper(substr((string) $directoryUser['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8')
                    . '</span>';
            $targetName = htmlspecialchars($directoryUser['first_name'] . ' ' . $directoryUser['last_name'], ENT_QUOTES, 'UTF-8');
            $targetDepartment = trim((string) ($directoryUser['college_department'] ?? ''));
            $targetMeta = htmlspecialchars(display_role((string) $directoryUser['role']), ENT_QUOTES, 'UTF-8');
            if ($targetDepartment !== '') {
                $targetMeta .= ' · ' . htmlspecialchars($targetDepartment, ENT_QUOTES, 'UTF-8');
            }
            $controls = render_friendship_controls($viewerId, $targetId, $friendshipStatus, $requestedBy, $isHidden);
            $directoryCards .= '<article class="friend-card" data-friend-card data-friend-state="' . $friendState . '">'
                . '<a class="friend-card-profile" href="' . htmlspecialchars($targetProfileUrl, ENT_QUOTES, 'UTF-8') . '">'
                . $avatar . '<span class="friend-card-details"><strong>' . $targetName . '</strong><small>' . $targetMeta . '</small></span></a>'
                . '<div class="friend-card-actions">' . $controls . '</div></article>';
        }
        $friendCounts = get_student_friend_counts($viewerId);
        $friendRequests = $incomingCount > 0 ? '<span class="friend-filter-count">' . $incomingCount . '</span>' : '';
        $content = '<section class="friends-page"><header class="friends-page-heading"><div><span class="eyebrow">Connect with classmates</span><h1>Friends</h1><p>Find students and TF-students, send requests, and manage your connections.</p></div>'
            . render_friend_counts($friendCounts) . '</header>'
            . '<div class="friends-toolbar"><label class="friend-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" data-friend-search placeholder="Search by name or department" aria-label="Search students"></label>'
            . '<div class="friend-filters" role="group" aria-label="Filter students"><button class="btn btn-sm btn-primary active" type="button" data-friend-filter="all">Everyone</button><button class="btn btn-sm btn-outline-secondary" type="button" data-friend-filter="requests">Requests ' . $friendRequests . '</button><button class="btn btn-sm btn-outline-secondary" type="button" data-friend-filter="friends">My friends <span class="friend-filter-count">' . $visibleFriendCount . '</span></button></div></div>'
            . '<div class="friends-directory" data-friends-directory>' . ($directoryCards !== ''
                ? $directoryCards
                : '<div class="friend-directory-empty"><i class="bi bi-people"></i><h2>No students to show yet</h2><p>New student and approved TF-student accounts will appear here.</p></div>')
            . '</div><div class="friend-directory-empty" data-friends-no-results hidden><h2>No matching students</h2><p>Try a different name or filter.</p></div></section>';
        render_shell('Friends', $content, 'friends');
        break;

    case 'messages':
    case 'help-center':
        require_login();
        $user = current_user();
        if ($user === null) {
            redirect('login');
        }
        $userRole = (string) ($user['role'] ?? '');
        $supportOnly = $page === 'help-center';
        if ($supportOnly && !in_array($userRole, ['student', 'tf_student'], true)) {
            redirect('messages');
        }
        $conversations = get_conversation_list($supportOnly);
        $hasExplicitConversation = isset($_GET['conversation_id']) && (int) $_GET['conversation_id'] > 0;
        $selectedConversationId = isset($_GET['conversation_id']) ? (int) $_GET['conversation_id'] : 0;
        if ($selectedConversationId === 0 && !empty($conversations)) {
            $selectedConversationId = (int) $conversations[0]['id'];
        }
        $selectedConversation = null;
        foreach ($conversations as $conversation) {
            if ((int) $conversation['id'] === $selectedConversationId) {
                $selectedConversation = $conversation;
                break;
            }
        }
        if ($selectedConversationId > 0 && !$selectedConversation) {
            http_response_code(404);
            $selectedConversationId = 0;
        }
        if ($selectedConversationId > 0) {
            mark_conversation_messages_read($selectedConversationId, $user);
        }
        $messages = $selectedConversationId > 0 ? get_conversation_messages($selectedConversationId) : [];
        if ($user['role'] === 'admin') {
            $recipientId = (int) ($selectedConversation['user_id'] ?? 0);
        } elseif ($user['role'] === 'tf_student') {
            $recipientId = $selectedConversation
                ? ((int) $selectedConversation['user_id'] === (int) $user['id']
                    ? (int) $selectedConversation['admin_id']
                    : (int) $selectedConversation['user_id'])
                : 0;
        } else {
            $recipientId = (int) ($selectedConversation['admin_id'] ?? admin_user_id() ?? 0);
        }

        $conversationMarkup = '';
        foreach ($conversations as $conversation) {
            $participant = ($user['role'] === 'admin' || $user['role'] === 'tf_student')
                ? ($conversation['participant_name'] ?? 'Student')
                : ($conversation['participant_name'] ?? 'Support');
            $isActive = $selectedConversationId === (int) $conversation['id'];
            $lastMessage = htmlspecialchars((string) ($conversation['last_message'] ?? 'No messages yet'), ENT_QUOTES, 'UTF-8');
            $participant = htmlspecialchars((string) $participant, ENT_QUOTES, 'UTF-8');
            $initial = htmlspecialchars(strtoupper(substr((string) $participant, 0, 1)), ENT_QUOTES, 'UTF-8');
            $participantAvatar = !empty($conversation['participant_photo_path']) && !empty($conversation['participant_photo_mime'])
                ? '<img class="conversation-avatar" src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'profile-photo',
                    'user_id' => (int) ($conversation['participant_id'] ?? 0),
                ]), ENT_QUOTES, 'UTF-8') . '" alt="">'
                : '<span class="conversation-avatar">' . $initial . '</span>';
            $conversationUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => $page,
                'conversation_id' => (int) $conversation['id'],
            ]);
            $conversationMarkup .= '<a class="conversation-item ' . ($isActive ? 'active' : '') . '" href="' . htmlspecialchars($conversationUrl, ENT_QUOTES, 'UTF-8') . '">' . $participantAvatar . '<span class="conversation-copy"><strong>' . $participant . '</strong><small>' . $lastMessage . '</small></span></a>';
        }

        $messageMarkup = '';
        foreach ($messages as $message) {
            $isMine = (int) $message['sender_id'] === (int) $user['id'];
            $senderName = htmlspecialchars(($message['first_name'] ?? 'User') . ' ' . ($message['last_name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $senderAvatar = !empty($message['profile_photo_path']) && !empty($message['profile_photo_mime'])
                ? '<img class="message-sender-avatar" src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'profile-photo',
                    'user_id' => (int) ($message['sender_user_id'] ?? 0),
                ]), ENT_QUOTES, 'UTF-8') . '" alt="">'
                : '<span class="message-sender-avatar message-sender-avatar-fallback">' . htmlspecialchars(strtoupper(substr((string) ($message['first_name'] ?? 'U'), 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
            $deleteControl = '';
            if ($user['role'] === 'admin' || $isMine) {
                $deleteControl = '<form method="post" class="message-delete-form" data-confirm="Delete this message? This cannot be undone."><input type="hidden" name="action" value="delete_message"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="message_id" value="' . (int) $message['id'] . '"><input type="hidden" name="conversation_id" value="' . (int) $message['conversation_id'] . '"><input type="hidden" name="return_page" value="' . htmlspecialchars($page, ENT_QUOTES, 'UTF-8') . '"><button class="message-delete" type="submit" aria-label="Delete message" title="Delete"><i class="bi bi-trash"></i></button></form>';
            }
            $messageMarkup .= '<div class="message-row ' . ($isMine ? 'mine' : '') . '" data-message-id="' . (int) $message['id'] . '"><div class="bubble"><div class="bubble-actions"><button class="message-reply" type="button" aria-label="Reply to message from ' . $senderName . '" title="Reply"><i class="bi bi-reply-fill"></i></button>' . $deleteControl . '</div><div class="bubble-meta">' . $senderAvatar . '<span>' . $senderName . ' <span>· ' . htmlspecialchars($message['created_at'], ENT_QUOTES, 'UTF-8') . '</span></span></div><div class="bubble-body">' . nl2br(htmlspecialchars((string) $message['body'], ENT_QUOTES, 'UTF-8')) . '</div>' . (!empty($message['attachment_path']) ? '<a href="/IT_support/index.php?page=attachment&amp;id=' . (int) $message['id'] . '" class="attachment-link">Download ' . htmlspecialchars((string) ($message['attachment_name'] ?? 'attachment'), ENT_QUOTES, 'UTF-8') . '</a>' : '') . '</div></div>';
        }

        $chatName = $selectedConversation
            ? (string) ($selectedConversation['participant_name'] ?? 'Conversation')
            : ($user['role'] === 'admin' ? 'Select a conversation' : 'Select a conversation');
        $chatName = htmlspecialchars($chatName, ENT_QUOTES, 'UTF-8');
        $chatAvatarMarkup = $selectedConversation && !empty($selectedConversation['participant_photo_path']) && !empty($selectedConversation['participant_photo_mime'])
            ? '<img class="conversation-avatar large" src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                'page' => 'profile-photo',
                'user_id' => (int) ($selectedConversation['participant_id'] ?? 0),
            ]), ENT_QUOTES, 'UTF-8') . '" alt="">'
            : '<span class="conversation-avatar large">' . htmlspecialchars(strtoupper(substr($chatName, 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
        $adminOwnsConversation = $userRole === 'admin' && $selectedConversation && (int) $selectedConversation['admin_id'] === (int) $user['id'];
        $isPaymentSupportConversation = $adminOwnsConversation
            && ($selectedConversation['title'] ?? '') === 'TF-student payment support'
            && ($selectedConversation['participant_role'] ?? '') === 'tf_student';
        $composerMarkup = '<form class="chat-composer" method="post" enctype="multipart/form-data">'
            . '<input type="hidden" name="action" value="send_message">'
            . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="conversation_id" value="' . $selectedConversationId . '">'
            . '<input type="hidden" name="recipient_id" value="' . $recipientId . '">'
            . '<input type="hidden" name="return_page" value="' . htmlspecialchars($page, ENT_QUOTES, 'UTF-8') . '">'
            . '<div class="composer-field"><textarea class="form-control" name="message" rows="2" placeholder="Write a message..." aria-label="Message"></textarea>'
            . '<div class="composer-tools"><label class="attach-control" title="Attach a file"><i class="bi bi-paperclip"></i>'
            . '<input type="file" name="attachment" aria-label="Attach a file"></label>'
            . '<span class="composer-hint">Enter to send · Shift + Enter for a new line</span>'
            . '<button class="btn btn-primary send-button" type="submit" aria-label="Send message"><i class="bi bi-send-fill"></i></button>'
            . '</div></div></form>';
        if ($userRole === 'tf_student' && $selectedConversationId === 0) {
            $composerMarkup = $supportOnly
                ? '<div class="alert alert-info m-3" role="status">Select Contact admin above to start a private support conversation.</div>'
                : '<div class="alert alert-info m-3" role="status">To send your GCash payment screenshot to an admin, open the payment-support conversation from the Talent posts page.</div>';
        } elseif ($userRole === 'admin' && $selectedConversationId > 0 && !$adminOwnsConversation) {
            $composerMarkup = '<div class="alert alert-info m-3" role="status">You can review this conversation and delete any message in it.</div>';
        } elseif ($userRole === 'student' && $recipientId === 0) {
            $composerMarkup = '<div class="alert alert-info m-3" role="status">'
                . 'Choose a TF-student from Discover TF-students to start a conversation.'
                . '</div>';
        }
        $paymentVerificationMarkup = $isPaymentSupportConversation
            ? '<div class="payment-chat-review"><p>Review the latest image sent by the TF-student. Only verify after confirming the ₱20 GCash transfer.</p><form method="post" data-confirm="Confirm the GCash payment from the latest student image? This unlocks posting for this account."><input type="hidden" name="action" value="verify_tf_student_chat_payment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="conversation_id" value="' . $selectedConversationId . '"><button class="btn btn-sm btn-success" type="submit"><i class="bi bi-check-circle me-1"></i> Verify latest payment screenshot</button></form></div>'
            : '';
        $chatSubtitle = ($selectedConversation['title'] ?? '') === 'Report to admin'
            ? ($user['role'] === 'admin' ? 'Student report' : 'Private report to admin')
            : (($selectedConversation['title'] ?? '') === 'TF-student payment support'
            ? ($user['role'] === 'admin' ? 'TF-student payment support' : 'Payment support with admin')
            : (($selectedConversation['title'] ?? '') === 'TF-student moderation review'
                ? ($user['role'] === 'admin' ? 'TF-student posting review' : 'Posting access review with admin')
                : ($selectedConversationId > 0
                    ? ($supportOnly ? 'Private administrator support' : 'Private student conversation')
                    : ($supportOnly ? 'Private administrator support' : 'Peer learning, one message at a time'))));
        $helpCenterHeading = $supportOnly
                ? '<section class="help-center-page-heading"><div><span class="eyebrow">Private support</span><h1>System Administrators</h1><p>Contact administrators for help or reports here, separate from your student Messages.</p></div><form method="post"><input type="hidden" name="action" value="start_report_chat"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><button class="btn btn-primary" type="submit"><i class="bi bi-chat-dots-fill me-1"></i> Contact admin</button></form></section>'
                : '';
        $emptyConversationsMarkup = $supportOnly
                ? '<div class="conversation-empty">No support conversations yet. Select Contact admin to start one.</div>'
                : '<div class="conversation-empty">No conversations yet.</div>';
        $content = $helpCenterHeading . '<div class="messenger-shell" data-page="' . htmlspecialchars($page, ENT_QUOTES, 'UTF-8') . '" data-csrf="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '" data-conversation-id="' . $selectedConversationId . '" data-conversation-explicit="' . ($hasExplicitConversation ? 'true' : 'false') . '"><aside class="conversation-sidebar"><div class="conversation-heading"><div><span class="eyebrow">' . ($supportOnly ? 'Support inbox' : 'Inbox') . '</span><h4>' . ($supportOnly ? 'Help Center' : 'Messages') . ' <span class="conversation-count">' . count($conversations) . '</span></h4></div><span class="inbox-action"><i class="bi bi-pencil-square"></i></span></div><label class="conversation-search"><i class="bi bi-search"></i><input type="search" id="conversation-search" placeholder="Search conversations" aria-label="Search conversations"></label><div class="conversation-list">' . ($conversationMarkup ?: $emptyConversationsMarkup) . '</div></aside><section class="chat-panel"><div class="chat-header"><div class="chat-contact"><button class="conversation-back-button" type="button" data-messenger-back aria-label="Back to conversations"><i class="bi bi-arrow-left"></i></button>' . $chatAvatarMarkup . '<div><strong>' . $chatName . '</strong><small>' . $chatSubtitle . '</small></div></div><div class="chat-actions"><button type="button" aria-label="Conversation details"><i class="bi bi-info-circle"></i></button></div></div>' . $paymentVerificationMarkup . '<div id="message-thread" class="chat-thread">' . ($messageMarkup ?: '<div class="chat-empty"><span class="empty-icon"><i class="bi bi-chat-square-text"></i></span><strong>No messages yet</strong><p>Send a message to start your conversation.</p></div>') . '</div>' . $composerMarkup . '</section></div>';
        render_shell($supportOnly ? 'Help Center' : 'Messages', $content, $page);
        break;

    case 'requests':
        require_login();
        $rows = list_requests_for_user();
        $requestRows = '';
        foreach ($rows as $row) {
            $requestRows .= '<tr><td>#' . (int) $row['id'] . '</td><td>' . htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($row['priority'], ENT_QUOTES, 'UTF-8') . '</td><td><span class="status-badge ' . htmlspecialchars(str_replace(' ', '-', strtolower((string) $row['status'])), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') . '</span></td><td>' . htmlspecialchars($row['created_at'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }

        $content = '<div class="card shadow-sm"><div class="card-body"><div class="d-flex justify-content-between align-items-center"><h3 class="mb-0">System requests</h3></div><form method="post" class="mt-4"><input type="hidden" name="action" value="create_request"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><div class="row g-3"><div class="col-md-4"><label class="form-label">Request title</label><input class="form-control" type="text" name="title" required></div><div class="col-md-4"><label class="form-label">Priority</label><select class="form-select" name="priority"><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></select></div></div><div class="mt-3"><label class="form-label">Project description</label><textarea class="form-control" rows="4" name="description" required></textarea></div><button class="btn btn-primary mt-3" type="submit">Submit request</button></form></div></div><div class="card shadow-sm mt-4"><div class="card-body"><h4>Recent requests</h4><table class="table"><thead><tr><th>ID</th><th>Title</th><th>Priority</th><th>Status</th><th>Created</th></tr></thead><tbody>' . $requestRows . '</tbody></table></div></div>';
        render_shell('My System Requests', $content, 'requests');
        break;

    case 'moderation':
        require_admin();
        $moderationStudentsQuery = get_db()->query(
            "SELECT m.user_id, m.warning_count, m.updated_at,
                    u.first_name, u.last_name, u.email,
                    (SELECT a.details FROM audit_logs a
                     WHERE a.user_id = m.user_id AND a.action = 'content_moderation_block'
                     ORDER BY a.id DESC LIMIT 1) AS last_warning
             FROM tf_student_moderation m
             INNER JOIN users u ON u.id = m.user_id
             WHERE u.role = 'tf_student' AND m.warning_count > 0
             ORDER BY m.warning_count DESC, m.updated_at DESC"
        );
        $moderationStudentRows = '';
        foreach ($moderationStudentsQuery->fetchAll() as $moderationStudent) {
            $warningCount = (int) $moderationStudent['warning_count'];
            $locked = $warningCount >= 3;
            $studentName = htmlspecialchars(
                (string) $moderationStudent['first_name'] . ' ' . (string) $moderationStudent['last_name'],
                ENT_QUOTES,
                'UTF-8'
            );
            $studentEmail = htmlspecialchars((string) $moderationStudent['email'], ENT_QUOTES, 'UTF-8');
            $lastWarning = htmlspecialchars((string) ($moderationStudent['last_warning'] ?? 'No warning details recorded.'), ENT_QUOTES, 'UTF-8');
            $restoreForm = $locked
                ? '<form method="post" data-confirm="Restore this TF-student’s posting access after your review?"><input type="hidden" name="action" value="restore_tf_student_posting"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . (int) $moderationStudent['user_id'] . '"><button class="btn btn-sm btn-success" type="submit">Restore posting</button></form>'
                : '<span class="text-muted">No action needed</span>';
            $moderationStudentRows .= '<tr><td>' . $studentName . '<br><small>' . $studentEmail . '</small></td><td>' . $warningCount . ' / 3</td><td>' . $lastWarning . '</td><td><span class="status-badge ' . ($locked ? 'rejected' : 'in-review') . '">' . ($locked ? 'Posting locked' : 'Warning issued') . '</span></td><td>' . htmlspecialchars((string) $moderationStudent['updated_at'], ENT_QUOTES, 'UTF-8') . '</td><td>' . $restoreForm . '</td></tr>';
        }
        $moderationContent = '<div class="card shadow-sm"><div class="card-body"><h3>TF-student posting warnings</h3><p class="text-muted">Each detected prohibited post adds one warning. At 3 warnings, the student cannot publish any more posts. Review the student’s request in Messages before restoring access. Restoring access clears the active warning count; the audit log keeps the warning and review history.</p><div class="table-responsive"><table class="table"><thead><tr><th>TF-student</th><th>Warnings</th><th>Latest warning</th><th>Posting status</th><th>Last updated (UTC)</th><th>Admin review</th></tr></thead><tbody>' . ($moderationStudentRows !== '' ? $moderationStudentRows : '<tr><td colspan="6">No TF-students have received content warnings.</td></tr>') . '</tbody></table></div><p class="small text-muted mb-0">The filter checks sexual/explicit terms, a limited set of illegal-sale phrases, and bomb/explosive threats describing placement or use. It is heuristic and may flag harmless wording or miss other violations. Check the conversation and review the reported content before restoring posting access.</p></div></div>' . render_flagged_talent_posts('moderation');
        render_shell('Posting warnings', $moderationContent, 'moderation');
        break;

    case 'admin':
        require_admin();
        $students = get_user_list();
        $requests = list_requests_for_user();
        $adminStats = get_dashboard_stats();
        $pendingTfStudents = array_values(array_filter($students, static function (array $student): bool {
            return $student['role'] === 'tf_student' && $student['approval_status'] === 'pending';
        }));
        $pendingTfStudentRows = '';
        foreach ($pendingTfStudents as $student) {
            $escapedName = htmlspecialchars($student['first_name'] . ' ' . $student['last_name'], ENT_QUOTES, 'UTF-8');
            $escapedEmail = htmlspecialchars($student['email'], ENT_QUOTES, 'UTF-8');
            $escapedDepartment = htmlspecialchars((string) ($student['college_department'] ?? 'Not specified'), ENT_QUOTES, 'UTF-8');
            $pendingTfStudentRows .= '<tr><td>' . $escapedName . '</td><td>' . $escapedEmail . '</td><td>' . $escapedDepartment . '</td><td>' . htmlspecialchars($student['created_at'], ENT_QUOTES, 'UTF-8') . '</td><td><div class="d-flex gap-2"><form method="post"><input type="hidden" name="action" value="review_tf_student"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . (int) $student['id'] . '"><input type="hidden" name="approval_status" value="approved"><button type="submit" class="btn btn-sm btn-success">Approve</button></form><form method="post" data-confirm="Reject this TF-student account?"><input type="hidden" name="action" value="review_tf_student"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . (int) $student['id'] . '"><input type="hidden" name="approval_status" value="rejected"><button type="submit" class="btn btn-sm btn-outline-danger">Reject</button></form></div></td></tr>';
        }
        $paymentSettingsQuery = get_db()->query('SELECT recipient_name, gcash_number, qr_path FROM tf_payment_settings WHERE id = 1 LIMIT 1');
        $paymentSettings = $paymentSettingsQuery->fetch() ?: [];
        $defaultQrPath = APP_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'gcash-payment-qr.jpg';
        $paymentQrPreview = !empty($paymentSettings['qr_path']) || is_file($defaultQrPath)
            ? '<img class="payment-qr-image" src="' . htmlspecialchars(app_base_path() . '/index.php?page=tf-payment-qr', ENT_QUOTES, 'UTF-8') . '" alt="Current GCash QR code">'
            : '<p class="text-muted mb-0">No QR image uploaded yet.</p>';
        $paymentSettingsSection = '<div class="card shadow-sm mt-4"><div class="card-body"><h4>TF-student posting payment setup</h4><p>Set the GCash recipient information students will see. TF-students pay ₱20 once per account.</p>' . $paymentQrPreview . '<form method="post" enctype="multipart/form-data" class="mt-3"><input type="hidden" name="action" value="update_tf_payment_settings"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><div class="row g-3"><div class="col-md-5"><label class="form-label" for="gcash-recipient-name">GCash account name</label><input class="form-control" id="gcash-recipient-name" name="recipient_name" maxlength="120" value="' . htmlspecialchars((string) ($paymentSettings['recipient_name'] ?? ''), ENT_QUOTES, 'UTF-8') . '"></div><div class="col-md-5"><label class="form-label" for="gcash-recipient-number">GCash number</label><input class="form-control" id="gcash-recipient-number" name="gcash_number" maxlength="40" value="' . htmlspecialchars((string) ($paymentSettings['gcash_number'] ?? ''), ENT_QUOTES, 'UTF-8') . '"></div><div class="col-md-7"><label class="form-label" for="gcash-qr-upload">GCash QR image (JPG, PNG, WebP; max 5 MB)</label><input class="form-control" id="gcash-qr-upload" name="gcash_qr" type="file" accept="image/jpeg,image/png,image/webp"></div></div><button class="btn btn-primary mt-3" type="submit">Save GCash details</button></form></div></div>';
        $pendingPaymentQuery = get_db()->query(
            "SELECT p.user_id, p.reference_number, p.proof_path, p.status, p.submitted_at, u.first_name, u.last_name, u.email
             FROM tf_student_payments p
             INNER JOIN users u ON u.id = p.user_id
             WHERE p.status = 'pending' AND u.role = 'tf_student'
             ORDER BY p.submitted_at ASC"
        );
        $pendingPayments = $pendingPaymentQuery->fetchAll();
        $pendingPaymentCards = '';
        foreach ($pendingPayments as $pendingPayment) {
            $paymentUserId = (int) $pendingPayment['user_id'];
            $paymentProofUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => 'tf-payment-proof',
                'user_id' => $paymentUserId,
            ]);
            $paymentName = htmlspecialchars($pendingPayment['first_name'] . ' ' . $pendingPayment['last_name'], ENT_QUOTES, 'UTF-8');
            $paymentEmail = htmlspecialchars($pendingPayment['email'], ENT_QUOTES, 'UTF-8');
            $reference = trim((string) ($pendingPayment['reference_number'] ?? ''));
            $pendingPaymentCards .= '<article class="payment-review-card"><div><img class="payment-proof-image" src="' . htmlspecialchars($paymentProofUrl, ENT_QUOTES, 'UTF-8') . '" alt="Payment proof from ' . $paymentName . '"></div><div class="payment-review-details"><h5>' . $paymentName . '</h5><p>' . $paymentEmail . '<br>Submitted: ' . htmlspecialchars($pendingPayment['submitted_at'], ENT_QUOTES, 'UTF-8') . '<br>GCash reference: ' . htmlspecialchars($reference !== '' ? $reference : 'Not provided', ENT_QUOTES, 'UTF-8') . '</p><div class="d-flex flex-wrap gap-2"><form method="post"><input type="hidden" name="action" value="review_tf_student_payment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . $paymentUserId . '"><input type="hidden" name="payment_status" value="approved"><button class="btn btn-sm btn-success" type="submit">Verify payment</button></form><form method="post"><input type="hidden" name="action" value="review_tf_student_payment"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . $paymentUserId . '"><input type="hidden" name="payment_status" value="rejected"><input class="form-control form-control-sm mb-2" name="admin_note" maxlength="500" placeholder="Reason (optional)" aria-label="Reason for rejecting payment proof"><button class="btn btn-sm btn-outline-danger" type="submit">Reject proof</button></form></div></div></article>';
        }
        $paymentReviewSection = '<div class="card shadow-sm mt-4"><div class="card-body"><h4>TF-student payment proofs awaiting review</h4>' . ($pendingPaymentCards !== '' ? '<div class="payment-review-list">' . $pendingPaymentCards . '</div>' : '<p class="text-muted mb-0">No payment proofs are waiting for review.</p>') . '</div></div>';
        $contentModerationSection = render_flagged_talent_posts('admin');
        $blockedAttemptQuery = get_db()->prepare(
            'SELECT latest.created_at, latest.user_id, latest.ip_address, attempts.attempt_count
             FROM audit_logs latest
             INNER JOIN (
                 SELECT user_id, MAX(id) AS latest_id, COUNT(*) AS attempt_count
                 FROM audit_logs
                 WHERE action = ?
                 GROUP BY user_id
             ) attempts ON attempts.latest_id = latest.id
             ORDER BY latest.id DESC
             LIMIT 20'
        );
        $blockedAttemptQuery->execute(['content_moderation_block']);
        $blockedAttemptRows = '';
        foreach ($blockedAttemptQuery->fetchAll() as $blockedAttempt) {
            $blockedUserId = (int) ($blockedAttempt['user_id'] ?? 0);
            $blockedAttemptRows .= '<tr><td>' . htmlspecialchars((string) $blockedAttempt['created_at'], ENT_QUOTES, 'UTF-8')
                . '</td><td>TF-student #' . $blockedUserId
                . '</td><td>' . htmlspecialchars((string) ($blockedAttempt['ip_address'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8')
                . '</td><td>Attempt ' . (int) $blockedAttempt['attempt_count'] . '</td><td><form method="post" data-confirm="Delete all blocked attempt entries for TF-student #' . $blockedUserId . '? This cannot be undone."><input type="hidden" name="action" value="delete_blocked_post_attempts"><input type="hidden" name="csrf_token" value="'
                . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . $blockedUserId
                . '"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i>Delete</button></form></td></tr>';
        }
        $blockedAttemptSection = '<div class="card shadow-sm mt-4"><div class="card-body"><h5>Blocked post attempts</h5><p class="small text-muted">Attempts are grouped by TF-student account. Delete clears all blocked-attempt entries for that account; the admin deletion is recorded in the audit log.</p><div class="table-responsive"><table class="table"><thead><tr><th>Latest attempt (UTC)</th><th>Account</th><th>Source IP</th><th>Attempts</th><th>Action</th></tr></thead><tbody>' . ($blockedAttemptRows !== '' ? $blockedAttemptRows : '<tr><td colspan="5">No post attempts have been blocked.</td></tr>') . '</tbody></table></div></div></div>';
        $contentModerationSection .= $blockedAttemptSection;
        $securityAlertQuery = get_db()->prepare(
            "SELECT created_at, details, ip_address
             FROM audit_logs
             WHERE action = ?
             ORDER BY id DESC
             LIMIT 30"
        );
        $securityAlertQuery->execute(['security_alert']);
        $securityAlerts = $securityAlertQuery->fetchAll();
        $securityAlertRows = '';
        foreach ($securityAlerts as $securityAlert) {
            $securityAlertRows .= '<tr><td>' . htmlspecialchars((string) $securityAlert['created_at'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars((string) $securityAlert['details'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars((string) ($securityAlert['ip_address'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        $securityMonitoringSection = '<div class="card shadow-sm mt-4" id="security-alerts"><div class="card-body"><h4>Security monitoring alerts</h4><p class="text-muted">Recent suspicious request patterns, repeated failed logins, and rejected CSRF requests. These are indicators for review, not proof that an account or server was compromised. Only the latest 30 alerts are shown.</p><div class="table-responsive"><table class="table"><thead><tr><th>Time (UTC)</th><th>Detection</th><th>Source IP</th></tr></thead><tbody>' . ($securityAlertRows !== '' ? $securityAlertRows : '<tr><td colspan="3">No security alerts have been recorded.</td></tr>') . '</tbody></table></div></div></div>';
        $currentAdminId = (int) current_user()['id'];
        $userRows = '';
        foreach ($students as $student) {
            $accountName = htmlspecialchars($student['first_name'] . ' ' . $student['last_name'], ENT_QUOTES, 'UTF-8');
            $accountDepartment = htmlspecialchars((string) ($student['college_department'] ?? 'Not specified'), ENT_QUOTES, 'UTF-8');
            if ((int) $student['id'] === $currentAdminId) {
                $deleteCell = '<span class="text-muted">Current account</span>';
            } else {
                $deleteCell = '<form method="post" data-confirm="Delete ' . $accountName . '? Their posts, messages, and requests will also be removed."><input type="hidden" name="action" value="delete_user"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="user_id" value="' . (int) $student['id'] . '"><button class="btn btn-sm btn-outline-danger" type="submit">Delete</button></form>';
            }
            $userRows .= '<tr><td>' . $accountName . '</td><td>' . htmlspecialchars($student['email'], ENT_QUOTES, 'UTF-8') . '</td><td>' . $accountDepartment . '</td><td>' . htmlspecialchars(display_role($student['role']), ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars(ucfirst($student['approval_status']), ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($student['created_at'], ENT_QUOTES, 'UTF-8') . '</td><td>' . $deleteCell . '</td></tr>';
        }

        $requestRows = '';
        foreach ($requests as $request) {
            $requesterName = trim(
                (string) ($request['requester_first_name'] ?? '') . ' '
                . (string) ($request['requester_last_name'] ?? '')
            );
            $requesterDisplay = htmlspecialchars($requesterName !== '' ? $requesterName : 'Unknown student', ENT_QUOTES, 'UTF-8')
                . '<br><small class="text-muted">Student ID #' . (int) ($request['user_id'] ?? 0) . '</small>';
            $requestRows .= '<tr><td>#' . (int) $request['id'] . '</td><td>' . htmlspecialchars($request['title'], ENT_QUOTES, 'UTF-8') . '</td><td>' . $requesterDisplay . '</td><td><form method="post" class="d-flex gap-2"><input type="hidden" name="action" value="update_request_status"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="request_id" value="' . (int) $request['id'] . '"><select name="status" class="form-select form-select-sm"><option value="submitted" ' . (($request['status'] === 'submitted') ? 'selected' : '') . '>Submitted</option><option value="in_review" ' . (($request['status'] === 'in_review') ? 'selected' : '') . '>In review</option><option value="in_progress" ' . (($request['status'] === 'in_progress') ? 'selected' : '') . '>In progress</option><option value="completed" ' . (($request['status'] === 'completed') ? 'selected' : '') . '>Completed</option><option value="rejected" ' . (($request['status'] === 'rejected') ? 'selected' : '') . '>Rejected</option></select><button type="submit" class="btn btn-sm btn-primary">Save</button></form></td></tr>';
        }

        $activityLegend = '<div class="chart-legend"><span><span class="chart-swatch" style="background:#60a5fa"></span>New accounts</span><span><span class="chart-swatch" style="background:#c084fc"></span>Talent posts</span><span><span class="chart-swatch" style="background:#34d399"></span>Messages</span></div>';
        $departmentRegistrationQuery = get_db()->query(
            "SELECT college_department, COUNT(*) AS total
             FROM users
             WHERE role IN ('student', 'tf_student')
             GROUP BY college_department"
        );
        $departmentRegistrationCounts = [];
        foreach ($departmentRegistrationQuery->fetchAll() as $departmentRegistration) {
            $departmentKey = trim((string) ($departmentRegistration['college_department'] ?? ''));
            $departmentRegistrationCounts[$departmentKey] = (int) $departmentRegistration['total'];
        }
        $chartSection = '<div class="analytics-visuals"><article class="chart-card"><div class="chart-card-heading"><div><span class="eyebrow">Last 6 months</span><h2>Community activity</h2></div></div>' . $activityLegend . '<div class="activity-chart">' . render_admin_activity_chart(get_admin_activity_months()) . '</div></article><article class="chart-card"><div class="chart-card-heading"><div><span class="eyebrow">Right now</span><h2>Account mix</h2></div></div>' . render_admin_mix_chart((int) $adminStats['students'], (int) $adminStats['tf_students']) . '</article><article class="chart-card department-chart-card"><div class="chart-card-heading"><div><span class="eyebrow">All registrations</span><h2>Registrations by college / department</h2></div></div><p class="small text-muted mt-2">Student and TF-student accounts, including pending TF-student approvals.</p>' . render_admin_department_chart($departmentRegistrationCounts) . '</article></div>';
        $chartSection .= $paymentSettingsSection . $paymentReviewSection . $contentModerationSection . $securityMonitoringSection;
        $content = '<section class="admin-analytics"><div class="talent-page-heading"><span class="eyebrow">Community overview</span><h1>Admin analytics</h1><p>Monitor student participation, shared knowledge, and support activity.</p></div><div class="row g-3"><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>Students</span><strong>' . $adminStats['students'] . '</strong></div></div><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>TF-students</span><strong>' . $adminStats['tf_students'] . '</strong></div></div><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>Talent posts</span><strong>' . $adminStats['posts'] . '</strong></div></div><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>New users this month</span><strong>' . $adminStats['monthly_users'] . '</strong></div></div><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>Total requests</span><strong>' . $adminStats['total_requests'] . '</strong></div></div><div class="col-sm-6 col-xl-4"><div class="stat-card"><span>Messages</span><strong>' . $adminStats['messages'] . '</strong></div></div></div>' . $chartSection . '<div class="card shadow-sm mt-4"><div class="card-body"><h4>TF-student approval requests</h4><div class="table-responsive"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Department</th><th>Registered</th><th>Decision</th></tr></thead><tbody>' . ($pendingTfStudentRows !== '' ? $pendingTfStudentRows : '<tr><td colspan="5">No TF-student accounts are waiting for approval.</td></tr>') . '</tbody></table></div></div></div><div class="card shadow-sm mt-4"><div class="card-body"><h4>All user accounts</h4><div class="table-responsive"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Department</th><th>Role</th><th>Approval</th><th>Created</th><th>Actions</th></tr></thead><tbody>' . ($userRows !== '' ? $userRows : '<tr><td colspan="7">No accounts yet.</td></tr>') . '</tbody></table></div></div></div><div class="card shadow-sm mt-4"><div class="card-body"><h4>All student requests</h4><div class="table-responsive"><table class="table"><thead><tr><th>ID</th><th>Title</th><th>Student</th><th>Status</th></tr></thead><tbody>' . ($requestRows !== '' ? $requestRows : '<tr><td colspan="4">No requests yet.</td></tr>') . '</tbody></table></div></div></div>';
        render_shell('Administrator dashboard', $content, 'admin');
        break;

    case 'file-manager':
        require_admin();
        $relativePath = !isset($_GET['path']) || is_string($_GET['path']) ? (string) ($_GET['path'] ?? '') : "\0";
        try {
            $directory = file_manager_path($relativePath);
        } catch (RuntimeException $exception) {
            http_response_code(404);
            exit(htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Unable to list the selected folder.');
        }

        $folderRows = '';
        $fileRows = '';
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }

            $entryPath = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_link($entryPath)) {
                continue;
            }
            $escapedEntry = htmlspecialchars($entry, ENT_QUOTES, 'UTF-8');
            if (is_dir($entryPath)) {
                $childPath = $relativePath === '' ? $entry : $relativePath . '/' . $entry;
                $folderUrl = app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'file-manager',
                    'path' => $childPath,
                ]);
                $deleteForm = '<form method="post" class="file-manager-delete-form" data-confirm="Delete empty folder ' . $escapedEntry . '?"><input type="hidden" name="action" value="file_manager_delete"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="path" value="' . htmlspecialchars($relativePath, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="file_name" value="' . $escapedEntry . '"><button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Delete empty folder ' . $escapedEntry . '"><i class="bi bi-trash"></i></button></form>';
                $folderRows .= '<tr><td><i class="bi bi-folder-fill text-warning me-2"></i><a href="' . htmlspecialchars($folderUrl, ENT_QUOTES, 'UTF-8') . '">' . $escapedEntry . '</a></td><td>Folder</td><td>—</td><td>' . $deleteForm . '</td></tr>';
                continue;
            }
            if (!is_file($entryPath)) {
                continue;
            }

            $downloadUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => 'file-manager',
                'path' => $relativePath,
                'download' => $entry,
            ]);
            $size = filesize($entryPath);
            $displaySize = $size === false ? 'Unavailable' : number_format($size / 1024, 1) . ' KB';
            $deleteForm = '<form method="post" class="file-manager-delete-form" data-confirm="Delete ' . $escapedEntry . '? This cannot be undone."><input type="hidden" name="action" value="file_manager_delete"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="path" value="' . htmlspecialchars($relativePath, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="file_name" value="' . $escapedEntry . '"><button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Delete ' . $escapedEntry . '"><i class="bi bi-trash"></i></button></form>';
            $fileRows .= '<tr><td><i class="bi bi-file-earmark me-2"></i><a href="' . htmlspecialchars($downloadUrl, ENT_QUOTES, 'UTF-8') . '">' . $escapedEntry . '</a></td><td>File</td><td>' . $displaySize . '</td><td>' . $deleteForm . '</td></tr>';
        }

        $parentPath = '';
        if ($relativePath !== '') {
            $segments = explode('/', str_replace('\\', '/', $relativePath));
            array_pop($segments);
            $parentPath = implode('/', $segments);
        }
        $breadcrumbs = '<a href="' . htmlspecialchars(app_base_path() . '/index.php?page=file-manager', ENT_QUOTES, 'UTF-8') . '">Home</a>';
        $breadcrumbPath = '';
        foreach ($relativePath === '' ? [] : explode('/', str_replace('\\', '/', $relativePath)) as $segment) {
            $breadcrumbPath = $breadcrumbPath === '' ? $segment : $breadcrumbPath . '/' . $segment;
            $breadcrumbs .= ' <span class="text-muted">/</span> <a href="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query(['page' => 'file-manager', 'path' => $breadcrumbPath]), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($segment, ENT_QUOTES, 'UTF-8') . '</a>';
        }

        $content = '<div class="card shadow-sm"><div class="card-body"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3"><div><span class="eyebrow">Private admin storage</span><h3 class="mb-2">File manager</h3><div class="file-manager-breadcrumbs">' . $breadcrumbs . '</div></div><span class="badge text-bg-secondary">Admin only</span></div><div class="row g-3 mt-3"><div class="col-lg-7"><form method="post" enctype="multipart/form-data" class="file-manager-action"><input type="hidden" name="action" value="file_manager_upload"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="path" value="' . htmlspecialchars($relativePath, ENT_QUOTES, 'UTF-8') . '"><label class="form-label" for="file-manager-upload">Upload a file (max 10 MB)</label><div class="d-flex gap-2"><input class="form-control" id="file-manager-upload" type="file" name="file" required><button class="btn btn-primary" type="submit">Upload</button></div></form></div><div class="col-lg-5"><form method="post" class="file-manager-action"><input type="hidden" name="action" value="file_manager_create_folder"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="path" value="' . htmlspecialchars($relativePath, ENT_QUOTES, 'UTF-8') . '"><label class="form-label" for="file-manager-folder">Create folder</label><div class="d-flex gap-2"><input class="form-control" id="file-manager-folder" type="text" name="folder_name" maxlength="80" pattern="[A-Za-z0-9 _.-]{1,80}" required><button class="btn btn-outline-primary" type="submit">Create</button></div></form></div></div><div class="table-responsive mt-4"><table class="table file-manager-table"><thead><tr><th>Name</th><th>Type</th><th>Size</th><th>Actions</th></tr></thead><tbody>' . ($relativePath !== '' ? '<tr><td><i class="bi bi-arrow-up me-2"></i><a href="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query(['page' => 'file-manager', 'path' => $parentPath]), ENT_QUOTES, 'UTF-8') . '">Parent folder</a></td><td>—</td><td>—</td><td>—</td></tr>' : '') . ($folderRows ?: '') . ($fileRows ?: '') . ($folderRows === '' && $fileRows === '' ? '<tr><td colspan="4" class="text-center py-4">This folder is empty.</td></tr>' : '') . '</tbody></table></div><p class="small text-muted mt-3 mb-0">Files are kept in private server storage and downloads are available only to administrators.</p></div></div>';
        render_shell('File manager', $content, 'file-manager');
        break;

    case 'profile':
        require_login();
        $user = current_user();
        if (!$user) {
            redirect('login');
        }
        $isStudentAccount = in_array($user['role'] ?? '', ['student', 'tf_student'], true);
        $csrf = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
        $profilePhotoUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => 'profile-photo',
            'user_id' => (int) $user['id'],
        ]);
        $profilePhotoPreview = !empty($user['profile_photo_path']) && !empty($user['profile_photo_mime'])
            ? '<img class="profile-edit-avatar" src="' . htmlspecialchars($profilePhotoUrl, ENT_QUOTES, 'UTF-8') . '" alt="Current profile photo">'
            : '<span class="profile-edit-avatar profile-facebook-avatar-fallback" aria-hidden="true">'
                . htmlspecialchars(strtoupper(substr((string) $user['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
        $profileEditMarkup = '<section class="profile-edit-section" id="profile-edit"><div class="profile-section-heading"><div><h2>Edit profile</h2><p>Update your profile and account settings.</p></div></div>'
            . '<div class="profile-edit-grid"><article class="profile-facebook-card profile-edit-card" id="profile-edit-photo"><h3>Profile photo</h3><p>Upload a JPG, PNG, or WebP image up to 5 MB.</p><div class="profile-edit-preview-row">' . $profilePhotoPreview
            . '<form method="post" enctype="multipart/form-data"><input type="hidden" name="action" value="update_profile_photo"><input type="hidden" name="csrf_token" value="' . $csrf . '"><label class="visually-hidden" for="profile-photo-upload">Choose a profile photo</label><input class="form-control" id="profile-photo-upload" type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp" required><button class="profile-blue-button mt-3" type="submit">Save profile photo</button></form></div></article>';

        if ($isStudentAccount) {
            $coverPreview = !empty($user['cover_photo_path']) && !empty($user['cover_photo_mime'])
                ? '<img src="' . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'student-cover-photo',
                    'user_id' => (int) $user['id'],
                ]), ENT_QUOTES, 'UTF-8') . '" alt="Current cover photo">'
                : '<div class="profile-cover-placeholder"><i class="bi bi-image" aria-hidden="true"></i><span>No cover photo yet</span></div>';
            $profileEditMarkup .= '<article class="profile-facebook-card profile-edit-card" id="profile-edit-cover"><h3>Cover photo</h3><p>Upload a JPG, PNG, or WebP image up to 5 MB.</p><div class="profile-cover-edit-preview">' . $coverPreview . '</div><form method="post" enctype="multipart/form-data"><input type="hidden" name="action" value="update_profile_cover"><input type="hidden" name="csrf_token" value="' . $csrf . '"><label class="visually-hidden" for="profile-cover-upload">Choose a cover photo</label><input class="form-control" id="profile-cover-upload" type="file" name="cover_photo" accept="image/jpeg,image/png,image/webp" required><button class="profile-blue-button mt-3" type="submit">Save cover photo</button></form>';
            if (!empty($user['cover_photo_path'])) {
                $profileEditMarkup .= '<form method="post" class="profile-remove-cover-form" data-confirm="Remove your current cover photo?"><input type="hidden" name="action" value="update_profile_cover"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="remove_cover_photo" value="1"><button class="profile-secondary-button" type="submit">Remove cover photo</button></form>';
            }
            $profileEditMarkup .= '</article><article class="profile-facebook-card profile-edit-card"><h3>Intro and bio</h3><p>Share a short introduction with other students. Maximum 500 characters.</p><form method="post"><input type="hidden" name="action" value="update_profile_bio"><input type="hidden" name="csrf_token" value="' . $csrf . '"><label class="visually-hidden" for="profile-bio">Your bio</label><textarea class="form-control" id="profile-bio" name="bio" rows="4" maxlength="500" data-profile-bio placeholder="Write a short introduction...">'
                . htmlspecialchars((string) ($user['bio'] ?? ''), ENT_QUOTES, 'UTF-8')
                . '</textarea><div class="profile-bio-counter" data-profile-bio-counter aria-live="polite">0 / 500</div><button class="profile-blue-button mt-3" type="submit">Save bio</button></form></article>';
        }

        $accountDetails = '<article class="profile-facebook-card profile-edit-card"><h3>Personal information</h3><dl class="profile-account-details">'
            . '<div><dt>Full name</dt><dd>' . htmlspecialchars(trim((string) $user['first_name'] . ' ' . (string) $user['last_name']), ENT_QUOTES, 'UTF-8') . '</dd></div>'
            . '<div><dt>Email address</dt><dd>' . htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') . '</dd></div>'
            . '<div><dt>Account type</dt><dd>' . htmlspecialchars(display_role((string) $user['role']), ENT_QUOTES, 'UTF-8') . '</dd></div>';
        if ($isStudentAccount && trim((string) ($user['college_department'] ?? '')) !== '') {
            $accountDetails .= '<div><dt>Course / Department</dt><dd>'
                . htmlspecialchars((string) $user['college_department'], ENT_QUOTES, 'UTF-8') . '</dd></div>';
        }
        $accountDetails .= '</dl><p class="profile-private-note">Student ID, birthday, location, year level, and block are not stored in this account, so they are not displayed.</p></article>';
        $profileEditMarkup .= $accountDetails
            . '<article class="profile-facebook-card profile-edit-card"><h3>Password and security</h3><form method="post"><input type="hidden" name="action" value="change_password"><input type="hidden" name="csrf_token" value="' . $csrf . '"><label class="form-label" for="profile-current-password">Current password</label><input class="form-control mb-3" id="profile-current-password" type="password" name="current_password" autocomplete="current-password" required><label class="form-label" for="profile-new-password">New password</label><input class="form-control mb-3" id="profile-new-password" type="password" name="new_password" minlength="12" autocomplete="new-password" required><label class="form-label" for="profile-confirm-password">Confirm new password</label><input class="form-control mb-3" id="profile-confirm-password" type="password" name="confirm_password" minlength="12" autocomplete="new-password" required><button class="profile-blue-button" type="submit">Update password</button></form></article>'
            . '<article class="profile-facebook-card profile-edit-card"><h3>Log out</h3><p>Sign out of your account on this device.</p><form method="post" data-logout-confirm><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="' . $csrf . '"><button class="profile-secondary-button" type="submit"><i class="bi bi-box-arrow-right me-1"></i>Log out</button></form></article></div></section><dialog class="logout-confirm-dialog" id="logout-confirm-dialog" aria-labelledby="logout-confirm-title" aria-describedby="logout-confirm-description"><div class="logout-confirm-content"><span class="logout-confirm-icon" aria-hidden="true"><i class="bi bi-box-arrow-right"></i></span><h2 id="logout-confirm-title">Confirm logout</h2><p id="logout-confirm-description">Are you sure you want to log out?</p><div class="logout-confirm-actions"><button class="btn btn-outline-secondary" id="cancel-logout" type="button">No</button><button class="btn btn-danger" id="confirm-logout" type="button">Yes, log out</button></div></div></dialog>';

        $communityProfileContent = render_community_profile_content((int) $user['id'], true);
        $content = render_student_profile_page(
            $user,
            (int) $user['id'],
            $profilePhotoUrl,
            true,
            '',
            $communityProfileContent['posts'],
            $communityProfileContent['photos'],
            $isStudentAccount ? render_profile_friends_preview((int) $user['id']) : '<div class="profile-empty-state">Friends are available for student accounts.</div>',
            $profileEditMarkup
        );
        render_shell('Profile & settings', $content, 'profile');
        break;

    case 'community':
        $content = render_community_feed();
        render_shell('Community feed', $content, 'community');
        break;

    case 'community-settings':
        $content = render_community_settings();
        render_shell('Anonymous identity settings', $content, 'community-settings');
        break;

    case 'community-moderation':
        require_admin();
        $content = render_community_moderation();
        render_shell('Community moderation', $content, 'community-moderation');
        break;

    case 'dashboard':
    default:
        require_login();
        $user = current_user();
        $stats = get_dashboard_stats();
        $recentRequests = get_recent_requests();
        $notifications = get_recent_notifications();

        $requestList = '';
        foreach ($recentRequests as $request) {
            $requestList .= '<tr><td>#' . (int) $request['id'] . '</td><td>' . htmlspecialchars($request['title'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($request['status'], ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars($request['updated_at'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }

        $notificationList = '';
        foreach ($notifications as $notification) {
            $notificationList .= '<li>' . htmlspecialchars($notification['message'], ENT_QUOTES, 'UTF-8') . '</li>';
        }

        $isAdmin = ($user['role'] ?? '') === 'admin';
        $isTfStudent = ($user['role'] ?? '') === 'tf_student';
        $isApprovedTfStudent = $isTfStudent && ($user['approval_status'] ?? 'pending') === 'approved';
        $dashboardPage = $isAdmin ? 'admin' : ($isTfStudent ? 'talents' : 'requests');
        $dashboardAction = $isAdmin ? 'Manage community' : ($isTfStudent ? ($isApprovedTfStudent ? 'Posting setup' : 'View approval status') : 'Discover TF-students');
        $dashboardWelcome = $isTfStudent
            ? ($isApprovedTfStudent ? 'Complete the rules and one-time ₱20 payment verification to unlock posting.' : 'Your TF-student account is waiting for administrator approval.')
            : 'Here is what is happening in your support workspace today.';
        $dashboardContent = '<section class="dashboard-welcome"><div><span class="eyebrow">Workspace overview</span><h2>Good to see you, ' . htmlspecialchars($user['first_name'], ENT_QUOTES, 'UTF-8') . '.</h2><p>' . $dashboardWelcome . '</p></div><a class="dashboard-cta" href="/IT_support/index.php?page=' . $dashboardPage . '"><i class="bi bi-plus-lg"></i> ' . $dashboardAction . '</a></section><section class="analytics-grid"><article class="metric-card metric-blue"><div class="metric-top"><span>' . ($isAdmin ? 'Total requests' : 'My requests') . '</span><span class="metric-icon"><i class="bi bi-kanban"></i></span></div><strong>' . $stats['total_requests'] . '</strong><small>All-time submissions</small><div class="metric-spark spark-blue"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></article><article class="metric-card metric-violet"><div class="metric-top"><span>Open requests</span><span class="metric-icon"><i class="bi bi-hourglass-split"></i></span></div><strong>' . $stats['open_requests'] . '</strong><small>Awaiting completion</small><div class="metric-spark spark-violet"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></article><article class="metric-card metric-teal"><div class="metric-top"><span>Messages</span><span class="metric-icon"><i class="bi bi-chat-left-text"></i></span></div><strong>' . $stats['messages'] . '</strong><small>Across your workspace</small><div class="metric-spark spark-teal"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></article>' . ($isAdmin ? '<article class="metric-card metric-pink"><div class="metric-top"><span>Students</span><span class="metric-icon"><i class="bi bi-people"></i></span></div><strong>' . $stats['students'] . '</strong><small>Registered accounts</small><div class="metric-spark spark-pink"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></article>' : '') . '</section><section class="dashboard-lower"><div class="dashboard-panel activity-panel"><div class="panel-heading"><div><span class="eyebrow">Latest updates</span><h3>Recent requests</h3></div><a href="/IT_support/index.php?page=requests">View all <i class="bi bi-arrow-up-right"></i></a></div><div class="table-responsive"><table class="table dashboard-table"><thead><tr><th>Request</th><th>Title</th><th>Status</th><th>Updated</th></tr></thead><tbody>' . ($requestList ?: '<tr><td colspan="4"><div class="table-empty">No requests yet. Submit a request to get started.</div></td></tr>') . '</tbody></table></div></div><div class="dashboard-panel notification-panel"><div class="panel-heading"><div><span class="eyebrow">Your inbox</span><h3>Notifications</h3></div><span class="panel-icon"><i class="bi bi-bell"></i></span></div><ul class="notification-list">' . (!empty($notificationList) ? $notificationList : '<li class="notification-empty">You are all caught up.</li>') . '</ul><a class="panel-link" href="/IT_support/index.php?page=messages">Open messages <i class="bi bi-arrow-right"></i></a></div></section>';
        render_shell('Dashboard', $dashboardContent, 'dashboard');
        break;
}
