<?php
/*
 * Automatic check of submitted reports (partner review workflow, step 5, 01/12/2026).
 *
 * Every report is checked with the same check as messages (backend/compliance.php):
 * the AI service when AI_ENABLED=1, otherwise the rules. The result is saved in
 * report_ai_checks for the partner admins. The check never approves or rejects:
 * a person always decides. "Flagged" = the check suggested a review, or it did not work
 * (fail-safe). The journalist only sees "Needs extra review", never the reasons.
 * The text of the PDF is not checked (the reviewer sees this note).
 */
require_once __DIR__ . '/compliance.php';

// The text that is checked: title, description, location and evidence link.
function report_check_text($report)
{
    return trim(implode("\n", array_filter(array(
        (string) ($report['title'] ?? ''),
        (string) ($report['description'] ?? ''),
        (string) ($report['location'] ?? ''),
        (string) ($report['evidence'] ?? ''),
    ), 'strlen')));
}

/*
 * Runs the check for one report and saves the result. Never throws; returns the saved
 * array(status, decision, flagged). A report without a saved result counts as flagged.
 */
function report_check_run(array $report)
{
    $result = compliance_run(report_check_text($report), null, array(), array());

    if (isset($result['ai']) && is_array($result['ai'])) {
        $ai = $result['ai'];
    } else {
        // Rule-based check (AI_ENABLED=0), or the check failed before the AI answered.
        $labels = compliance_reason_labels();
        $failed = in_array('check_failed', $result['reasons'], true);
        $ai = array(
            'status' => $failed ? 'failed' : 'ok',
            'decision' => $result['decision'],
            'risk_level' => 'unknown',
            'reasons' => array_map(function ($code) use ($labels) {
                return $labels[$code] ?? $code;
            }, $result['reasons']),
            'citations' => array(),
            'steps' => array(),
            'model_name' => $failed ? 'unavailable' : COMPLIANCE_CHECKER,
            'latency_ms' => 0,
        );
    }

    $status = ($ai['status'] ?? '') === 'ok' ? 'ok' : 'failed';
    $decision = ($ai['decision'] ?? '') === 'ALLOW' && $status === 'ok' ? 'ALLOW' : 'REVIEW';

    try {
        global $conn;
        $json = static function ($value) {
            return json_encode(is_array($value) ? array_values($value) : array(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        };
        $stmt = mysqli_prepare(
            $conn,
            'INSERT INTO report_ai_checks (report_id, status, decision, risk_level, reasons, citations, steps, model_name, latency_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), decision = VALUES(decision), risk_level = VALUES(risk_level),
                 reasons = VALUES(reasons), citations = VALUES(citations), steps = VALUES(steps),
                 model_name = VALUES(model_name), latency_ms = VALUES(latency_ms), created_at = CURRENT_TIMESTAMP'
        );
        $report_id = (int) $report['id'];
        $risk = mb_substr((string) ($ai['risk_level'] ?? 'unknown'), 0, 20, 'UTF-8');
        $reasons = $json($ai['reasons'] ?? array());
        $citations = $json($ai['citations'] ?? array());
        $steps = $json($ai['steps'] ?? array());
        $model = mb_substr((string) ($ai['model_name'] ?? 'unavailable'), 0, 60, 'UTF-8');
        $latency = (int) ($ai['latency_ms'] ?? 0);
        if (!$stmt || !mysqli_stmt_bind_param($stmt, 'isssssssi', $report_id, $status, $decision, $risk, $reasons, $citations, $steps, $model, $latency) || !mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Report check not saved.');
        }
        mysqli_stmt_close($stmt);
    } catch (Throwable $error) {
        // Never log the report text.
        error_log('DiSSENT: report check result not saved for report ' . (int) ($report['id'] ?? 0));
    }

    return array('status' => $status, 'decision' => $decision, 'flagged' => $decision === 'REVIEW');
}

// The saved check results for these report ids: id => row (reasons, citations, steps decoded).
function report_checks(array $report_ids)
{
    $ids = array_values(array_unique(array_map('intval', $report_ids)));
    if (!$ids) {
        return array();
    }
    $rows = db_rows('SELECT * FROM report_ai_checks WHERE report_id IN (' . implode(',', $ids) . ')');
    $out = array();
    foreach ($rows as $row) {
        foreach (array('reasons', 'citations', 'steps') as $key) {
            $decoded = json_decode((string) $row[$key], true);
            $row[$key] = is_array($decoded) ? $decoded : array();
        }
        $out[(int) $row['report_id']] = $row;
    }
    return $out;
}

// Flagged: the check suggested a review or failed, or there is no result (fail-safe).
function report_is_flagged($check)
{
    return !is_array($check) || $check['decision'] === 'REVIEW' || $check['status'] !== 'ok';
}

// After a partner admin's decision: record it and whether it matched the check (for the evaluation).
function report_check_record_decision($report_id, $approved)
{
    try {
        global $conn;
        $decision = $approved ? 'approved' : 'rejected';
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE report_ai_checks
             SET admin_decision = ?, admin_decided_at = CURRENT_TIMESTAMP,
                 admin_agreed = IF(status = 'ok', (decision = 'REVIEW' AND ? = 'rejected') OR (decision = 'ALLOW' AND ? = 'approved'), NULL)
             WHERE report_id = ?"
        );
        $report_id = (int) $report_id;
        mysqli_stmt_bind_param($stmt, 'sssi', $decision, $decision, $decision, $report_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (Throwable $error) {
        error_log('DiSSENT: report check decision not recorded for report ' . (int) $report_id);
    }
}

/*
 * What the author sees: "Pending review", "Needs extra review", "Published" or "Rejected".
 * Never the check's reasons.
 */
function report_author_status($status, $flagged)
{
    if ($status === 'Approved') {
        return array('Published', 'Published in the Media Centre.');
    }
    if ($status === 'Rejected') {
        return array('Rejected', 'Not published. The reason is shown with the report.');
    }
    if ($status === 'Withdrawn') {
        return array('Withdrawn', 'Taken off Publications after you asked. Its blockchain record stays.');
    }
    if ($flagged) {
        return array('Needs extra review', 'An automatic check found details that need a closer look. A partner admin reads every report and decides.');
    }
    return array('Pending review', 'Waiting for a partner admin to review it.');
}
