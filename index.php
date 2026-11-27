<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

if (isset($_GET['photo'])) {
    $filename = basename((string) $_GET['photo']);
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $filename)) {
        http_response_code(404);
        exit;
    }
    $path = $config['upload_dir'] . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
}

if (($_GET['export'] ?? '') === 'reports') {
    require_admin();
    $type = (string) ($_GET['type'] ?? '');
    $status = (string) ($_GET['status'] ?? '');
    $where = ['1 = 1'];
    $params = [];
    if (in_array($type, ['LOST', 'FOUND'], true)) {
        $where[] = 'r.report_type = ?';
        $params[] = $type;
    }
    if (in_array($status, ['ACTIVE', 'MATCHED', 'CLAIMED', 'RECOVERED', 'CLOSED'], true)) {
        $where[] = 'r.status = ?';
        $params[] = $status;
    }
    $rows = fetch_all($pdo, 'SELECT r.report_id, r.item_name, r.report_type, r.item_date, r.status,
        c.category_name, l.location_name, l.district
        FROM item_reports r JOIN categories c ON c.category_id = r.category_id
        JOIN locations l ON l.location_id = r.location_id WHERE ' . implode(' AND ', $where)
        . ' ORDER BY r.report_date DESC', $params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="subiza-reports-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to prepare the report download.');
    }
    fputcsv($output, ['Report ID', 'Item', 'Type', 'Category', 'Location', 'District', 'Item date', 'Status'], ',', '"', '');
    foreach ($rows as $row) {
        $fields = [
            $row['report_id'], $row['item_name'], $row['report_type'], $row['category_name'],
            $row['location_name'], $row['district'], $row['item_date'], $row['status'],
        ];
        foreach ($fields as &$field) {
            $field = (string) $field;
            if (preg_match('/^[\s]*[=+\-@]/', $field)) {
                $field = "'" . $field;
            }
        }
        unset($field);
        fputcsv($output, $fields, ',', '"', '');
    }
    fclose($output);
    exit;
}

