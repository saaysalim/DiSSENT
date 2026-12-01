<?php
/*
 * Helpers for the super admin page (admin.php), 01/12/2026:
 *   admin_time()           one date format everywhere: 01/12/2026 22:16 UTC
 *   admin_system_status()  live checks of the website, database, AI service, email and
 *                          blockchain service, with short timeouts (cached for 60 seconds)
 * The checks never write to the PHP log, so an offline service does not fill it.
 */

const ADMIN_STATUS_CACHE_SECONDS = 60;

// All times in the database and in PHP are UTC (checked 01/12/2026).
function admin_time($value)
{
    $timestamp = is_int($value) ? $value : strtotime((string) $value);
    return $timestamp ? date('d/m/Y H:i', $timestamp) . ' UTC' : '';
}

// One quiet HTTP request. Returns array(http_code, curl_errno); http_code 0 = no answer.
function admin_probe($url, array $headers = array(), $timeout = 2.0)
{
    if (!function_exists('curl_init')) {
        return array(0, -1, '');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => (int) min(1500, $timeout * 1000),
        CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ));
    $body = curl_exec($ch);
    $code = $body === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);

    return array($code, $errno, is_string($body) ? $body : '');
}

// host:port of a URL, for the status text (never the full URL or a key).
function admin_url_host($url)
{
    $parts = parse_url((string) $url);
    return ($parts['host'] ?? '?') . (isset($parts['port']) ? ':' . $parts['port'] : '');
}

/*
 * Returns array('checked_at' => timestamp, 'items' => array(key => array(label, state, text))).
 * state: ok (working), warn (works partly), down (not working), off (switched off on purpose).
 */
function admin_system_status($force = false)
{
    $cached = $_SESSION['admin_system_status'] ?? null;
    if (!$force && is_array($cached) && (time() - (int) ($cached['checked_at'] ?? 0)) < ADMIN_STATUS_CACHE_SECONDS) {
        return $cached;
    }

    global $conn;
    $items = array();

    $items['website'] = array('Website', 'ok', 'Running (PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ').');

    // Database
    try {
        $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT VERSION()'));
        $items['database'] = $row
            ? array('Database', 'ok', 'Connected (MySQL ' . preg_replace('/[^0-9.].*$/', '', (string) $row[0]) . ').')
            : array('Database', 'down', 'Not answering.');
    } catch (Throwable $error) {
        $items['database'] = array('Database', 'down', 'Not answering.');
    }

    // AI service (message check). AI_ENABLED decides whether the website uses it.
    // Same rule as compliance_ai_enabled(): only AI_ENABLED=1 switches the AI check on.
    $ai_enabled = getenv('AI_ENABLED') === '1';
    $ai_url = rtrim((string) (getenv('AI_SERVICE_URL') ?: 'http://ai:8000'), '/');
    list($code, , $body) = admin_probe($ai_url . '/health', array('Accept: application/json'), 2.0);
    $health = json_decode($body, true);
    $ai_running = $code === 200 && is_array($health) && ($health['status'] ?? '') === 'ok';
    $model = $ai_running ? preg_replace('/[^A-Za-z0-9._:-]/', '', (string) ($health['model'] ?? '')) : '';

    if ($ai_enabled) {
        $items['ai'] = $ai_running
            ? array('AI service', 'ok', 'Running and used for the message check (model ' . $model . ').')
            : array('AI service', 'down', 'Not answering. Messages are held for review until it is back (fail-safe).');
    } else {
        $items['ai'] = array('AI service', 'off', $ai_running
            ? 'Running (model ' . $model . '), but not used: AI_ENABLED=0, so the rule-based check is used.'
            : 'Not used (AI_ENABLED=0): the rule-based check is used.');
    }

    // Email: can the SMTP server be reached?
    $mail = function_exists('mail_settings') ? mail_settings() : array('host' => getenv('SMTP_HOST') ?: 'mailpit', 'port' => (int) (getenv('SMTP_PORT') ?: 1025));
    $errno = 0;
    $errstr = '';
    $socket = @fsockopen((string) $mail['host'], (int) $mail['port'], $errno, $errstr, 1.5);
    if ($socket) {
        fclose($socket);
        $items['email'] = array('Email', 'ok', 'Mail server reachable (' . $mail['host'] . ':' . (int) $mail['port'] . ').');
    } else {
        $items['email'] = array('Email', 'down', 'Mail server not reachable (' . $mail['host'] . ':' . (int) $mail['port'] . '): emails are not sent.');
    }

    // Blockchain service (securecomm + Hyperledger Fabric).
    $bc_url = defined('BLOCKCHAIN_API_URL') ? rtrim((string) BLOCKCHAIN_API_URL, '/') : '';
    $bc_key = defined('BLOCKCHAIN_API_KEY') ? (string) BLOCKCHAIN_API_KEY : '';
    if ($bc_url === '' || $bc_key === '') {
        $items['blockchain'] = array('Blockchain service', 'down', 'Not configured (BLOCKCHAIN_API_URL or the API key is missing).');
    } else {
        list($code) = admin_probe($bc_url . '/api/verification/history?limit=1', array('Accept: application/json', 'X-API-Key: ' . $bc_key), 3.0);
        if ($code >= 200 && $code < 300) {
            $items['blockchain'] = array('Blockchain service', 'ok', 'Online: the service and the blockchain answer.');
        } elseif ($code === 401 || $code === 403) {
            $items['blockchain'] = array('Blockchain service', 'down', 'Running, but it refused the API key (HTTP ' . $code . ').');
        } elseif ($code > 0) {
            $items['blockchain'] = array('Blockchain service', 'warn', 'Running, but the blockchain did not answer (HTTP ' . $code . '). Is Hyperledger Fabric running?');
        } else {
            $items['blockchain'] = array('Blockchain service', 'down', 'Offline: nothing answers at ' . admin_url_host($bc_url) . ' (securecomm is not running).');
        }
    }

    $status = array('checked_at' => time(), 'items' => $items);
    $_SESSION['admin_system_status'] = $status;
    return $status;
}

