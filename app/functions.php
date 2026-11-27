<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $page, array $params = []): never
{
    $params = ['page' => $page] + $params;
    header('Location: index.php?' . http_build_query($params));
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function take_flash(): ?array
{
    $message = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $message;
}

function csrf_field(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf_token" value="' . e($_SESSION['csrf_token']) . '">';
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($expected) || $expected === '' || !hash_equals($expected, $submitted)) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page, and try again.');
    }
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        flash('error', 'Please sign in to continue.');
        redirect('login');
    }
    return $user;
}

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'ADMIN') {
        http_response_code(403);
        exit('Administrator access is required.');
    }
    return $user;
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function post_string(string $key, int $maxLength = 1000): string
{
    $value = trim((string) ($_POST[$key] ?? ''));
    return mb_substr($value, 0, $maxLength);
}

function save_report_image(array $upload, array $config): string
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !isset($upload['size'], $upload['tmp_name'])
        || !is_string($upload['tmp_name'])
        || $upload['size'] > $config['max_upload_bytes']) {
        throw new InvalidArgumentException('Choose an image smaller than 5 MB.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new InvalidArgumentException('Use a JPEG, PNG, or WebP image.');
    }
    if (!is_dir($config['upload_dir']) && !mkdir($config['upload_dir'], 0750, true) && !is_dir($config['upload_dir'])) {
        throw new RuntimeException('Unable to create the image upload directory.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($upload['tmp_name'], $config['upload_dir'] . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('Unable to save the uploaded image.');
    }
    return $filename;
}

function score_match(array $lost, array $found): int
{
    $score = 25;
    $lostName = mb_strtolower($lost['item_name']);
    $foundName = mb_strtolower($found['item_name']);
    similar_text($lostName, $foundName, $nameSimilarity);
    $score += (int) round($nameSimilarity * 0.45);

    $lostWords = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($lostName . ' ' . $lost['description'])) ?: [];
    $foundWords = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($foundName . ' ' . $found['description'])) ?: [];
    $lostWords = array_unique(array_filter($lostWords, static fn(string $word): bool => mb_strlen($word) > 2));
    $foundWords = array_unique(array_filter($foundWords, static fn(string $word): bool => mb_strlen($word) > 2));
    $overlap = count(array_intersect($lostWords, $foundWords));
    $score += min(20, $overlap * 5);

    if ((int) $lost['location_id'] === (int) $found['location_id']) {
        $score += 10;
    }
    $days = abs((int) ((strtotime($lost['item_date']) - strtotime($found['item_date'])) / 86400));
    $score += $days <= 2 ? 10 : ($days <= 7 ? 5 : 0);
    return min(100, $score);
}

function generate_matches(PDO $pdo, int $reportId): void
{
    $report = fetch_one($pdo, 'SELECT * FROM item_reports WHERE report_id = ?', [$reportId]);
    if (!$report) {
        return;
    }
    if (!in_array($report['status'], ['ACTIVE', 'MATCHED'], true)) {
        return;
    }

    $oppositeType = $report['report_type'] === 'LOST' ? 'FOUND' : 'LOST';
    $candidates = fetch_all(
        $pdo,
        "SELECT * FROM item_reports
         WHERE report_type = ? AND category_id = ? AND report_id <> ?
           AND user_id <> ? AND status IN ('ACTIVE', 'MATCHED')",
        [$oppositeType, $report['category_id'], $reportId, $report['user_id']]
    );

    foreach ($candidates as $candidate) {
        $lost = $report['report_type'] === 'LOST' ? $report : $candidate;
        $found = $report['report_type'] === 'FOUND' ? $report : $candidate;
        $score = score_match($lost, $found);
        if ($score < 35) {
            continue;
        }
        $existingMatch = fetch_one(
            $pdo,
            'SELECT match_id FROM matches WHERE lost_report_id = ? AND found_report_id = ?',
            [$lost['report_id'], $found['report_id']]
        );
        $statement = $pdo->prepare(
            "INSERT INTO matches (lost_report_id, found_report_id, score)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE score = GREATEST(score, VALUES(score))"
        );
        $statement->execute([$lost['report_id'], $found['report_id'], $score]);
        $matchId = (int) ($existingMatch['match_id'] ?? $pdo->lastInsertId());
        $pdo->prepare("UPDATE item_reports SET status = 'MATCHED' WHERE report_id = ? AND status = 'ACTIVE'")
            ->execute([$lost['report_id']]);
        $pdo->prepare("UPDATE item_reports SET status = 'MATCHED' WHERE report_id = ? AND status = 'ACTIVE'")
            ->execute([$found['report_id']]);
        if (!$existingMatch) {
            notify_user(
                $pdo,
                (int) $lost['user_id'],
                'A possible match was found',
                'A new found-item report may match "' . $lost['item_name'] . '". Review it alongside your report.',
                '?page=matches',
                $matchId,
                (int) $lost['report_id']
            );
            notify_user(
                $pdo,
                (int) $found['user_id'],
                'A possible match was found',
                'A lost-item report may match "' . $found['item_name'] . '". Review it alongside your report.',
                '?page=matches',
                $matchId,
                (int) $found['report_id']
            );
        }
    }
}

