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
        $statement = $pdo->prepare(
            "INSERT INTO matches (lost_report_id, found_report_id, score)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE score = GREATEST(score, VALUES(score))"
        );
        $statement->execute([$lost['report_id'], $found['report_id'], $score]);
        $pdo->prepare("UPDATE item_reports SET status = 'MATCHED' WHERE report_id = ? AND status = 'ACTIVE'")
            ->execute([$lost['report_id']]);
        $pdo->prepare("UPDATE item_reports SET status = 'MATCHED' WHERE report_id = ? AND status = 'ACTIVE'")
            ->execute([$found['report_id']]);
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