/* -------------------------------------------------
   Audit log (admin_actions): report decisions, blockchain attempts, and the
   super admin's own actions (organisations, partner admins, contact messages).
------------------------------------------------- */

// Writes one audit row. $o: report_id, organisation_id, target_type, target_id, details, reason.
function admin_audit($actor_id, $action, array $o = array())
{
    global $conn;

    $report_id = isset($o['report_id']) ? (int) $o['report_id'] : null;
    $organisation_id = isset($o['organisation_id']) ? (int) $o['organisation_id'] : null;
    $target_type = isset($o['target_type']) ? substr((string) $o['target_type'], 0, 30) : null;
    $target_id = isset($o['target_id']) ? (int) $o['target_id'] : null;
    $details = isset($o['details']) ? mb_substr((string) $o['details'], 0, 255, 'UTF-8') : null;
    $reason = isset($o['reason']) && $o['reason'] !== '' ? (string) $o['reason'] : null;
    $action = substr((string) $action, 0, 50);
    $actor_id = (int) $actor_id;

    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO admin_actions (admin_id, report_id, action, reason, organisation_id, target_type, target_id, details)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt || !mysqli_stmt_bind_param($stmt, 'iissisis', $actor_id, $report_id, $action, $reason, $organisation_id, $target_type, $target_id, $details) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Could not write the audit log.');
    }
    mysqli_stmt_close($stmt);
}

// Validated filters from the query string: org ('' | 'shared' | 'site' | id), action, from, to (YYYY-MM-DD).
function admin_audit_filters(array $input)
{
    $date = function ($value) {
        $value = is_string($value) ? trim($value) : '';
        $d = DateTime::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $d && $d->format('Y-m-d') === $value ? $value : '';
    };
    $org = is_string($input['org'] ?? null) ? $input['org'] : '';
    if (!in_array($org, array('', 'shared', 'site'), true) && !ctype_digit($org)) {
        $org = '';
    }
    $action = is_string($input['action'] ?? null) ? mb_substr(trim($input['action']), 0, 50, 'UTF-8') : '';

    return array('org' => $org, 'action' => $action, 'from' => $date($input['from'] ?? ''), 'to' => $date($input['to'] ?? ''));
}