function clear_report_matches(PDO $pdo, int $reportId): array
{
    $matches = fetch_all(
        $pdo,
        'SELECT match_id,
                CASE WHEN lost_report_id = ? THEN found_report_id ELSE lost_report_id END AS peer_report_id
         FROM matches WHERE lost_report_id = ? OR found_report_id = ?',
        [$reportId, $reportId, $reportId]
    );
    if (!$matches) {
        return [];
    }

    $matchIds = array_map(static fn(array $match): int => (int) $match['match_id'], $matches);
    $peerReportIds = array_unique(array_map(static fn(array $match): int => (int) $match['peer_report_id'], $matches));
    $matchPlaceholders = implode(',', array_fill(0, count($matchIds), '?'));
    $peerPlaceholders = implode(',', array_fill(0, count($peerReportIds), '?'));

    $pdo->prepare("DELETE FROM notifications WHERE related_match_id IN ($matchPlaceholders)")
        ->execute($matchIds);
    $pdo->prepare("UPDATE claims SET match_id = NULL WHERE match_id IN ($matchPlaceholders)")
        ->execute($matchIds);
    $pdo->prepare("DELETE FROM matches WHERE match_id IN ($matchPlaceholders)")
        ->execute($matchIds);

    $peers = fetch_all(
        $pdo,
        "SELECT report_id, user_id FROM item_reports WHERE report_id IN ($peerPlaceholders)",
        array_values($peerReportIds)
    );
    $pdo->prepare(
        "UPDATE item_reports SET status = 'ACTIVE'
         WHERE report_id IN ($peerPlaceholders) AND status = 'MATCHED'
           AND NOT EXISTS (
               SELECT 1 FROM matches
               WHERE (matches.lost_report_id = item_reports.report_id
                   OR matches.found_report_id = item_reports.report_id)
                 AND matches.match_status IN ('PENDING', 'CONFIRMED')
           )"
    )->execute(array_values($peerReportIds));

    return $peers;
}

function notify_user(
    PDO $pdo,
    int $userId,
    string $title,
    string $message,
    string $link,
    ?int $matchId = null,
    ?int $reportId = null,
    ?int $claimId = null
): void {
    $statement = $pdo->prepare(
        'INSERT INTO notifications
         (user_id, title, message, link, related_match_id, related_report_id, related_claim_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([$userId, $title, $message, $link, $matchId, $reportId, $claimId]);
}

function notify_admins(
    PDO $pdo,
    string $title,
    string $message,
    string $link,
    ?int $reportId = null,
    ?int $claimId = null
): void {
    $admins = fetch_all($pdo, "SELECT user_id FROM users WHERE role = 'ADMIN' AND is_active = 1");
    foreach ($admins as $admin) {
        notify_user($pdo, (int) $admin['user_id'], $title, $message, $link, null, $reportId, $claimId);
    }
}

function format_date(?string $date, string $format = 'M j, Y'): string
{
    return $date ? date($format, strtotime($date)) : 'Not specified';
}

function status_class(string $status): string
{
    return 'status status-' . strtolower($status);
}

function photo_url(?string $filename): ?string
{
    return $filename ? 'index.php?photo=' . rawurlencode($filename) : null;
}