$page = (string) ($_GET['page'] ?? 'home');
$current = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    switch ($action) {
        case 'create_admin':
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")->fetchColumn();
            if ($adminCount > 0) {
                flash('error', 'Administrator setup is already complete.');
                redirect('login');
            }
            $name = post_string('full_name', 100);
            $email = mb_strtolower(post_string('email', 190));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                flash('error', 'Enter your name, a valid email address, and a password of at least 10 characters.');
                redirect('setup');
            }
            if (fetch_one($pdo, 'SELECT user_id FROM users WHERE email = ?', [$email])) {
                flash('error', 'An account already uses that email. Sign in, or use another email for the administrator.');
                redirect('setup');
            }
            $statement = $pdo->prepare(
                "INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'ADMIN')"
            );
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            flash('success', 'Administrator account created. You can now sign in.');
            redirect('login');

        case 'register':
            $name = post_string('full_name', 100);
            $email = mb_strtolower(post_string('email', 190));
            $phone = post_string('phone', 30);
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                flash('error', 'Enter your name, a valid email address, and a password of at least 10 characters.');
                redirect('register');
            }
            if (fetch_one($pdo, 'SELECT user_id FROM users WHERE email = ?', [$email])) {
                flash('error', 'An account with that email already exists.');
                redirect('register');
            }
            $statement = $pdo->prepare(
                "INSERT INTO users (full_name, email, phone, password_hash) VALUES (?, ?, ?, ?)"
            );
            $statement->execute([$name, $email, $phone ?: null, password_hash($password, PASSWORD_DEFAULT)]);
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id' => (int) $pdo->lastInsertId(),
                'full_name' => $name,
                'email' => $email,
                'role' => 'USER',
            ];
            flash('success', 'Welcome to SUBIZA. Your account is ready.');
            redirect('dashboard');

        case 'login':
            $email = mb_strtolower(post_string('email', 190));
            $account = fetch_one($pdo, 'SELECT * FROM users WHERE email = ?', [$email]);
            if (!$account || !(bool) $account['is_active']
                || !password_verify((string) ($_POST['password'] ?? ''), $account['password_hash'])) {
                flash('error', 'The email or password was not recognized.');
                redirect('login');
            }
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id' => (int) $account['user_id'],
                'full_name' => $account['full_name'],
                'email' => $account['email'],
                'role' => $account['role'],
            ];
            redirect($account['role'] === 'ADMIN' ? 'admin' : 'dashboard');

        case 'logout':
            $_SESSION = [];
            session_regenerate_id(true);
            flash('success', 'You have been signed out.');
            redirect('home');

        case 'create_report':
            $user = require_login();
            $type = (string) ($_POST['report_type'] ?? '');
            $name = post_string('item_name', 150);
            $description = post_string('description', 4000);
            $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
            $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
            $itemDate = (string) ($_POST['item_date'] ?? '');
            $date = DateTime::createFromFormat('Y-m-d', $itemDate);
            if (!in_array($type, ['LOST', 'FOUND'], true) || $name === '' || mb_strlen($description) < 10
                || !$categoryId || !$locationId || !$date || $date->format('Y-m-d') !== $itemDate
                || $itemDate > date('Y-m-d')) {
                flash('error', 'Complete all required fields. The description must be at least 10 characters and the date cannot be in the future.');
                redirect('report');
            }
            if (!fetch_one($pdo, 'SELECT category_id FROM categories WHERE category_id = ?', [$categoryId])
                || !fetch_one($pdo, 'SELECT location_id FROM locations WHERE location_id = ?', [$locationId])) {
                flash('error', 'Choose a valid category and location.');
                redirect('report');
            }
            $imageName = null;
            if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                try {
                    $imageName = save_report_image($_FILES['image'], $config);
                } catch (InvalidArgumentException $exception) {
                    flash('error', $exception->getMessage());
                    redirect('report');
                }
            }
            $statement = $pdo->prepare(
                "INSERT INTO item_reports
                 (user_id, category_id, location_id, item_name, report_type, description, image, item_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $statement->execute([
                $user['user_id'], $categoryId, $locationId, $name, $type, $description, $imageName, $itemDate,
            ]);
            $reportId = (int) $pdo->lastInsertId();
            generate_matches($pdo, $reportId);
            flash('success', 'Your report is live. We will surface possible matches for you to review.');
            redirect('report', ['id' => $reportId]);

        case 'update_report':
            $user = require_login();
            $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
            $report = $reportId ? fetch_one($pdo, 'SELECT * FROM item_reports WHERE report_id = ?', [$reportId]) : null;
            if (!$report || ($user['role'] !== 'ADMIN' && (int) $report['user_id'] !== (int) $user['user_id'])) {
                http_response_code(403);
                exit('You do not have permission to edit this report.');
            }

            $name = post_string('item_name', 150);
            $description = post_string('description', 4000);
            $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
            $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
            $itemDate = (string) ($_POST['item_date'] ?? '');
            $date = DateTime::createFromFormat('Y-m-d', $itemDate);
            if ($name === '' || mb_strlen($description) < 10 || !$categoryId || !$locationId
                || !$date || $date->format('Y-m-d') !== $itemDate || $itemDate > date('Y-m-d')
                || !fetch_one($pdo, 'SELECT category_id FROM categories WHERE category_id = ?', [$categoryId])
                || !fetch_one($pdo, 'SELECT location_id FROM locations WHERE location_id = ?', [$locationId])) {
                flash('error', 'Complete all report fields with a valid category, location, and date.');
                redirect('edit_report', ['id' => $reportId]);
            }

            $imageName = $report['image'];
            if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                try {
                    $imageName = save_report_image($_FILES['image'], $config);
                } catch (InvalidArgumentException $exception) {
                    flash('error', $exception->getMessage());
                    redirect('edit_report', ['id' => $reportId]);
                }
            } elseif (isset($_POST['remove_image']) && $_POST['remove_image'] === '1') {
                $imageName = null;
            }

            $pdo->beginTransaction();
            clear_report_matches($pdo, $reportId);
            $newStatus = $report['status'] === 'MATCHED' ? 'ACTIVE' : $report['status'];
            $statement = $pdo->prepare(
                'UPDATE item_reports
                 SET category_id = ?, location_id = ?, item_name = ?, description = ?,
                     item_date = ?, image = ?, status = ?
                 WHERE report_id = ?'
            );
            $statement->execute([
                $categoryId, $locationId, $name, $description, $itemDate, $imageName, $newStatus, $reportId,
            ]);
            generate_matches($pdo, $reportId);
            $pdo->commit();

            if ($report['image'] && $report['image'] !== $imageName) {
                $oldImage = $config['upload_dir'] . DIRECTORY_SEPARATOR . basename($report['image']);
                if (is_file($oldImage) && !unlink($oldImage)) {
                    throw new RuntimeException('The report was updated, but its previous image could not be removed.');
                }
            }
            flash('success', 'Report updated. We refreshed its possible matches.');
            redirect('report', ['id' => $reportId]);

        case 'delete_report':
            $user = require_login();
            $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
            $report = $reportId ? fetch_one($pdo, 'SELECT * FROM item_reports WHERE report_id = ?', [$reportId]) : null;
            if (!$report || ($user['role'] !== 'ADMIN' && (int) $report['user_id'] !== (int) $user['user_id'])) {
                http_response_code(403);
                exit('You do not have permission to delete this report.');
            }

            $pdo->beginTransaction();
            $peers = clear_report_matches($pdo, $reportId);
            foreach ($peers as $peer) {
                if ((int) $peer['user_id'] !== (int) $report['user_id']) {
                    notify_user(
                        $pdo,
                        (int) $peer['user_id'],
                        'A possible match is no longer available',
                        'A report that may have matched your item was deleted.',
                        '?page=matches',
                        null,
                        (int) $peer['report_id']
                    );
                }
            }
            if ($report['report_type'] === 'FOUND') {
                $claims = fetch_all(
                    $pdo,
                    'SELECT claim_id, user_id FROM claims WHERE found_report_id = ?',
                    [$reportId]
                );
                foreach ($claims as $claim) {
                    notify_user(
                        $pdo,
                        (int) $claim['user_id'],
                        'A found-item report was deleted',
                        'A report you claimed has been removed, so its claim is no longer available.',
                        '?page=notifications',
                        null,
                        null,
                        (int) $claim['claim_id']
                    );
                }
                $claimIds = array_map(static fn(array $claim): int => (int) $claim['claim_id'], $claims);
                if ($claimIds) {
                    $claimPlaceholders = implode(',', array_fill(0, count($claimIds), '?'));
                    $pdo->prepare("DELETE FROM handovers WHERE claim_id IN ($claimPlaceholders)")->execute($claimIds);
                    $pdo->prepare("DELETE FROM claims WHERE claim_id IN ($claimPlaceholders)")->execute($claimIds);
                }
            }
            $pdo->prepare(
                "UPDATE notifications
                 SET message = CONCAT(message, ' The associated report was deleted.'),
                     link = '?page=notifications', related_report_id = NULL
                 WHERE related_report_id = ?"
            )->execute([$reportId]);
            $pdo->prepare('DELETE FROM item_reports WHERE report_id = ?')->execute([$reportId]);
            $pdo->commit();

            if ($report['image']) {
                $image = $config['upload_dir'] . DIRECTORY_SEPARATOR . basename($report['image']);
                if (is_file($image) && !unlink($image)) {
                    throw new RuntimeException('The report was deleted, but its uploaded image could not be removed.');
                }
            }
            flash('success', 'The item report was deleted.');
            redirect($user['role'] === 'ADMIN' ? 'admin' : 'dashboard');

        case 'close_report':
            $user = require_login();
            $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
            $statement = $pdo->prepare(
                "UPDATE item_reports SET status = 'CLOSED'
                 WHERE report_id = ? AND user_id = ? AND status IN ('ACTIVE', 'MATCHED')"
            );
            $statement->execute([$reportId, $user['user_id']]);
            flash($statement->rowCount() ? 'success' : 'error', $statement->rowCount()
                ? 'Your report has been closed.' : 'That report could not be closed.');
            redirect('dashboard');

        case 'create_claim':
            $user = require_login();
            $reportId = filter_var($_POST['found_report_id'] ?? null, FILTER_VALIDATE_INT);
            $proof = post_string('proof_description', 3000);
            $pdo->beginTransaction();
            $found = $reportId ? fetch_one(
                $pdo,
                "SELECT * FROM item_reports WHERE report_id = ? AND report_type = 'FOUND'
                 AND status IN ('ACTIVE', 'MATCHED') AND user_id <> ? FOR UPDATE",
                [$reportId, $user['user_id']]
            ) : null;
            if (!$found || mb_strlen($proof) < 20) {
                $pdo->rollBack();
                flash('error', 'Provide at least 20 characters describing private details that help verify ownership.');
                redirect('browse');
            }
            $existing = fetch_one(
                $pdo,
                "SELECT claim_id FROM claims WHERE found_report_id = ? AND user_id = ?
                 AND claim_status IN ('PENDING', 'APPROVED')",
                [$reportId, $user['user_id']]
            );
            if ($existing) {
                $pdo->rollBack();
                flash('error', 'You already have an active claim for this report.');
                redirect('browse');
            }
            $match = fetch_one(
                $pdo,
                "SELECT m.match_id FROM matches m
                 JOIN item_reports lost ON lost.report_id = m.lost_report_id
                 WHERE m.found_report_id = ? AND lost.user_id = ? LIMIT 1",
                [$reportId, $user['user_id']]
            );
            $statement = $pdo->prepare(
                'INSERT INTO claims (user_id, found_report_id, match_id, proof_description) VALUES (?, ?, ?, ?)'
            );
            $statement->execute([$user['user_id'], $reportId, $match['match_id'] ?? null, $proof]);
            $claimId = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE item_reports SET status = 'CLAIMED' WHERE report_id = ?")->execute([$reportId]);
            notify_admins(
                $pdo,
                'Ownership claim needs review',
                'A member submitted a claim for "' . $found['item_name'] . '". Review the private ownership proof.',
                '?page=admin',
                $reportId,
                $claimId
            );
            $pdo->commit();
            flash('success', 'Your claim has been sent privately to the SUBIZA administrator for verification.');
            redirect('dashboard');

        case 'open_notification':
            $user = require_login();
            $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT);
            $notification = $notificationId ? fetch_one(
                $pdo,
                'SELECT link FROM notifications WHERE notification_id = ? AND user_id = ?',
                [$notificationId, $user['user_id']]
            ) : null;
            if (!$notification) {
                flash('error', 'That notification could not be found.');
                redirect('notifications');
            }
            $pdo->prepare(
                'UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?'
            )->execute([$notificationId, $user['user_id']]);
            $link = $notification['link'];
            if (!preg_match('/^\?page=(dashboard|matches|admin|browse|notifications)(?:&id=\d+)?$/', $link)) {
                $link = '?page=notifications';
            }
            header('Location: index.php' . $link);
            exit;

        case 'mark_notifications_read':
            $user = require_login();
            $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')
                ->execute([$user['user_id']]);
            flash('success', 'All notifications marked as read.');
            redirect('notifications');

        case 'mark_notification_read':
            $user = require_login();
            $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$notificationId) {
                flash('error', 'Choose a notification to mark as read.');
                redirect('notifications');
            }
            $pdo->prepare(
                'UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?'
            )->execute([$notificationId, $user['user_id']]);
            redirect('notifications');

        case 'review_claim':
            $admin = require_admin();
            $claimId = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT);
            $decision = (string) ($_POST['decision'] ?? '');
            if (!$claimId || !in_array($decision, ['APPROVED', 'REJECTED'], true)) {
                flash('error', 'Choose a valid claim decision.');
                redirect('admin');
            }
            $pdo->beginTransaction();
            $claim = fetch_one(
                $pdo,
                'SELECT c.*, r.status AS report_status FROM claims c
                 JOIN item_reports r ON r.report_id = c.found_report_id
                 WHERE c.claim_id = ? FOR UPDATE',
                [$claimId]
            );
            if (!$claim || $claim['claim_status'] !== 'PENDING') {
                $pdo->rollBack();
                flash('error', 'This claim has already been reviewed or no longer exists.');
                redirect('admin');
            }
            if ($decision === 'APPROVED' && in_array($claim['report_status'], ['RECOVERED', 'CLOSED'], true)) {
                $pdo->rollBack();
                flash('error', 'This report is closed and cannot be approved.');
                redirect('admin');
            }
            $pdo->prepare('UPDATE claims SET claim_status = ? WHERE claim_id = ?')->execute([$decision, $claimId]);
            if ($decision === 'APPROVED') {
                $pdo->prepare("UPDATE item_reports SET status = 'CLAIMED' WHERE report_id = ?")
                    ->execute([$claim['found_report_id']]);
                if ($claim['match_id']) {
                    $pdo->prepare("UPDATE matches SET match_status = 'CONFIRMED' WHERE match_id = ?")
                        ->execute([$claim['match_id']]);
                }
            } elseif ($claim['report_status'] === 'CLAIMED') {
                $pdo->prepare(
                    "UPDATE item_reports SET status = CASE
                        WHEN EXISTS (SELECT 1 FROM matches WHERE found_report_id = ? AND match_status = 'PENDING')
                        THEN 'MATCHED' ELSE 'ACTIVE' END
                     WHERE report_id = ?"
                )->execute([$claim['found_report_id'], $claim['found_report_id']]);
            }
            notify_user(
                $pdo,
                (int) $claim['user_id'],
                $decision === 'APPROVED' ? 'Your ownership claim was approved' : 'Your ownership claim was declined',
                $decision === 'APPROVED'
                    ? 'Your claim was approved. The SUBIZA administrator will coordinate the item handover.'
                    : 'Your claim was declined after review. Contact the SUBIZA administrator if you need help.',
                '?page=dashboard',
                null,
                (int) $claim['found_report_id'],
                $claimId
            );
            $pdo->commit();
            flash('success', 'Claim ' . strtolower($decision) . '.');
            redirect('admin');

        case 'record_handover':
            $admin = require_admin();
            $claimId = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT);
            $remarks = post_string('remarks', 1000);
            $pdo->beginTransaction();
            $claim = fetch_one(
                $pdo,
                'SELECT c.*, r.report_id, r.item_name, r.status AS report_status FROM claims c
                 JOIN item_reports r ON r.report_id = c.found_report_id
                 WHERE c.claim_id = ? FOR UPDATE',
                [$claimId]
            );
            if (!$claim || $claim['claim_status'] !== 'APPROVED'
                || fetch_one($pdo, 'SELECT handover_id FROM handovers WHERE claim_id = ?', [$claimId])) {
                $pdo->rollBack();
                flash('error', 'Only an approved claim without a previous handover can be recorded.');
                redirect('admin');
            }
            $statement = $pdo->prepare(
                'INSERT INTO handovers (claim_id, handled_by, remarks) VALUES (?, ?, ?)'
            );
            $statement->execute([$claimId, $admin['user_id'], $remarks ?: null]);
            $pdo->prepare("UPDATE item_reports SET status = 'RECOVERED' WHERE report_id = ?")
                ->execute([$claim['report_id']]);
            notify_user(
                $pdo,
                (int) $claim['user_id'],
                'Your item has been returned',
                'The SUBIZA administrator recorded the handover for "' . $claim['item_name'] . '".',
                '?page=dashboard',
                null,
                (int) $claim['report_id'],
                $claimId
            );
            $reportOwner = (int) fetch_one(
                $pdo,
                'SELECT user_id FROM item_reports WHERE report_id = ?',
                [$claim['report_id']]
            )['user_id'];
            if ($reportOwner !== (int) $claim['user_id']) {
                notify_user(
                    $pdo,
                    $reportOwner,
                    'A claimed item was returned',
                    '"' . $claim['item_name'] . '" has been handed over to its verified claimant.',
                    '?page=dashboard',
                    null,
                    (int) $claim['report_id'],
                    $claimId
                );
            }
            $pdo->commit();
            flash('success', 'The handover has been recorded and the item marked recovered.');
            redirect('admin');

        case 'add_category':
        case 'add_location':
            require_admin();
            $name = post_string('name', 150);
            if ($name === '') {
                flash('error', 'Enter a name before saving.');
                redirect('admin', ['tab' => 'settings']);
            }
            if ($action === 'add_category') {
                if (fetch_one($pdo, 'SELECT category_id FROM categories WHERE category_name = ?', [$name])) {
                    flash('error', 'That category already exists.');
                    redirect('admin', ['tab' => 'settings']);
                }
                $statement = $pdo->prepare('INSERT INTO categories (category_name, description) VALUES (?, ?)');
                $statement->execute([$name, post_string('description', 500) ?: null]);
            } else {
                if (fetch_one($pdo, 'SELECT location_id FROM locations WHERE location_name = ?', [$name])) {
                    flash('error', 'That location already exists.');
                    redirect('admin', ['tab' => 'settings']);
                }
                $statement = $pdo->prepare(
                    'INSERT INTO locations (location_name, district, sector, description) VALUES (?, ?, ?, ?)'
                );
                $statement->execute([
                    $name, post_string('district', 100) ?: null, post_string('sector', 100) ?: null,
                    post_string('description', 500) ?: null,
                ]);
            }
            flash('success', 'The new ' . ($action === 'add_category' ? 'category' : 'location') . ' is ready to use.');
            redirect('admin', ['tab' => 'settings']);

        case 'review_match':
            require_admin();
            $matchId = filter_var($_POST['match_id'] ?? null, FILTER_VALIDATE_INT);
            $decision = (string) ($_POST['decision'] ?? '');
            if (!$matchId || !in_array($decision, ['CONFIRMED', 'REJECTED'], true)) {
                flash('error', 'Choose a valid match decision.');
                redirect('admin');
            }
            $match = fetch_one(
                $pdo,
                'SELECT m.*, lost.user_id AS lost_user_id, found.user_id AS found_user_id,
                        lost.item_name AS lost_name, found.item_name AS found_name
                 FROM matches m
                 JOIN item_reports lost ON lost.report_id = m.lost_report_id
                 JOIN item_reports found ON found.report_id = m.found_report_id
                 WHERE m.match_id = ? AND m.match_status = \'PENDING\'',
                [$matchId]
            );
            if (!$match) {
                flash('error', 'That possible match has already been reviewed.');
                redirect('admin');
            }
            $pdo->prepare(
                "UPDATE matches SET match_status = ? WHERE match_id = ? AND match_status = 'PENDING'"
            )->execute([$decision, $matchId]);
            foreach (array_unique([(int) $match['lost_user_id'], (int) $match['found_user_id']]) as $recipientId) {
                notify_user(
                    $pdo,
                    $recipientId,
                    $decision === 'CONFIRMED' ? 'A possible match was confirmed' : 'A possible match was dismissed',
                    $decision === 'CONFIRMED'
                        ? 'An administrator confirmed that "' . $match['lost_name'] . '" and "' . $match['found_name'] . '" may be connected. Ownership still needs verification.'
                        : 'An administrator dismissed the suggested match between "' . $match['lost_name'] . '" and "' . $match['found_name'] . '".',
                    '?page=matches',
                    $matchId,
                    $recipientId === (int) $match['lost_user_id']
                        ? (int) $match['lost_report_id'] : (int) $match['found_report_id']
                );
            }
            flash('success', 'The possible match has been ' . strtolower($decision) . '.');
            redirect('admin');

        case 'toggle_user':
            $admin = require_admin();
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $account = $userId ? fetch_one($pdo, 'SELECT user_id, role, is_active FROM users WHERE user_id = ?', [$userId]) : null;
            if (!$account || (int) $account['user_id'] === (int) $admin['user_id'] || $account['role'] !== 'USER') {
                flash('error', 'Only another member account can be suspended or restored.');
                redirect('admin', ['tab' => 'users']);
            }
            $pdo->prepare('UPDATE users SET is_active = ? WHERE user_id = ?')
                ->execute([(int) !(bool) $account['is_active'], $userId]);
            flash('success', $account['is_active'] ? 'Member account suspended.' : 'Member account restored.');
            redirect('admin', ['tab' => 'users']);

        default:
            http_response_code(400);
            exit('Unknown action.');
    }
}