/*
 * Audit rows, newest first. The organisation of a row is the reviewer's organisation or,
 * for actions on a report, the report's review list; 'shared' = shared queue, 'site' = none.
 */
function admin_audit_rows(array $f, $limit = 300)
{
    global $conn;

    $where = array('1=1');
    $types = '';
    $values = array();
    $org_expr = 'COALESCE(aa.organisation_id, r.organisation_id)';

    if ($f['org'] === 'shared') {
        $where[] = "aa.report_id IS NOT NULL AND $org_expr IS NULL";
    } elseif ($f['org'] === 'site') {
        $where[] = "aa.report_id IS NULL AND aa.organisation_id IS NULL";
    } elseif ($f['org'] !== '') {
        $where[] = "$org_expr = ?";
        $types .= 'i';
        $values[] = (int) $f['org'];
    }
    if ($f['action'] !== '') {
        $where[] = 'aa.action = ?';
        $types .= 's';
        $values[] = $f['action'];
    }
    if ($f['from'] !== '') {
        $where[] = 'aa.action_at >= ?';
        $types .= 's';
        $values[] = $f['from'] . ' 00:00:00';
    }
    if ($f['to'] !== '') {
        $where[] = 'aa.action_at < DATE_ADD(?, INTERVAL 1 DAY)';
        $types .= 's';
        $values[] = $f['to'] . ' 00:00:00';
    }

    $limit = max(1, min(5000, (int) $limit));
    $stmt = mysqli_prepare(
        $conn,
        "SELECT aa.id, aa.admin_id, aa.action, aa.action_at, aa.reason, aa.report_id, aa.target_type, aa.target_id, aa.details,
                r.title AS report_title, u.fullname AS admin_name, u.role AS admin_role,
                o.name AS organisation_name, $org_expr AS row_organisation_id
         FROM admin_actions aa
         LEFT JOIN reports r ON r.id = aa.report_id
         LEFT JOIN users u ON u.id = aa.admin_id
         LEFT JOIN organisations o ON o.id = $org_expr
         WHERE " . implode(' AND ', $where) . "
         ORDER BY aa.action_at DESC, aa.id DESC
         LIMIT $limit"
    );
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Audit log could not be loaded.');
    }
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// Distinct actions, for the filter list.
function admin_audit_actions()
{
    return array_column(db_rows('SELECT DISTINCT action FROM admin_actions ORDER BY action'), 'action');
}

// What an audit row is about, in words.
function admin_audit_subject(array $row)
{
    if ($row['report_id'] !== null) {
        return 'Report #' . (int) $row['report_id'] . ' “' . ($row['report_title'] ?? 'deleted report') . '”';
    }
    $labels = array('organisation' => 'Organisation', 'user' => 'Account', 'contact_message' => 'Contact message');
    $subject = ($labels[$row['target_type']] ?? 'Item') . ($row['target_id'] !== null ? ' #' . (int) $row['target_id'] : '');
    return $row['details'] !== null && $row['details'] !== '' ? $subject . ' (' . $row['details'] . ')' : $subject;
}

/*
 * Groups runs of identical rows next to each other (same person, action, subject and reason),
 * for example 4 failed blockchain attempts in a row: count, first and last time.
 */
function admin_audit_group(array $rows)
{
    $groups = array();
    foreach ($rows as $row) {
        $key = implode('|', array($row['admin_id'], $row['action'], $row['report_id'], $row['target_type'], $row['target_id'], $row['details'], $row['reason']));
        $last = count($groups) - 1;
        if ($last >= 0 && $groups[$last]['key'] === $key) {
            $groups[$last]['count']++;
            $groups[$last]['first_at'] = $row['action_at'];
        } else {
            $groups[] = array('key' => $key, 'row' => $row, 'count' => 1, 'first_at' => $row['action_at']);
        }
    }
    return $groups;
}