if (isset($_GET['page']) && in_array($page, ['logout'], true)) {
    redirect('home');
}

if (in_array($page, ['dashboard', 'report', 'edit_report', 'matches', 'notifications', 'admin'], true) && !$current) {
    flash('error', 'Please sign in to continue.');
    redirect('login');
}
if ($page === 'admin' && $current['role'] !== 'ADMIN') {
    http_response_code(403);
    $page = 'forbidden';
}
if ($page === 'setup' && (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")->fetchColumn() > 0) {
    flash('error', 'Administrator setup is already complete. Please sign in.');
    redirect('login');
}

$flash = take_flash();
$categories = fetch_all($pdo, 'SELECT * FROM categories ORDER BY category_name');
$locations = fetch_all($pdo, 'SELECT * FROM locations ORDER BY location_name');
$headerNotifications = [];
$unreadNotifications = 0;
if ($current) {
    $headerNotifications = fetch_all(
        $pdo,
        'SELECT notification_id, title, message, link, is_read, created_at
         FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5',
        [$current['user_id']]
    );
    $unreadNotifications = (int) fetch_one(
        $pdo,
        'SELECT COUNT(*) AS total FROM notifications WHERE user_id = ? AND is_read = 0',
        [$current['user_id']]
    )['total'];
}

$reportCard = static function (array $report, bool $showClaim = false): void { ?>
    <article class="item-card">
        <a class="item-image" href="?page=report&amp;id=<?= (int) $report['report_id'] ?>">
            <?php if ($report['image'] && ($url = photo_url($report['image']))): ?>
                <img src="<?= e($url) ?>" alt="<?= e($report['item_name']) ?>">
            <?php else: ?>
                <span class="image-placeholder"><?= $report['report_type'] === 'LOST' ? '⌕' : '✳' ?></span>
            <?php endif; ?>
            <span class="type-chip type-<?= strtolower($report['report_type']) ?>"><?= e($report['report_type']) ?></span>
        </a>
        <div class="item-content">
            <div class="item-meta"><span><?= e($report['category_name']) ?></span><span><?= e(format_date($report['item_date'])) ?></span></div>
            <h3><a href="?page=report&amp;id=<?= (int) $report['report_id'] ?>"><?= e($report['item_name']) ?></a></h3>
            <p><?= e(mb_strimwidth($report['description'], 0, 115, '…')) ?></p>
            <div class="item-location">⌖ <?= e($report['location_name']) ?><?= $report['district'] ? ', ' . e($report['district']) : '' ?></div>
            <div class="item-footer"><span class="<?= e(status_class($report['status'])) ?>"><?= e($report['status']) ?></span>
                <?php if ($showClaim && $report['report_type'] === 'FOUND' && current_user()
                    && (int) $report['user_id'] !== (int) current_user()['user_id']
                    && in_array($report['status'], ['ACTIVE', 'MATCHED'], true)): ?>
                    <a class="text-link" href="?page=report&amp;id=<?= (int) $report['report_id'] ?>">Is this yours? &rarr;</a>
                <?php endif; ?>
            </div>
            <?php $viewer = current_user(); ?>
            <?php if ($viewer && ($viewer['role'] === 'ADMIN' || (int) $viewer['user_id'] === (int) $report['user_id'])): ?>
                <div class="item-management"><a class="button button-small button-outline" href="?page=edit_report&amp;id=<?= (int) $report['report_id'] ?>">Edit</a>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_report"><input type="hidden" name="report_id" value="<?= (int) $report['report_id'] ?>"><button class="button button-small button-outline button-danger" type="submit" data-confirm="Permanently delete this report? Related claims will be closed.">Delete</button></form>
                </div>
            <?php endif; ?>
        </div>
    </article>
<?php };

function render_header(string $title, ?array $flash, array $notifications, int $unreadCount): void
{
    $user = current_user(); ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f7f8f6">
    <title><?= e($title) ?> · SUBIZA</title>
    <link rel="stylesheet" href="assets/css/app.css">
    <script defer src="assets/js/app.js"></script>
</head>
<body>
<header class="site-header">
    <div class="nav-wrap">
        <a class="brand" href="index.php"><span class="brand-mark">S</span><span>SUBIZA<small>LOST &amp; FOUND</small></span></a>
        <button class="menu-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false">☰</button>
        <nav class="main-nav">
            <a href="?page=browse">Browse items</a>
            <?php if ($user): ?>
                <a href="?page=dashboard">My activity</a>
                <?php if ($user['role'] === 'ADMIN'): ?><a href="?page=admin">Admin</a><?php endif; ?>
                <a class="button button-small button-outline" href="?page=report">+ Report an item</a>
                <details class="notification-menu">
                    <summary class="notification-trigger" aria-label="Notifications, <?= $unreadCount ?> unread">
                        <svg class="notification-bell" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <?php if ($unreadCount > 0): ?><span class="notification-badge"><?= $unreadCount > 99 ? '99+' : $unreadCount ?></span><?php endif; ?>
                    </summary>
                    <div class="notification-popover">
                        <div class="notification-popover-heading"><div><b>Notifications</b><small><?= $unreadCount ?> unread</small></div><a href="?page=notifications">View all</a></div>
                        <?php if ($notifications): ?>
                            <?php foreach ($notifications as $notification): ?>
                                <form method="post" class="notification-entry <?= $notification['is_read'] ? 'is-read' : 'is-unread' ?>">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="open_notification"><input type="hidden" name="notification_id" value="<?= (int) $notification['notification_id'] ?>">
                                    <button type="submit"><span class="notification-entry-dot"></span><span><b><?= e($notification['title']) ?></b><small><?= e($notification['message']) ?></small><time><?= e(format_date($notification['created_at'], 'M j · g:i a')) ?></time></span></button>
                                </form>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="notification-empty"><span>♡</span><b>You’re all caught up.</b><small>Updates about your reports will show up here.</small></div>
                        <?php endif; ?>
                    </div>
                </details>
                <form method="post" class="nav-logout"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit">Sign out</button></form>
            <?php else: ?>
                <a href="?page=login">Sign in</a><a class="button button-small" href="?page=register">Join SUBIZA</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main>
<?php if ($flash): ?><div class="flash-wrap"><div class="flash flash-<?= e($flash['type']) ?>" role="status"><?= e($flash['message']) ?><button class="flash-close" type="button" aria-label="Dismiss">&times;</button></div></div><?php endif; ?>
<?php
}

function render_footer(): void
{ ?>
</main>
<footer class="site-footer"><div class="footer-inner">
    <a class="brand brand-footer" href="index.php"><span class="brand-mark">S</span><span>SUBIZA<small>LOST &amp; FOUND</small></span></a>
    <p>A little help can bring something important back.</p>
    <span>&copy; <?= date('Y') ?> SUBIZA · Karongi, Rwanda</span>
</div></footer>
</body>
</html>
<?php }

$titles = [
    'home' => 'Report it. Find it. Return it.',
    'browse' => 'Browse reports',
    'login' => 'Welcome back',
    'register' => 'Create your account',
    'dashboard' => 'My activity',
    'report' => 'Item report',
    'edit_report' => 'Edit report',
    'matches' => 'Possible matches',
    'notifications' => 'Notifications',
    'admin' => 'Administration',
    'setup' => 'Set up SUBIZA',
    'forbidden' => 'Access denied',
];
render_header($titles[$page] ?? 'SUBIZA', $flash, $headerNotifications, $unreadNotifications);

switch ($page):
case 'home':
    $stats = fetch_one($pdo, "SELECT
        SUM(report_type = 'LOST') AS lost_count,
        SUM(report_type = 'FOUND') AS found_count,
        SUM(status = 'RECOVERED') AS returned_count
        FROM item_reports") ?? ['lost_count' => 0, 'found_count' => 0, 'returned_count' => 0];
    $latest = fetch_all($pdo, 'SELECT r.*, c.category_name, l.location_name, l.district
        FROM item_reports r JOIN categories c ON c.category_id = r.category_id
        JOIN locations l ON l.location_id = r.location_id
        WHERE r.status IN (\'ACTIVE\', \'MATCHED\') ORDER BY r.report_date DESC LIMIT 3');
    ?>
    <section class="hero">
        <div class="hero-copy">
            <span class="eyebrow"><span class="eyebrow-dot"></span> A community that looks out for you</span>
            <h1>Lost something?<br><span>Let’s bring it</span><br>back to you.</h1>
            <p class="hero-lede">One simple place to report missing belongings, share what you found, and help good things find their way home.</p>
            <div class="hero-actions"><a class="button" href="?page=report">Report an item <span>&rarr;</span></a><a class="button button-soft" href="?page=browse">Browse found items</a></div>
            <div class="hero-note"><span class="avatar-stack"><i>✳</i><i>⌂</i><i>+</i></span><span>Community powered. <strong>People first.</strong></span></div>
        </div>
        <div class="hero-art" aria-label="Illustration of a found item being returned">
            <div class="art-glow"></div><div class="art-card art-card-back"><span>FOUND</span><div class="art-mini-shape">✳</div><small>It's on its way home.</small></div>
            <div class="art-card art-card-front"><div class="art-card-top"><span class="art-icon">S</span><span class="art-dots">•••</span></div><div class="art-search"><span>⌕</span> Looking for something?</div><div class="art-object"><div class="phone-shape"><div></div></div><span class="spark spark-a">✦</span><span class="spark spark-b">✳</span></div><div class="art-result"><span class="result-check">✓</span><span><b>Possible match found</b><small>Karongi College · just now</small></span><span class="result-arrow">↗</span></div></div>
            <span class="floating-tag tag-one">✦ &nbsp; Together, we find it</span><span class="floating-tag tag-two">A little kindness goes a long way</span>
        </div>
        <div class="hero-stats"><div><strong><?= number_format((int) $stats['lost_count']) ?></strong><span>items reported lost</span></div><div><strong><?= number_format((int) $stats['found_count']) ?></strong><span>items found</span></div><div><strong><?= number_format((int) $stats['returned_count']) ?></strong><span>items returned home</span></div></div>
    </section>
    <section class="section-wrap how-section"><div class="section-heading"><span class="eyebrow">HOW SUBIZA WORKS</span><h2>Small steps. <span>Big relief.</span></h2><p>From the moment you report an item to the moment it finds its way home.</p></div>
        <div class="steps-grid"><article class="step-card"><span class="step-number">01</span><span class="step-icon step-icon-peach">↗</span><h3>Tell us what happened</h3><p>Share a few details about what you lost or the item you found. A photo helps, but isn't required.</p></article><article class="step-card"><span class="step-number">02</span><span class="step-icon step-icon-yellow">⌕</span><h3>We look for a match</h3><p>SUBIZA checks item details, category, location and date to surface possible matches.</p></article><article class="step-card"><span class="step-number">03</span><span class="step-icon step-icon-green">♡</span><h3>Make the connection</h3><p>Submit a private ownership claim. An administrator verifies it before arranging a safe return.</p></article></div>
    </section>
    <section class="section-wrap latest-section"><div class="section-title-row"><div><span class="eyebrow">THE COMMUNITY BOARD</span><h2>Recently reported</h2></div><a class="text-link" href="?page=browse">View all reports <span>&rarr;</span></a></div>
        <?php if ($latest): ?><div class="item-grid"><?php foreach ($latest as $report) { $reportCard($report, true); } ?></div><?php else: ?><div class="empty-state"><span>✳</span><h3>Your community board starts here</h3><p>When someone reports an item, it will appear here for the community to find.</p><a class="button" href="?page=report">Make the first report</a></div><?php endif; ?>
    </section>
    <section class="cta-strip"><div><span class="eyebrow">IT TAKES A COMMUNITY</span><h2>Found something? Be someone’s good news.</h2><p>A quick report could make someone’s whole day.</p></div><a class="button button-light" href="?page=report">Share a found item <span>&rarr;</span></a></section>
    <?php
    break;

case 'setup':
    ?>
    <section class="auth-page"><div class="auth-aside"><span class="eyebrow">FIRST-TIME SETUP</span><h1>Give SUBIZA<br>a helping hand.</h1><p>Create the first administrator account. This one-time setup closes as soon as an administrator exists.</p><div class="privacy-note"><span>🔒</span><span><b>Keep your account safe</b><small>Use a unique password with at least 10 characters.</small></span></div></div>
        <form class="form-card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_admin"><span class="eyebrow">ADMIN ACCESS</span><h2>Create administrator</h2><label>Full name<input name="full_name" required maxlength="100" autocomplete="name"></label><label>Email address<input name="email" type="email" required maxlength="190" autocomplete="email"></label><label>Password<input name="password" type="password" required minlength="10" autocomplete="new-password"></label><button class="button button-wide" type="submit">Create admin account <span>&rarr;</span></button><p class="form-footnote">Already set up? <a href="?page=login">Sign in</a></p></form></section>
    <?php
    break;

case 'login':
case 'register':
    $isRegister = $page === 'register'; ?>
    <section class="auth-page"><div class="auth-aside"><span class="eyebrow"><?= $isRegister ? 'JOIN YOUR COMMUNITY' : 'GOOD TO HAVE YOU BACK' ?></span><h1><?= $isRegister ? 'A little help goes a long way.' : 'Let’s find what matters to you.' ?></h1><p><?= $isRegister ? 'Create a free account to report items, follow possible matches, and help your neighbours.' : 'Sign in to follow your reports, check possible matches, and continue the search.' ?></p><div class="privacy-note"><span>♡</span><span><b>Built on trust</b><small>Your contact details and ownership proof are never shown on public reports.</small></span></div></div>
        <form class="form-card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $isRegister ? 'register' : 'login' ?>"><span class="eyebrow"><?= $isRegister ? 'YOUR SUBIZA ACCOUNT' : 'YOUR ACCOUNT' ?></span><h2><?= $isRegister ? 'Create an account' : 'Welcome back' ?></h2>
        <?php if ($isRegister): ?><label>Full name<input name="full_name" required maxlength="100" autocomplete="name" placeholder="How should we call you?"></label><?php endif; ?>
        <label>Email address<input name="email" type="email" required maxlength="190" autocomplete="email" placeholder="you@example.com"></label>
        <?php if ($isRegister): ?><label>Phone number <span class="label-note">optional</span><input name="phone" type="tel" maxlength="30" autocomplete="tel" placeholder="+250 ..."></label><?php endif; ?>
        <label>Password<input name="password" type="password" required <?= $isRegister ? 'minlength="10" autocomplete="new-password"' : 'autocomplete="current-password"' ?>></label>
        <button class="button button-wide" type="submit"><?= $isRegister ? 'Create my account' : 'Sign in' ?> <span>&rarr;</span></button>
        <p class="form-footnote"><?= $isRegister ? 'Already a member?' : 'New to SUBIZA?' ?> <a href="?page=<?= $isRegister ? 'login' : 'register' ?>"><?= $isRegister ? 'Sign in' : 'Create an account' ?></a></p>
        <?php if (!$isRegister && (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")->fetchColumn() === 0): ?><p class="form-footnote"><a href="?page=setup">First time? Set up the administrator account</a></p><?php endif; ?>
        </form></section>
    <?php
    break;

case 'browse':
    $search = trim((string) ($_GET['q'] ?? ''));
    $typeFilter = (string) ($_GET['type'] ?? '');
    $categoryFilter = filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT);
    $where = ["r.status IN ('ACTIVE', 'MATCHED')"];
    $params = [];
    if (in_array($typeFilter, ['LOST', 'FOUND'], true)) {
        $where[] = 'r.report_type = ?';
        $params[] = $typeFilter;
    }
    if ($categoryFilter) {
        $where[] = 'r.category_id = ?';
        $params[] = $categoryFilter;
    }
    if ($search !== '') {
        $where[] = '(r.item_name LIKE ? OR r.description LIKE ? OR l.location_name LIKE ? OR l.district LIKE ?)';
        array_push($params, ...array_fill(0, 4, '%' . $search . '%'));
    }
    $reports = fetch_all($pdo, 'SELECT r.*, c.category_name, l.location_name, l.district
        FROM item_reports r JOIN categories c ON c.category_id = r.category_id
        JOIN locations l ON l.location_id = r.location_id WHERE ' . implode(' AND ', $where)
        . ' ORDER BY r.report_date DESC LIMIT 60', $params);
    ?>
    <section class="page-hero"><div><span class="eyebrow">THE COMMUNITY BOARD</span><h1>Let’s find what’s <span>out there.</span></h1><p>Browse recent reports and help connect an item with the person looking for it.</p></div><a class="button" href="?page=report">+ Report an item</a></section>
    <section class="section-wrap browse-section"><form class="filter-bar" method="get"><input type="hidden" name="page" value="browse"><label class="search-input"><span>⌕</span><input name="q" value="<?= e($search) ?>" placeholder="Search items, places..." aria-label="Search reports"></label><select name="type" aria-label="Report type"><option value="">All reports</option><option value="LOST" <?= $typeFilter === 'LOST' ? 'selected' : '' ?>>Lost items</option><option value="FOUND" <?= $typeFilter === 'FOUND' ? 'selected' : '' ?>>Found items</option></select><select name="category" aria-label="Category"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['category_id'] ?>" <?= $categoryFilter === (int) $category['category_id'] ? 'selected' : '' ?>><?= e($category['category_name']) ?></option><?php endforeach; ?></select><button class="button button-small" type="submit">Search</button></form>
        <div class="results-heading"><h2><?= count($reports) ?> <?= count($reports) === 1 ? 'report' : 'reports' ?></h2><span>Showing the latest community reports</span></div>
        <?php if ($reports): ?><div class="item-grid"><?php foreach ($reports as $report) { $reportCard($report, true); } ?></div><?php else: ?><div class="empty-state"><span>⌕</span><h3>No matching reports just yet</h3><p>Try a different search, or make the first report so the community can help.</p><a class="button" href="?page=report">Report an item</a></div><?php endif; ?>
    </section>
    <?php
    break;

case 'report':
    $reportId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($reportId) {
        $report = fetch_one($pdo, 'SELECT r.*, c.category_name, l.location_name, l.district, u.full_name
            FROM item_reports r JOIN categories c ON c.category_id = r.category_id
            JOIN locations l ON l.location_id = r.location_id JOIN users u ON u.user_id = r.user_id
            WHERE r.report_id = ?', [$reportId]);
        if (!$report || ($report['status'] === 'CLOSED' && (!$current || ($current['role'] !== 'ADMIN' && (int) $current['user_id'] !== (int) $report['user_id'])))) {
            http_response_code(404); ?>
            <section class="empty-state page-empty"><span>⌕</span><h2>We couldn’t find that report.</h2><a class="button" href="?page=browse">Back to reports</a></section>
            <?php break;
        }
        $isOwner = $current && (int) $current['user_id'] === (int) $report['user_id'];
        $reportMatches = fetch_all($pdo, 'SELECT m.*, lost.item_name AS lost_name, found.item_name AS found_name
            FROM matches m JOIN item_reports lost ON lost.report_id = m.lost_report_id
            JOIN item_reports found ON found.report_id = m.found_report_id
            WHERE (m.lost_report_id = ? OR m.found_report_id = ?) AND m.match_status <> \'REJECTED\'
            ORDER BY m.score DESC', [$reportId, $reportId]);
        ?>
        <section class="detail-wrap"><a class="back-link" href="?page=browse">&larr; Back to reports</a><div class="detail-grid"><div class="detail-photo"><?php if ($report['image']): ?><img src="<?= e(photo_url($report['image'])) ?>" alt="<?= e($report['item_name']) ?>"><?php else: ?><span><?= $report['report_type'] === 'LOST' ? '⌕' : '✳' ?></span><?php endif; ?></div><div class="detail-copy"><span class="type-chip type-<?= strtolower($report['report_type']) ?>"><?= e($report['report_type']) ?> ITEM</span><h1><?= e($report['item_name']) ?></h1><p class="detail-description"><?= nl2br(e($report['description'])) ?></p><div class="detail-facts"><div><span>Category</span><b><?= e($report['category_name']) ?></b></div><div><span>Last seen</span><b><?= e($report['location_name']) ?><?= $report['district'] ? ', ' . e($report['district']) : '' ?></b></div><div><span>Date <?= strtolower($report['report_type']) ?></span><b><?= e(format_date($report['item_date'])) ?></b></div><div><span>Report status</span><b><span class="<?= e(status_class($report['status'])) ?>"><?= e($report['status']) ?></span></b></div></div><p class="privacy-inline">♡ &nbsp; Reporter contact details stay private. SUBIZA helps make the introduction safely.</p>
            <?php if ($report['report_type'] === 'FOUND' && !$isOwner && $current && in_array($report['status'], ['ACTIVE', 'MATCHED'], true)): ?><form method="post" class="claim-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_claim"><input type="hidden" name="found_report_id" value="<?= (int) $report['report_id'] ?>"><label>Think this might be yours? Share a private detail only the owner would know.<textarea name="proof_description" required minlength="20" maxlength="3000" rows="4" placeholder="Describe a distinctive mark, contents, or another detail that is not shown in this public report..."></textarea></label><button class="button" type="submit">Submit an ownership claim <span>&rarr;</span></button></form>
            <?php elseif ($report['report_type'] === 'FOUND' && !$current): ?><a class="button" href="?page=login">Sign in to claim this item</a><?php endif; ?>
            <?php if ($isOwner || ($current && $current['role'] === 'ADMIN')): ?><div class="detail-management"><a class="button button-outline" href="?page=edit_report&amp;id=<?= (int) $report['report_id'] ?>">Edit report</a><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_report"><input type="hidden" name="report_id" value="<?= (int) $report['report_id'] ?>"><button class="button button-outline button-danger" type="submit" data-confirm="Permanently delete this report? Related claims will be closed.">Delete report</button></form></div><?php endif; ?>
        </div></div>
        <?php if ($reportMatches && ($isOwner || ($current && $current['role'] === 'ADMIN'))): ?><section class="match-panel"><span class="eyebrow">POSSIBLE CONNECTIONS</span><h2>We found something worth a look</h2><?php foreach ($reportMatches as $match): ?><div class="match-row"><span class="match-score"><?= (int) $match['score'] ?>%<small>match</small></span><span><b><?= e($report['report_type'] === 'LOST' ? $match['found_name'] : $match['lost_name']) ?></b><small>Potential match · review carefully</small></span><span class="<?= e(status_class($match['match_status'])) ?>"><?= e($match['match_status']) ?></span></div><?php endforeach; ?><p>Matches are suggestions only. Ownership must always be verified by an administrator before an item is returned.</p></section><?php endif; ?>
        </section>
        <?php
    } else {
        require_login(); ?>
        <section class="form-page"><div class="form-intro"><span class="eyebrow">START WITH THE DETAILS</span><h1>Let’s get it <span>back home.</span></h1><p>Every useful detail brings us closer. Your personal contact details will never appear on the public report.</p><div class="form-tip"><b>Good to know</b><p>Keep unique ownership clues private. An administrator may ask for them when verifying a claim.</p></div></div>
            <form method="post" enctype="multipart/form-data" class="form-card report-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_report"><span class="eyebrow">NEW ITEM REPORT</span><h2>What would you like to report?</h2><div class="type-select"><label><input type="radio" name="report_type" value="LOST" checked><span><b>⌕</b><strong>I lost something</strong><small>Help me find it</small></span></label><label><input type="radio" name="report_type" value="FOUND"><span><b>✳</b><strong>I found something</strong><small>Help me return it</small></span></label></div>
                <label>Item name<input name="item_name" required maxlength="150" placeholder="e.g. Black Samsung phone"></label><div class="form-row"><label>Category<select name="category_id" required><option value="">Choose one</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['category_id'] ?>"><?= e($category['category_name']) ?></option><?php endforeach; ?></select></label><label>Where was it lost or found?<select name="location_id" required><option value="">Choose a place</option><?php foreach ($locations as $location): ?><option value="<?= (int) $location['location_id'] ?>"><?= e($location['location_name']) ?><?= $location['district'] ? ' · ' . e($location['district']) : '' ?></option><?php endforeach; ?></select></label></div>
                <label>Date lost or found<input name="item_date" type="date" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label><label>Tell us more<textarea name="description" rows="5" required minlength="10" maxlength="4000" placeholder="Colour, brand, condition, where you last saw it, or other helpful details..."></textarea><span class="label-note">Please keep at least one unique ownership clue private.</span></label>
                <label class="upload-control">Add a photo <span class="label-note">optional · JPEG, PNG or WebP · up to 5 MB</span><input type="file" name="image" accept="image/jpeg,image/png,image/webp"><span class="file-name">Choose an image</span></label>
                <div class="privacy-inline">🔒 &nbsp; Your name and contact details are private and are never shown on public listings.</div><button class="button button-wide" type="submit">Publish my report <span>&rarr;</span></button></form></section>
        <?php
    }
    break;

case 'edit_report':
    $user = require_login();
    $reportId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $report = $reportId ? fetch_one($pdo, 'SELECT * FROM item_reports WHERE report_id = ?', [$reportId]) : null;
    if (!$report || ($user['role'] !== 'ADMIN' && (int) $report['user_id'] !== (int) $user['user_id'])) {
        http_response_code(403); ?>
        <section class="empty-state page-empty"><span>🔒</span><h1>You can only edit your own reports.</h1><a class="button" href="?page=dashboard">Back to my activity</a></section>
        <?php
        break;
    }
    ?>
    <section class="form-page"><div class="form-intro"><span class="eyebrow"><?= $user['role'] === 'ADMIN' ? 'ADMINISTRATOR EDIT' : 'YOUR ITEM REPORT' ?></span><h1>Keep the details <span>up to date.</span></h1><p>Changes are visible to the community. We’ll refresh possible matches whenever you save.</p><div class="form-tip"><b>Report type: <?= e($report['report_type']) ?></b><p>The report type stays the same when editing, so lost and found records remain consistent.</p></div></div>
        <form method="post" enctype="multipart/form-data" class="form-card report-form"><?= csrf_field() ?><input type="hidden" name="action" value="update_report"><input type="hidden" name="report_id" value="<?= (int) $report['report_id'] ?>"><span class="eyebrow">EDIT REPORT #<?= (int) $report['report_id'] ?></span><h2><?= e($report['item_name']) ?></h2>
            <label>Item name<input name="item_name" required maxlength="150" value="<?= e($report['item_name']) ?>"></label>
            <div class="form-row"><label>Category<select name="category_id" required><?php foreach ($categories as $category): ?><option value="<?= (int) $category['category_id'] ?>" <?= (int) $category['category_id'] === (int) $report['category_id'] ? 'selected' : '' ?>><?= e($category['category_name']) ?></option><?php endforeach; ?></select></label><label>Location<select name="location_id" required><?php foreach ($locations as $location): ?><option value="<?= (int) $location['location_id'] ?>" <?= (int) $location['location_id'] === (int) $report['location_id'] ? 'selected' : '' ?>><?= e($location['location_name']) ?><?= $location['district'] ? ' · ' . e($location['district']) : '' ?></option><?php endforeach; ?></select></label></div>
            <label>Date <?= strtolower($report['report_type']) ?><input name="item_date" type="date" required max="<?= date('Y-m-d') ?>" value="<?= e($report['item_date']) ?>"></label>
            <label>Description<textarea name="description" rows="5" required minlength="10" maxlength="4000"><?= e($report['description']) ?></textarea></label>
            <?php if ($report['image']): ?><div class="current-image"><img src="<?= e(photo_url($report['image'])) ?>" alt="Current report photo"><label><input type="checkbox" name="remove_image" value="1"> Remove current photo</label></div><?php endif; ?>
            <label class="upload-control">Replace photo <span class="label-note">optional · JPEG, PNG or WebP · up to 5 MB</span><input type="file" name="image" accept="image/jpeg,image/png,image/webp"><span class="file-name">Choose a new image</span></label>
            <div class="form-row edit-actions"><button class="button" type="submit">Save changes <span>&rarr;</span></button><a class="button button-outline" href="?page=report&amp;id=<?= (int) $report['report_id'] ?>">Cancel</a></div>
        </form></section>
    <?php
    break;

case 'notifications':
    $user = require_login();
    $userNotifications = fetch_all(
        $pdo,
        'SELECT notification_id, title, message, link, is_read, created_at
         FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100',
        [$user['user_id']]
    );
    ?>
    <section class="dashboard-wrap"><div class="dashboard-heading"><div><span class="eyebrow">UPDATES THAT MATTER TO YOU</span><h1>Your <span>notifications.</span></h1><p>Only updates about your own reports, claims, and possible matches appear here.</p></div><?php if ($unreadNotifications > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mark_notifications_read"><button class="button button-outline" type="submit">Mark all as read</button></form><?php endif; ?></div>
        <section class="notification-list"><?php if ($userNotifications): ?><?php foreach ($userNotifications as $notification): ?><article class="notification-card <?= $notification['is_read'] ? 'is-read' : 'is-unread' ?>"><span class="notification-entry-dot"></span><div class="notification-card-copy"><div><b><?= e($notification['title']) ?></b><?php if (!$notification['is_read']): ?><span class="unread-label">NEW</span><?php endif; ?></div><p><?= e($notification['message']) ?></p><time><?= e(format_date($notification['created_at'], 'M j, Y · g:i a')) ?></time></div><div class="notification-card-actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="open_notification"><input type="hidden" name="notification_id" value="<?= (int) $notification['notification_id'] ?>"><button class="text-link" type="submit">Open update &rarr;</button></form><?php if (!$notification['is_read']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mark_notification_read"><input type="hidden" name="notification_id" value="<?= (int) $notification['notification_id'] ?>"><button class="subtle-action" type="submit">Mark as read</button></form><?php endif; ?></div></article><?php endforeach; ?><?php else: ?><div class="empty-state"><span>♡</span><h2>You’re all caught up.</h2><p>Updates about your reports, claims, and possible matches will show up here.</p><a class="button" href="?page=dashboard">Back to my activity</a></div><?php endif; ?></section>
    </section>
    <?php
    break;

case 'dashboard':
    $user = require_login();
    $reports = fetch_all($pdo, 'SELECT r.*, c.category_name, l.location_name, l.district FROM item_reports r
        JOIN categories c ON c.category_id = r.category_id JOIN locations l ON l.location_id = r.location_id
        WHERE r.user_id = ? ORDER BY r.report_date DESC', [$user['user_id']]);
    $claims = fetch_all($pdo, 'SELECT c.*, r.item_name, r.image, r.status AS item_status, h.handover_date
        FROM claims c JOIN item_reports r ON r.report_id = c.found_report_id
        LEFT JOIN handovers h ON h.claim_id = c.claim_id WHERE c.user_id = ? ORDER BY c.claim_date DESC', [$user['user_id']]);
    $matchCount = (int) fetch_one($pdo, 'SELECT COUNT(*) AS total FROM matches m
        JOIN item_reports r ON (r.report_id = m.lost_report_id OR r.report_id = m.found_report_id)
        WHERE r.user_id = ? AND m.match_status <> \'REJECTED\'', [$user['user_id']])['total'];
    ?>
    <section class="dashboard-wrap"><div class="dashboard-heading"><div><span class="eyebrow">YOUR SUBIZA SPACE</span><h1>Good to see you, <span><?= e(explode(' ', $user['full_name'])[0]) ?>.</span></h1><p>Here’s what’s happening with your items.</p></div><a class="button" href="?page=report">+ New report</a></div><div class="summary-grid"><div class="summary-card"><span>YOUR REPORTS</span><b><?= count($reports) ?></b><small>items you shared with the community</small></div><div class="summary-card summary-card-green"><span>POSSIBLE MATCHES</span><b><?= $matchCount ?></b><small>connections to review</small><a href="?page=matches">See matches &rarr;</a></div><div class="summary-card summary-card-peach"><span>OWNERSHIP CLAIMS</span><b><?= count($claims) ?></b><small>claims you have submitted</small></div></div>
        <div class="dashboard-columns"><section class="dashboard-panel"><div class="section-title-row"><div><span class="eyebrow">YOUR ACTIVITY</span><h2>My reports</h2></div></div><?php if ($reports): ?><div class="activity-list"><?php foreach ($reports as $report): ?><div class="activity-item"><span class="activity-icon <?= strtolower($report['report_type']) ?>"><?= $report['report_type'] === 'LOST' ? '⌕' : '✳' ?></span><div><a href="?page=report&amp;id=<?= (int) $report['report_id'] ?>"><b><?= e($report['item_name']) ?></b></a><small><?= e($report['report_type']) ?> · <?= e(format_date($report['item_date'])) ?> · <?= e($report['location_name']) ?></small></div><span class="<?= e(status_class($report['status'])) ?>"><?= e($report['status']) ?></span><div class="activity-management"><a class="text-link" href="?page=edit_report&amp;id=<?= (int) $report['report_id'] ?>">Edit</a><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_report"><input type="hidden" name="report_id" value="<?= (int) $report['report_id'] ?>"><button class="subtle-action" type="submit" data-confirm="Permanently delete this report? Related claims will be closed.">Delete</button></form></div></div><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>⌕</span><b>Your first report is one small step away.</b><a href="?page=report">Create a report &rarr;</a></div><?php endif; ?></section>
        <section class="dashboard-panel"><div class="section-title-row"><div><span class="eyebrow">PRIVATE FOLLOW-UP</span><h2>My claims</h2></div></div><?php if ($claims): ?><div class="activity-list"><?php foreach ($claims as $claim): ?><div class="activity-item"><span class="activity-icon claim-icon">♡</span><div><b><?= e($claim['item_name']) ?></b><small>Submitted <?= e(format_date($claim['claim_date'])) ?><?= $claim['handover_date'] ? ' · Returned ' . e(format_date($claim['handover_date'])) : '' ?></small></div><span class="<?= e(status_class($claim['claim_status'])) ?>"><?= e($claim['claim_status']) ?></span></div><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>♡</span><b>Claims you submit will be tracked here.</b><a href="?page=browse">Browse found items &rarr;</a></div><?php endif; ?></section></div></section>
    <?php
    break;

case 'matches':
    $user = require_login();
    $matches = fetch_all($pdo, 'SELECT m.*, lost.report_id AS lost_id, lost.item_name AS lost_name,
        lost.item_date AS lost_date, found.report_id AS found_id, found.item_name AS found_name,
        found.item_date AS found_date, lost.user_id AS lost_owner, found.user_id AS found_owner
        FROM matches m JOIN item_reports lost ON lost.report_id = m.lost_report_id
        JOIN item_reports found ON found.report_id = m.found_report_id
        WHERE (lost.user_id = ? OR found.user_id = ?) AND m.match_status <> \'REJECTED\'
        ORDER BY m.score DESC, m.match_date DESC', [$user['user_id'], $user['user_id']]);
    ?>
    <section class="dashboard-wrap"><div class="dashboard-heading"><div><span class="eyebrow">A POSSIBLE CONNECTION</span><h1>Worth a <span>closer look.</span></h1><p>These are suggestions to help your search. They are never proof of ownership.</p></div><a class="button button-outline" href="?page=dashboard">&larr; My activity</a></div><?php if ($matches): ?><div class="match-list"><?php foreach ($matches as $match): $isLostOwner = (int) $match['lost_owner'] === (int) $user['user_id']; ?><article class="match-card"><div class="match-card-head"><span class="match-score"><?= (int) $match['score'] ?>%<small>similarity</small></span><div><span class="eyebrow">POSSIBLE MATCH</span><h2><?= e($isLostOwner ? $match['found_name'] : $match['lost_name']) ?></h2><p><?= $isLostOwner ? 'Could this be connected to your lost ' . e($match['lost_name']) . '?' : 'Someone may be looking for an item like your found ' . e($match['found_name']) . '.' ?></p></div><span class="<?= e(status_class($match['match_status'])) ?>"><?= e($match['match_status']) ?></span></div><div class="match-card-foot"><span>Potential connection identified <?= e(format_date($match['match_date'])) ?> · Compare details and keep ownership clues private.</span><a class="text-link" href="?page=report&amp;id=<?= (int) ($isLostOwner ? $match['found_id'] : $match['lost_id']) ?>">Review report &rarr;</a></div></article><?php endforeach; ?></div><?php else: ?><div class="empty-state"><span>⌕</span><h2>No matches yet</h2><p>We'll look for possible connections as new items are reported. Check back soon.</p><a class="button" href="?page=browse">Browse reports</a></div><?php endif; ?></section>
    <?php
    break;

case 'admin':
    require_admin();
    $tab = (string) ($_GET['tab'] ?? 'overview');
    $adminStats = fetch_one($pdo, "SELECT COUNT(*) AS total,
        SUM(status = 'ACTIVE') AS active, SUM(status = 'MATCHED') AS matched,
        SUM(status = 'CLAIMED') AS claimed, SUM(status = 'RECOVERED') AS recovered,
        SUM(status = 'CLOSED') AS closed FROM item_reports") ?? [];
    $pendingClaims = fetch_all($pdo, "SELECT c.*, u.full_name AS claimant, r.item_name, r.report_id,
        r.status AS report_status, l.location_name, m.score FROM claims c
        JOIN users u ON u.user_id = c.user_id JOIN item_reports r ON r.report_id = c.found_report_id
        JOIN locations l ON l.location_id = r.location_id LEFT JOIN matches m ON m.match_id = c.match_id
        WHERE c.claim_status = 'PENDING' ORDER BY c.claim_date ASC");
    $approvedClaims = fetch_all($pdo, "SELECT c.*, u.full_name AS claimant, r.item_name, r.report_id,
        h.handover_id, h.handover_date FROM claims c JOIN users u ON u.user_id = c.user_id
        JOIN item_reports r ON r.report_id = c.found_report_id LEFT JOIN handovers h ON h.claim_id = c.claim_id
        WHERE c.claim_status = 'APPROVED' ORDER BY c.claim_date ASC");
    $pendingMatches = fetch_all($pdo, "SELECT m.*, lost.item_name AS lost_name, found.item_name AS found_name
        FROM matches m JOIN item_reports lost ON lost.report_id = m.lost_report_id
        JOIN item_reports found ON found.report_id = m.found_report_id
        WHERE m.match_status = 'PENDING' ORDER BY m.score DESC");
    $members = $tab === 'users' ? fetch_all($pdo, "SELECT user_id, full_name, email, phone, is_active, created_at
        FROM users WHERE role = 'USER' ORDER BY created_at DESC") : [];
    $allReports = $tab === 'reports' ? fetch_all($pdo, 'SELECT r.*, c.category_name, l.location_name, l.district
        FROM item_reports r JOIN categories c ON c.category_id = r.category_id
        JOIN locations l ON l.location_id = r.location_id ORDER BY r.report_date DESC LIMIT 100') : [];
    ?>
    <section class="dashboard-wrap admin-wrap"><div class="dashboard-heading"><div><span class="eyebrow">SUBIZA CONTROL ROOM</span><h1>Care starts <span>here.</span></h1><p>Review claims carefully, protect private details, and coordinate safe handovers.</p></div><span class="admin-badge">ADMINISTRATOR</span></div>
        <nav class="admin-tabs"><a class="<?= $tab === 'overview' ? 'active' : '' ?>" href="?page=admin">Overview</a><a class="<?= $tab === 'reports' ? 'active' : '' ?>" href="?page=admin&amp;tab=reports">All reports</a><a class="<?= $tab === 'users' ? 'active' : '' ?>" href="?page=admin&amp;tab=users">Members</a><a class="<?= $tab === 'settings' ? 'active' : '' ?>" href="?page=admin&amp;tab=settings">Categories &amp; locations</a></nav>
        <?php if ($tab === 'settings'): ?>
            <div class="dashboard-columns"><section class="dashboard-panel"><span class="eyebrow">ITEM TYPES</span><h2>Categories</h2><form method="post" class="compact-form"><?= csrf_field() ?><input type="hidden" name="action" value="add_category"><label>New category<input name="name" required maxlength="100" placeholder="e.g. Jewellery"></label><label>Description<input name="description" maxlength="500" placeholder="Optional description"></label><button class="button button-small" type="submit">Add category</button></form><div class="tag-list"><?php foreach ($categories as $category): ?><span><?= e($category['category_name']) ?></span><?php endforeach; ?></div></section>
            <section class="dashboard-panel"><span class="eyebrow">PLACES AROUND YOU</span><h2>Locations</h2><form method="post" class="compact-form"><?= csrf_field() ?><input type="hidden" name="action" value="add_location"><label>Location name<input name="name" required maxlength="150" placeholder="e.g. Main bus station"></label><div class="form-row"><label>District<input name="district" maxlength="100"></label><label>Sector<input name="sector" maxlength="100"></label></div><label>Additional details<input name="description" maxlength="500"></label><button class="button button-small" type="submit">Add location</button></form><div class="tag-list"><?php foreach ($locations as $location): ?><span><?= e($location['location_name']) ?></span><?php endforeach; ?></div></section></div>
        <?php elseif ($tab === 'users'): ?><section class="dashboard-panel"><div class="section-title-row"><div><span class="eyebrow">COMMUNITY ACCOUNTS</span><h2>Member accounts <span class="count-pill"><?= count($members) ?></span></h2></div></div><?php if ($members): ?><div class="activity-list"><?php foreach ($members as $member): ?><div class="activity-item"><span class="activity-icon"><?= e(mb_strtoupper(mb_substr($member['full_name'], 0, 1))) ?></span><div><b><?= e($member['full_name']) ?></b><small><?= e($member['email']) ?><?= $member['phone'] ? ' · ' . e($member['phone']) : '' ?> · Joined <?= e(format_date($member['created_at'])) ?></small></div><span class="status status-<?= $member['is_active'] ? 'active' : 'closed' ?>"><?= $member['is_active'] ? 'ACTIVE' : 'SUSPENDED' ?></span><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int) $member['user_id'] ?>"><button class="button button-small <?= $member['is_active'] ? 'button-outline button-danger' : '' ?>" type="submit" data-confirm="<?= $member['is_active'] ? 'Suspend' : 'Restore' ?> this member account?"><?= $member['is_active'] ? 'Suspend' : 'Restore' ?></button></form></div><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>♡</span><b>No member accounts have been registered yet.</b></div><?php endif; ?></section>
        <?php elseif ($tab === 'reports'): ?><div class="section-title-row admin-reports-heading"><div><span class="eyebrow">REPORTING &amp; OVERSIGHT</span><h2>All item reports</h2></div><a class="button button-small" href="?export=reports">Download CSV <span>↓</span></a></div><section class="admin-report-grid"><?php if ($allReports): foreach ($allReports as $report) { $reportCard($report); } else: ?><div class="empty-state"><span>⌕</span><h2>No reports have been submitted.</h2></div><?php endif; ?></section>
        <?php else: ?>
            <div class="summary-grid admin-stats"><div class="summary-card"><span>ALL REPORTS</span><b><?= (int) ($adminStats['total'] ?? 0) ?></b><small><?= (int) ($adminStats['active'] ?? 0) ?> active · <?= (int) ($adminStats['matched'] ?? 0) ?> matched</small></div><div class="summary-card summary-card-peach"><span>CLAIMED</span><b><?= (int) ($adminStats['claimed'] ?? 0) ?></b><small><?= count($pendingClaims) ?> awaiting review</small></div><div class="summary-card summary-card-green"><span>RETURNED HOME</span><b><?= (int) ($adminStats['recovered'] ?? 0) ?></b><small><?= (int) ($adminStats['closed'] ?? 0) ?> reports closed</small></div></div>
            <section class="dashboard-panel admin-queue"><div class="section-title-row"><div><span class="eyebrow">OWNERSHIP CHECKS</span><h2>Claims awaiting review <span class="count-pill"><?= count($pendingClaims) ?></span></h2></div></div><?php if ($pendingClaims): ?><div class="review-list"><?php foreach ($pendingClaims as $claim): ?><article class="review-card"><div class="review-head"><span class="review-icon">♡</span><div><span class="eyebrow">CLAIM FOR “<?= e($claim['item_name']) ?>”</span><h3><?= e($claim['claimant']) ?> <small>· <?= e(format_date($claim['claim_date'], 'M j, Y · g:i a')) ?></small></h3><span class="review-context"><?= e($claim['location_name']) ?><?= $claim['score'] ? ' · ' . (int) $claim['score'] . '% possible match' : '' ?></span></div><a class="text-link" href="?page=report&amp;id=<?= (int) $claim['report_id'] ?>">View report &rarr;</a></div><div class="proof-box"><b>PRIVATE OWNERSHIP PROOF — DO NOT SHARE</b><p><?= nl2br(e($claim['proof_description'])) ?></p></div><div class="review-actions"><?php foreach (['APPROVED' => 'Approve claim', 'REJECTED' => 'Reject claim'] as $decision => $label): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="review_claim"><input type="hidden" name="claim_id" value="<?= (int) $claim['claim_id'] ?>"><input type="hidden" name="decision" value="<?= e($decision) ?>"><button class="button button-small <?= $decision === 'REJECTED' ? 'button-outline button-danger' : '' ?>" type="submit" data-confirm="<?= e($label) ?> for this item?"><?= e($label) ?></button></form><?php endforeach; ?></div></article><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>✓</span><b>All caught up. No claims need review.</b></div><?php endif; ?></section>
            <section class="dashboard-panel admin-queue"><div class="section-title-row"><div><span class="eyebrow">SAFE RETURNS</span><h2>Approved claims &amp; handovers <span class="count-pill"><?= count($approvedClaims) ?></span></h2></div></div><?php if ($approvedClaims): ?><div class="activity-list"><?php foreach ($approvedClaims as $claim): ?><div class="activity-item"><span class="activity-icon claim-icon">♡</span><div><b><?= e($claim['item_name']) ?> · <?= e($claim['claimant']) ?></b><small><?= $claim['handover_id'] ? 'Handed over ' . e(format_date($claim['handover_date'])) : 'Approved ' . e(format_date($claim['claim_date'])) ?></small></div><?php if (!$claim['handover_id']): ?><form method="post" class="handover-form"><?= csrf_field() ?><input type="hidden" name="action" value="record_handover"><input type="hidden" name="claim_id" value="<?= (int) $claim['claim_id'] ?>"><input name="remarks" maxlength="1000" placeholder="Handover note (optional)" aria-label="Handover note"><button class="button button-small" type="submit" data-confirm="Confirm the item has been safely returned?">Record return</button></form><?php else: ?><span class="status status-recovered">RETURNED</span><?php endif; ?></div><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>↗</span><b>Approved claims will appear here for safe handover.</b></div><?php endif; ?></section>
            <section class="dashboard-panel admin-queue"><div class="section-title-row"><div><div><span class="eyebrow">MATCH QUALITY</span><h2>Possible matches <span class="count-pill"><?= count($pendingMatches) ?></span></h2></div></div></div><?php if ($pendingMatches): ?><div class="activity-list"><?php foreach ($pendingMatches as $match): ?><div class="activity-item"><span class="match-score match-score-small"><?= (int) $match['score'] ?>%</span><div><b><?= e($match['lost_name']) ?> ↔ <?= e($match['found_name']) ?></b><small>Algorithm suggestion only · <?= e(format_date($match['match_date'])) ?></small></div><div class="review-actions"><?php foreach (['CONFIRMED' => 'Confirm', 'REJECTED' => 'Dismiss'] as $decision => $label): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="review_match"><input type="hidden" name="match_id" value="<?= (int) $match['match_id'] ?>"><input type="hidden" name="decision" value="<?= e($decision) ?>"><button class="button button-small <?= $decision === 'REJECTED' ? 'button-outline' : '' ?>" type="submit"><?= e($label) ?></button></form><?php endforeach; ?></div></div><?php endforeach; ?></div><?php else: ?><div class="empty-mini"><span>⌕</span><b>There are no pending matches to review.</b></div><?php endif; ?></section>
        <?php endif; ?>
    </section>
    <?php
    break;

case 'forbidden':
    ?><section class="empty-state page-empty"><span>🔒</span><h1>That space is for administrators.</h1><p>You are signed in, but this page is restricted.</p><a class="button" href="?page=dashboard">Back to my activity</a></section><?php
    break;

default:
    http_response_code(404);
    ?><section class="empty-state page-empty"><span>⌕</span><h1>We can’t find that page.</h1><a class="button" href="index.php">Back to SUBIZA</a></section><?php
endswitch;

render_footer();
