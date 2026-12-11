<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';

require_login();
require_once __DIR__ . '/../backend/report_check.php';
require_once __DIR__ . '/../backend/admin_tools.php';   // admin_time(): DD/MM/YYYY HH:MM UTC
require_once __DIR__ . '/../backend/pdf_clean.php';     // removes PDF metadata
require_once __DIR__ . '/../backend/report_manage.php'; // delete, removal requests, duplicates (addition A)

$user_id = (int) $_SESSION['user_id'];
$max_document_size = 5 * 1024 * 1024;

/*
 * Expected project layout:
 *
 * DiSSENT-clean/
 *   private/report-documents/
 *   docs/
 *     Pages/reports.php
 *
 * The private folder must be outside the PHP server's document root.
 * It is created automatically when the first PDF is uploaded.
 */
$document_directory =
    dirname(__DIR__, 2) . '/private/report-documents';

/* Execute a prepared query and report failures consistently. */
$report_query = static function (
    $sql,
    $types = '',
    array $values = array()
) use ($conn) {
    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        throw new RuntimeException('Could not prepare database query.');
    }

    try {
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$values);
        }

        if (!mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Could not execute database query.');
        }

        return $stmt;
    } catch (Throwable $exception) {
        mysqli_stmt_close($stmt);
        throw $exception;
    }
};

/*
 * Reviewer access, from the current database role: a partner admin may open the reports
 * (and documents) in their review list: their organisation's reports and the shared queue.
 * Super admins do not review reports. Everyone else only sees their own reports.
 */
$is_admin = false;
$reviewer_organisation_id = 0;
$current_account = null;

try {
    $current_account = account_current();
    if ($current_account && in_array($current_account['role'], REVIEWER_ROLES, true) && $current_account['organisation_id']) {
        $is_admin = true;
        $reviewer_organisation_id = (int) $current_account['organisation_id'];
    }
} catch (Throwable $exception) {
    error_log('DiSSENT: report reviewer permission check failed.');
}

// Reports can only be submitted once the email address is confirmed (phase 7).
require_once __DIR__ . '/../backend/email_confirm.php';
$email_confirmed = is_array($current_account) && $current_account['email_confirmed'];

/* Validate that the storage folder is outside the public web folder. */
$private_directory = static function ($create = false) use (
    $document_directory
) {
    if ($create && !is_dir($document_directory)) {
        if (
            !mkdir($document_directory, 0700, true) &&
            !is_dir($document_directory)
        ) {
            throw new RuntimeException(
                'Could not create private document storage.'
            );
        }
    }

    $storage = realpath($document_directory);
    $web_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');

    if ($storage === false || $web_root === false) {
        throw new RuntimeException(
            'Could not validate the private storage location.'
        );
    }

    $normalize = static function ($path) {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        return DIRECTORY_SEPARATOR === '\\'
            ? strtolower($path)
            : $path;
    };

    $storage_check = $normalize($storage);
    $root_check = $normalize($web_root);

    if (
        $storage_check === $root_check ||
        strpos($storage_check, $root_check . '/') === 0
    ) {
        throw new RuntimeException(
            'Document storage must be outside the public web folder.'
        );
    }

    return $storage;
};

/*
 * Protected PDF download.
 * The browser receives a download, not a public storage URL.
 */
if (isset($_GET['document'])) {
    $document_input = $_GET['document'];

    $document_id = is_string($document_input)
        ? filter_var(
            $document_input,
            FILTER_VALIDATE_INT,
            array('options' => array('min_range' => 1))
        )
        : false;

    if (!$document_id) {
        http_response_code(400);
        exit('Invalid document request.');
    }

    try {
        $stmt = $report_query(
            "SELECT d.original_name, d.stored_name, d.file_size
            FROM report_documents d
            JOIN reports r ON r.id = d.report_id
            WHERE d.id = ?
            AND (r.user_id = ? OR (? = 1 AND (r.organisation_id IS NULL OR r.organisation_id = ?)))
            LIMIT 1",
            'iiii',
            array($document_id, $user_id, $is_admin ? 1 : 0, $reviewer_organisation_id)
        );

        $result = mysqli_stmt_get_result($stmt);
        $document = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if (!$document) {
            http_response_code(404);
            exit('Document not found or access is not permitted.');
        }

        if (
            !preg_match(
                '/\A[a-f0-9]{48}\.pdf\z/',
                $document['stored_name']
            )
        ) {
            throw new RuntimeException('Invalid stored document name.');
        }

        $directory = $private_directory();
        $path = $directory . DIRECTORY_SEPARATOR
            . $document['stored_name'];

        if (
            is_link($path) ||
            !is_file($path) ||
            !is_readable($path)
        ) {
            http_response_code(404);
            exit('The document file is unavailable.');
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Could not open document.');
        }

        session_write_close();

        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header(
            'Content-Disposition: attachment; filename="report-document.pdf"; '
            . "filename*=UTF-8''"
            . rawurlencode($document['original_name'])
        );
        header('Content-Length: ' . filesize($path));

        fpassthru($handle);
        fclose($handle);
        exit();
    } catch (Throwable $exception) {
        error_log(
            'DiSSENT document download: ' . $exception->getMessage()
        );
        http_response_code(500);
        exit('The document could not be downloaded. Please try again later.');
    }
}

$errors = array();
$success = $_SESSION['report_success'] ?? '';
unset($_SESSION['report_success']);
// A refused delete or removal request (addition A).
$action_error = $_SESSION['report_action_error'] ?? '';
unset($_SESSION['report_action_error']);
// Set when the new report looks like one sent in the last 24 hours (addition A).
$duplicate_warning = null;

$form = array(
    'title' => '',
    'category' => '',
    'description' => '',
    'location' => '',
    'evidence' => ''
);
// Publishing choices on the form: name hidden by default, PDF published by default.
$form_show_name = 1;   // names are shown unless the author ticks "Hide my name" (11/12/2026)
$form_pdf_public = 1;

/*
 * An owner or admin can open a single report:
 * reports.php?review=3
 */
$review_id = null;

if (isset($_GET['review'])) {
    $review_input = $_GET['review'];

    $review_id = is_string($review_input)
        ? filter_var(
            $review_input,
            FILTER_VALIDATE_INT,
            array('options' => array('min_range' => 1))
        )
        : false;

    if (!$review_id) {
        http_response_code(400);
        exit('Invalid report ID.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /*
     * PHP may discard the entire request when post_max_size is exceeded.
     */
    if (in_array($_POST['action'] ?? '', array('delete_report', 'request_removal'), true)) {
        // Addition A: the author deletes a Pending/Rejected report, or asks for an approved one
        // to be removed. Checked on the server (only the author, only those statuses).
        verify_csrf();
        $managed_id = (int) ($_POST['report_id'] ?? 0);
        try {
            $managed = $_POST['action'] === 'delete_report'
                ? report_delete_own($user_id, $managed_id)
                : report_request_removal($user_id, $managed_id, is_string($_POST['removal_reason'] ?? null) ? $_POST['removal_reason'] : '');
        } catch (Throwable $exception) {
            error_log('DiSSENT: report action failed: ' . get_class($exception));
            $managed = array(false, 'This could not be saved. Please try again.');
        }
        $_SESSION[$managed[0] ? 'report_success' : 'report_action_error'] = $managed[1];
        header('Location: reports.php' . ($managed[0] && $_POST['action'] === 'delete_report' ? '#myReportsHeading' : '#report-' . $managed_id), true, 303);
        exit();
    } elseif (($_POST['action'] ?? '') === 'publish_settings') {
        /*
         * "Hide my name" and "Publish my PDF" for one of the author's own reports
         * (plan phase 1). Takes effect at once, also for reports that are already published.
         */
        verify_csrf();
        $settings_id = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        $show_name = ($_POST['hide_author_name'] ?? '') === '1' ? 0 : 1;
        $pdf_public = ($_POST['pdf_public'] ?? '') === '1' ? 1 : 0;
        try {
            $found = false;
            if ($settings_id) {
                // Only the author's own report.
                $stmt = $report_query('SELECT id FROM reports WHERE id = ? AND user_id = ?', 'ii', array($settings_id, $user_id));
                $found = (bool) mysqli_fetch_row(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
            }
            $pdf_failed = false;
            if ($found) {
                mysqli_stmt_close($report_query(
                    'UPDATE reports SET show_author_name = ?, author_name_choice_at = UTC_TIMESTAMP(), pdf_public = ? WHERE id = ? AND user_id = ?',
                    'iiii',
                    array($show_name, $pdf_public, $settings_id, $user_id)
                ));
                // Older uploads are cleaned when the author chooses to publish the PDF.
                if ($pdf_public === 1 && report_pdf_clean($settings_id) === 'failed') {
                    $pdf_public = 0;
                    $pdf_failed = true;
                }
            }
            $_SESSION['report_success'] = $found
                ? 'Saved for report #' . (int) $settings_id . ': your name is ' . ($show_name ? 'shown' : 'hidden (byline "DiSSENT contributor")')
                    . ' and the PDF is ' . ($pdf_public ? 'published with the report' : 'not public') . ' once it is approved.'
                    . ($pdf_failed ? ' ' . PDF_CLEAN_FAILED_MESSAGE : '')
                : 'This report could not be found.';
        } catch (Throwable $exception) {
            error_log('DiSSENT: publish settings not saved for report ' . (int) $settings_id);
            $_SESSION['report_success'] = 'Your choice could not be saved. Please try again.';
        }
        header('Location: reports.php#report-' . (int) $settings_id, true, 303);
        exit();
    } elseif (empty($_POST) && empty($_FILES)) {
        $errors[] =
            'The upload was larger than the server allows (8 MB for the whole form). '
            . 'Choose a PDF of up to 5 MB and try again.';
    } elseif (!$email_confirmed) {
        verify_csrf();
        $errors[] = 'Please confirm your email address before submitting a report. Use "Resend link" if you need a new link.';
    } else {
        verify_csrf();

        foreach ($form as $field => $value) {
            $input = $_POST[$field] ?? '';

            $form[$field] = is_string($input)
                ? trim($input)
                : '';
        }
        $form_show_name = ($_POST['hide_author_name'] ?? '') === '1' ? 0 : 1;
        $form_pdf_public = ($_POST['pdf_public'] ?? '') === '1' ? 1 : 0;

        // Category: one of report_categories(), or "Other" with the person's own words.
        $category_choice = $form['category'];
        list($form['category'], $category_error) = category_from_post('category', report_categories());

        if ($form['title'] === '') {
            $errors[] = 'Please enter a report title.';
        }

        if ($category_choice === '') {
            $errors[] = 'Please choose a category.';
        } elseif ($category_error !== '') {
            $errors[] = $category_error;
        }

        if ($form['description'] === '') {
            $errors[] = 'Please describe your report.';
        }

        $limits = array(
            'title' => 255,
            'category' => 100,
            'location' => 255,
            'description' => 60000
        );

        foreach ($limits as $field => $limit) {
            if (strlen($form[$field]) > $limit) {
                $errors[] =
                    'The ' . $field . ' is too long. Please shorten it.';
            }
        }

        if ($form['evidence'] !== '') {
            $scheme = strtolower(
                (string) parse_url($form['evidence'], PHP_URL_SCHEME)
            );

            if (
                strlen($form['evidence']) > 255 ||
                !filter_var($form['evidence'], FILTER_VALIDATE_URL) ||
                !in_array($scheme, array('http', 'https'), true)
            ) {
                $errors[] =
                    'Enter a valid HTTP or HTTPS evidence link '
                    . 'up to 255 characters.';
            }
        }

        $upload = $_FILES['report_document'] ?? null;
        $has_document = false;
        $original_name = '';
        $document_size = 0;

        if ($upload !== null) {
            if (
                !is_array($upload) ||
                !isset(
                    $upload['error'],
                    $upload['name'],
                    $upload['tmp_name']
                ) ||
                !is_int($upload['error']) ||
                !is_string($upload['name']) ||
                !is_string($upload['tmp_name'])
            ) {
                $errors[] = 'The uploaded document is invalid.';
            } elseif ($upload['error'] !== UPLOAD_ERR_NO_FILE) {
                // Say exactly what went wrong with the file.
                if (in_array($upload['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
                    $errors[] =
                        'The PDF is larger than the server allows (6 MB). '
                        . 'The limit for reports is 5 MB. Choose a smaller file.';
                } elseif ($upload['error'] === UPLOAD_ERR_PARTIAL) {
                    $errors[] =
                        'The upload was interrupted before the whole PDF arrived. '
                        . 'Please try again.';
                } elseif ($upload['error'] !== UPLOAD_ERR_OK) {
                    $errors[] =
                        'The server could not save the upload. Please try again later.';
                } elseif (!is_uploaded_file($upload['tmp_name'])) {
                    $errors[] = 'The uploaded document could not be validated.';
                } else {
                    $document_size = filesize($upload['tmp_name']);
                    $upload_name = basename(str_replace('\\', '/', $upload['name']));

                    if ($document_size === false || $document_size < 1) {
                        $errors[] = 'The PDF is empty (0 bytes). Choose another file.';
                    } elseif ($document_size > $max_document_size) {
                        $errors[] = 'The PDF is larger than 5 MB. Choose a smaller file.';
                    } elseif (mb_strlen($upload_name, 'UTF-8') > 150) {
                        $errors[] =
                            'The file name is longer than 150 characters. '
                            . 'Rename the file and try again.';
                    } elseif (strtolower(pathinfo($upload_name, PATHINFO_EXTENSION)) !== 'pdf') {
                        $errors[] = 'The file is not a PDF. Its name must end in .pdf.';
                    } else {
                        $original_name = basename(
                            str_replace('\\', '/', $upload['name'])
                        );

                        $original_name = preg_replace(
                            '/[\x00-\x1F\x7F]/',
                            '',
                            $original_name
                        );

                        if (
                            $original_name === '' ||
                            strlen($original_name) > 255 ||
                            preg_match('//u', $original_name) !== 1 ||
                            strtolower(
                                pathinfo($original_name, PATHINFO_EXTENSION)
                            ) !== 'pdf'
                        ) {
                            $errors[] =
                                'The file name has characters that cannot be used. '
                                . 'Rename the file and try again.';
                        } elseif (!class_exists('finfo')) {
                            $errors[] =
                                'Document validation is unavailable '
                                . 'on the server.';
                        } else {
                            try {
                                $finfo = new finfo(FILEINFO_MIME_TYPE);
                                $mime = $finfo->file($upload['tmp_name']);
                                $signature = file_get_contents(
                                    $upload['tmp_name'],
                                    false,
                                    null,
                                    0,
                                    5
                                );

                                if (
                                    $mime !== 'application/pdf' ||
                                    $signature !== '%PDF-'
                                ) {
                                    $errors[] =
                                        'The file is not a PDF. Its name ends in .pdf, '
                                        . 'but the content is a different kind of file.';
                                } else {
                                    $has_document = true;
                                }
                            } catch (Throwable $exception) {
                                $errors[] =
                                    'The document could not be validated.';
                            }
                        }
                    }
                }
            }
        }

        // Addition A: the same title, or almost the same text, from this author in the last
        // 24 hours: ask first ("Send anyway" sends duplicate_ok=1).
        if (empty($errors) && ($_POST['duplicate_ok'] ?? '') !== '1') {
            try {
                $duplicate_warning = report_find_duplicate($user_id, $form['title'], $form['description']);
            } catch (Throwable $exception) {
                error_log('DiSSENT: duplicate check failed: ' . get_class($exception));
            }
        }

        if (empty($errors) && $duplicate_warning === null) {
            $stored_path = null;
            $transaction_started = false;

            try {
                /*
                 * Validate storage before saving any database records.
                 */
                if ($has_document) {
                    $directory = $private_directory(true);
                    $stored_name = bin2hex(random_bytes(24)) . '.pdf';
                    $stored_path =
                        $directory . DIRECTORY_SEPARATOR . $stored_name;

                    if (
                        !move_uploaded_file(
                            $upload['tmp_name'],
                            $stored_path
                        )
                    ) {
                        throw new RuntimeException(
                            'Could not save uploaded document.'
                        );
                    }
                }

                if (!mysqli_begin_transaction($conn)) {
                    throw new RuntimeException(
                        'Could not start report transaction.'
                    );
                }

                $transaction_started = true;

                /*
                 * Review list: the author's partner organisation (journalists and partner
                 * admins), otherwise NULL = the shared queue that every partner admin sees.
                 */
                // "Hide my name" (default off, so the name is shown; 11/12/2026) and "Publish my PDF".
                $stmt = $report_query(
                    "INSERT INTO reports
                        (user_id, title, category, description,
                        location, evidence, status, organisation_id, show_author_name, author_name_choice_at, pdf_public)
                    SELECT ?, ?, ?, ?, ?, ?, 'Pending',
                        (SELECT IF(u.role IN ('journalist', 'partner_admin'), u.organisation_id, NULL)
                         FROM users u WHERE u.id = ?), ?, UTC_TIMESTAMP(), ?",
                    'isssssiii',
                    array(
                        $user_id,
                        $form['title'],
                        $form['category'],
                        $form['description'],
                        $form['location'],
                        $form['evidence'],
                        $user_id,
                        $form_show_name,
                        $form_pdf_public
                    )
                );

                $report_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmt);

                if ($has_document) {
                    $stmt = $report_query(
                        "INSERT INTO report_documents
                            (report_id, original_name, stored_name, file_size)
                        VALUES (?, ?, ?, ?)",
                        'issi',
                        array(
                            $report_id,
                            $original_name,
                            $stored_name,
                            $document_size
                        )
                    );

                    mysqli_stmt_close($stmt);
                }

                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Could not commit report.');
                }

                $transaction_started = false;

                // Remove the PDF's metadata (author name, software, dates) straight away.
                $pdf_clean_result = $has_document ? report_pdf_clean($report_id) : 'none';

                /*
                 * Automatic check (AI when AI_ENABLED=1, otherwise the rules), after the report
                 * is saved. It never approves or rejects: a partner admin always decides.
                 * The author only learns that the report needs extra review, not why.
                 */
                $report_check = report_check_run(array(
                    'id' => $report_id,
                    'title' => $form['title'],
                    'description' => $form['description'],
                    'location' => $form['location'],
                    'evidence' => $form['evidence'],
                ));

                $_SESSION['report_success'] =
                    'Report #' . $report_id
                    . ' has been submitted and is pending review.'
                    . ($report_check['flagged']
                        ? ' An automatic check found details that need a closer look, so it will get extra review. A partner admin reads every report and decides.'
                        : '')
                    . ($pdf_clean_result === 'failed' ? ' ' . PDF_CLEAN_FAILED_MESSAGE : '');

                header('Location: reports.php', true, 303);
                exit();
            } catch (Throwable $exception) {
                if ($transaction_started) {
                    try {
                        mysqli_rollback($conn);
                    } catch (Throwable $rollback_exception) {
                        error_log('DiSSENT: report rollback failed.');
                    }
                }

                /*
                 * Preserve a moved file on an uncertain database failure.
                 * It remains private and can be reconciled later.
                 */
                error_log(
                    'DiSSENT report submission: '
                    . $exception->getMessage()
                );

                $errors[] =
                    'We could not confirm that your report was saved. '
                    . 'Check My reports before submitting again.';
            }
        }
    }
}

$reports = array();
$reports_load_failed = false;

try {
    $sql =
        "SELECT r.id, r.title, r.category, r.description,
                r.location, r.evidence, r.status, r.created_at,
                r.rejection_reason, r.user_id, r.show_author_name, r.pdf_public, r.withdrawn_at,
                (SELECT q.status FROM report_removal_requests q WHERE q.report_id = r.id ORDER BY q.id DESC LIMIT 1) AS removal_status,
                (SELECT q.decision_reason FROM report_removal_requests q WHERE q.report_id = r.id ORDER BY q.id DESC LIMIT 1) AS removal_reason,
                d.id AS document_id,
                d.original_name AS document_name,
                d.file_size AS document_size, d.cleaned_at AS document_cleaned_at, d.clean_failed AS document_clean_failed
        FROM reports r
        LEFT JOIN report_documents d ON d.report_id = r.id";

    if ($review_id !== null) {
        $sql .=
            " WHERE r.id = ?
            AND (r.user_id = ? OR (? = 1 AND (r.organisation_id IS NULL OR r.organisation_id = ?)))";

        $types = 'iiii';
        $values = array($review_id, $user_id, $is_admin ? 1 : 0, $reviewer_organisation_id);
    } else {
        $sql .= " WHERE r.user_id = ?";
        $types = 'i';
        $values = array($user_id);
    }

    $sql .= " ORDER BY r.created_at DESC, r.id DESC";

    $stmt = $report_query($sql, $types, $values);
    $result = mysqli_stmt_get_result($stmt);

    if (!$result) {
        throw new RuntimeException('Report results unavailable.');
    }

    while ($row = mysqli_fetch_assoc($result)) {
        $reports[] = $row;
    }

    mysqli_stmt_close($stmt);
} catch (Throwable $exception) {
    error_log('DiSSENT report listing: ' . $exception->getMessage());
    $reports_load_failed = true;
}

$status_labels = array(
    'pending' => 'Pending review',
    'approved' => 'Published',
    'rejected' => 'Rejected',
    'withdrawn' => 'Withdrawn',
    'verified' => 'Legacy verification status'
);

// Automatic check results: only used to show "Needs extra review" (never the reasons).
$report_flags = array();
try {
    $report_flags = report_checks(array_column($reports, 'id'));
} catch (Throwable $exception) {
    error_log('DiSSENT report listing: check results unavailable.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reports - DiSSENT</title>
    <meta name="description" content="Submit a report with an optional PDF and follow its editorial review status.">

    <link rel="stylesheet" href="../assets/css/base.css?v=13">
    <link rel="stylesheet" href="../assets/css/reports.css?v=9">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero" aria-labelledby="reportsHeading">
    <h1 id="reportsHeading">Reports Centre</h1>
    <p>Submit a report, attach a document and follow its review status.</p>
</section>

<div class="reports-page">

    <?php if (is_string($success) && $success !== ''): ?>
        <div class="notice notice--success" role="status">
            <?php echo e($success); ?>
        </div>
    <?php endif; ?>

    <?php if (is_string($action_error) && $action_error !== ''): ?>
        <div class="notice notice--error" role="alert"><?php echo e($action_error); ?></div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="notice notice--error" role="alert">
            <strong>Please check your submission:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?php echo e($error); ?></li>
                <?php endforeach; ?>
            </ul>
            <p>If you selected a PDF, select it again before retrying.</p>
        </div>
    <?php endif; ?>

    <?php if ($review_id === null): ?>
        <section class="reports-section" aria-labelledby="submitHeading">
            <div class="report-card">
                <h2 id="submitHeading">Submit a report</h2>
                <?php if (!$email_confirmed): ?>
                    <?php echo email_confirm_notice_html('submit reports', 'reports.php'); ?>
                <?php else: ?>
                <p>Your submission will be marked as pending review.</p>

                <form
                    method="POST"
                    action="reports.php"
                    enctype="multipart/form-data"
                    class="report-form"
                >
                    <?php echo csrf_field(); ?>

                    <div class="report-field">
                        <label for="reportTitle">Report title *</label>
                        <input
                            id="reportTitle"
                            type="text"
                            name="title"
                            maxlength="255"
                            value="<?php echo e($form['title']); ?>"
                            required
                        >
                    </div>

                    <div class="report-form-row">
                        <div class="report-field">
                            <?php echo category_select_html(
                                'category',
                                'reportCategory',
                                'Category *',
                                report_categories(),
                                $form['category'],
                                'Choose "Other" to type your own.'
                            ); ?>
                        </div>

                        <div class="report-field">
                            <label for="reportLocation">
                                Location (optional)
                            </label>
                            <input
                                id="reportLocation"
                                type="text"
                                name="location"
                                maxlength="255"
                                aria-describedby="locationHelp"
                                value="<?php echo e($form['location']); ?>"
                            >
                            <small id="locationHelp" class="report-help">
                                Use a general area if an exact location
                                could identify a confidential source.
                            </small>
                        </div>
                    </div>

                    <div class="report-field">
                        <label for="reportDescription">
                            Report description *
                        </label>
                        <textarea
                            id="reportDescription"
                            name="description"
                            rows="8"
                            required
                        ><?php echo e($form['description']); ?></textarea>
                    </div>

                    <div class="report-field">
                        <label for="reportEvidence">
                            Evidence link (optional)
                        </label>
                        <input
                            id="reportEvidence"
                            type="url"
                            name="evidence"
                            maxlength="255"
                            placeholder="https://example.org/source"
                            aria-describedby="evidenceHelp"
                            value="<?php echo e($form['evidence']); ?>"
                        >
                        <small id="evidenceHelp" class="report-help">
                            Add a supporting web link without passwords
                            or private access tokens.
                        </small>
                    </div>

                    <div class="report-field report-upload">
                        <label for="reportDocument">
                            Supporting document (optional)
                        </label>
                        <input
                            id="reportDocument"
                            type="file"
                            name="report_document"
                            accept=".pdf,application/pdf"
                            aria-describedby="documentHelp"
                        >
                        <small id="documentHelp" class="report-help">
                            One PDF, up to 5 MB. Before a decision, only you and the
                            partner admins who review your report can open it.
                        </small>
                    </div>

                    <fieldset class="report-publish-choices">
                        <legend>If your report is approved and published</legend>
                        <label class="report-check">
                            <input type="checkbox" name="hide_author_name" value="1"<?php echo $form_show_name ? '' : ' checked'; ?>>
                            <span>Hide my name (show &lsquo;DiSSENT contributor&rsquo; instead)</span>
                        </label>
                        <small class="report-help">Your name is shown by default. Journalists at risk can tick this so their name never appears on the report.</small>
                        <label class="report-check">
                            <input type="checkbox" name="pdf_public" value="1"<?php echo $form_pdf_public ? ' checked' : ''; ?>>
                            <span>Publish my PDF with the report</span>
                        </label>
                        <small class="report-help">Anyone can then read and download it. Hidden details in the file (such as the author name in its properties, the software and dates) are removed automatically when you send it. The text and pictures inside the PDF stay as they are, so check them first.</small>
                        <small class="report-help">You can change both later under &ldquo;My reports&rdquo;.</small>
                    </fieldset>

                    <?php if ($duplicate_warning !== null): ?>
                        <!-- Addition A: looks like a report sent in the last 24 hours. -->
                        <div class="notice notice--warning report-duplicate" role="alert" id="duplicateWarning" tabindex="-1">
                            <p><strong>This looks like a report you already sent:</strong>
                                #<?php echo (int) $duplicate_warning['id']; ?> &ldquo;<?php echo e($duplicate_warning['title']); ?>&rdquo;
                                (same title or almost the same text, in the last 24 hours).</p>
                            <p>Send it anyway only if it is a different report. If you attached a PDF, select it again first.</p>
                            <input type="hidden" name="duplicate_ok" value="1">
                            <div class="report-duplicate__actions">
                                <button type="submit" class="report-submit">Send anyway</button>
                                <a class="btn-secondary" href="reports.php">Cancel</a>
                            </div>
                        </div>
                    <?php else: ?>
                    <button type="submit" class="report-submit">
                        Submit for review
                    </button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="reports-section" aria-labelledby="myReportsHeading">
        <h2 id="myReportsHeading">
            <?php echo $review_id !== null ? 'Report details' : 'My reports'; ?>
        </h2>

        <p>
            <?php echo $review_id !== null
                ? 'Review the report and its supporting document.'
                : 'Reports submitted through your account.'; ?>
        </p>

        <?php if ($review_id !== null): ?>
            <p class="report-navigation">
                <a href="<?php echo $is_admin ? 'review.php' : 'reports.php'; ?>">
                    <?php echo $is_admin
                        ? 'Back to report review'
                        : 'Back to my reports'; ?>
                </a>
            </p>
        <?php endif; ?>

        <div class="reports-grid">
            <?php if ($reports_load_failed): ?>
                <div class="report-card report-empty" role="alert">
                    <p>
                        We could not load your reports.
                        Check that the document table has been created.
                    </p>
                </div>

            <?php elseif (empty($reports)): ?>
                <div class="report-card report-empty">
                    <p>
                        <?php echo $review_id !== null
                            ? 'Report not found or access is not permitted.'
                            : 'No reports yet. Submit your first report above.'; ?>
                    </p>
                </div>

            <?php else: ?>
                <?php foreach ($reports as $row): ?>
                    <?php
                    $status_key = strtolower(trim((string) $row['status']));
                    $known_status = isset($status_labels[$status_key]);
                    $status_label = $known_status
                        ? $status_labels[$status_key]
                        : 'Status unavailable';
                    $status_class = $known_status
                        ? 'report-status-' . $status_key
                        : '';
                    $status_help = report_status_explanation(ucfirst($status_key));

                    // Author wording: Pending review / Needs extra review / Published / Rejected.
                    if (in_array($status_key, array('pending', 'approved', 'rejected'), true)) {
                        list($status_label, $status_help) = report_author_status(
                            ucfirst($status_key),
                            $status_key === 'pending' && report_is_flagged($report_flags[(int) $row['id']] ?? null)
                        );
                        if ($status_label === 'Needs extra review') {
                            $status_class = 'report-status-flagged';
                        }
                    }

                    $evidence = trim((string) ($row['evidence'] ?? ''));
                    $scheme = strtolower(
                        (string) parse_url($evidence, PHP_URL_SCHEME)
                    );
                    $evidence_is_url =
                        filter_var($evidence, FILTER_VALIDATE_URL) !== false &&
                        in_array($scheme, array('http', 'https'), true);
                    ?>

                    <article class="report-card" id="report-<?php echo (int) $row['id']; ?>">
                        <div class="report-card-heading">
                            <?php
                            // One rule for report links (11/12/2026): a published report opens its article;
                            // any other report opens its own details here (never Verification).
                            $title_link = $review_id !== null ? '' : ($status_key === 'approved'
                                ? 'publications.php?id=' . (int) $row['id']
                                : 'reports.php?review=' . (int) $row['id']);
                            ?>
                            <h3><?php if ($title_link !== ''): ?><a class="report-title-link" href="<?php echo e($title_link); ?>"><?php echo e($row['title']); ?></a><?php else: ?><?php echo e($row['title']); ?><?php endif; ?></h3>
                            <span class="report-status <?php echo e($status_class); ?>" title="<?php echo e($status_help); ?>">
                                <?php echo e($status_label); ?>
                            </span>
                        </div>
                        <p class="report-status-help"><?php echo e($status_help); ?></p>

                        <p><strong>Report ID:</strong> <?php echo (int) $row['id']; ?></p>

                        <p class="report-description"><?php
                            echo e($row['description']);
                        ?></p>

                        <dl class="report-details">
                            <dt>Category</dt>
                            <dd><?php echo e($row['category']); ?></dd>

                            <dt>Location</dt>
                            <dd><?php echo e($row['location'] ?: 'Not provided'); ?></dd>

                            <dt>Supporting evidence link</dt>
                            <dd>
                                <?php if ($evidence_is_url): ?>
                                    <a
                                        href="<?php echo e($evidence); ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >Open evidence link (new tab)</a>
                                <?php elseif ($evidence !== ''): ?>
                                    <?php echo e($evidence); ?>
                                <?php else: ?>
                                    No evidence link provided.
                                <?php endif; ?>
                            </dd>

                            <dt>Supporting document</dt>
                            <dd>
                                <?php if ($row['document_id'] !== null): ?>
                                    <a
                                        class="report-document-link"
                                        href="reports.php?document=<?php echo (int) $row['document_id']; ?>"
                                    >
                                        Download PDF:
                                        <?php echo e($row['document_name']); ?>
                                    </a>
                                    <small class="report-help">
                                        <?php echo e(number_format(
                                            (int) $row['document_size'] / 1024,
                                            1
                                        )); ?> KB
                                    </small>
                                <?php else: ?>
                                    No document uploaded.
                                <?php endif; ?>
                            </dd>

                            <?php if (
                                $status_key === 'rejected' &&
                                !empty($row['rejection_reason'])
                            ): ?>
                                <dt>Reason for rejection</dt>
                                <dd class="report-description"><?php
                                    echo e($row['rejection_reason']);
                                ?></dd>
                            <?php endif; ?>

                            <dt>Submitted</dt>
                            <dd><?php echo e(admin_time($row['created_at'])); ?></dd>
                        </dl>

                        <?php if ((int) $row['user_id'] === $user_id && $status_key === 'withdrawn'): ?>
                            <p class="report-help report-withdrawn-note">Withdrawn<?php echo $row['withdrawn_at'] ? ' on ' . e(admin_time($row['withdrawn_at'])) : ''; ?> at your request. It is no longer published; its blockchain record stays.</p>
                        <?php endif; ?>

                        <?php if ((int) $row['user_id'] === $user_id && $status_key !== 'withdrawn'): ?>
                            <!-- The author's publishing choices (plan phase 1). -->
                            <form method="POST" action="reports.php" class="report-publish-choices report-publish-choices--saved">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="publish_settings">
                                <input type="hidden" name="report_id" value="<?php echo (int) $row['id']; ?>">
                                <p class="report-publish-choices__title"><?php echo $status_key === 'approved' ? 'On the published report' : 'If this report is published'; ?></p>
                                <label class="report-check">
                                    <input type="checkbox" name="hide_author_name" value="1"<?php echo (int) $row['show_author_name'] === 1 ? '' : ' checked'; ?>>
                                    <span>Hide my name (show &lsquo;DiSSENT contributor&rsquo; instead)</span>
                                </label>
                                <?php if ($row['document_id'] !== null && (int) $row['document_clean_failed'] === 1): ?>
                                    <input type="hidden" name="pdf_public" value="0">
                                    <p class="report-help report-pdf-failed" role="note"><?php echo e(PDF_CLEAN_FAILED_MESSAGE); ?></p>
                                <?php elseif ($row['document_id'] !== null): ?>
                                    <label class="report-check">
                                        <input type="checkbox" name="pdf_public" value="1"<?php echo (int) $row['pdf_public'] === 1 ? ' checked' : ''; ?>>
                                        <span>Publish my PDF with the report</span>
                                    </label>
                                    <small class="report-help"><?php echo $row['document_cleaned_at'] !== null ? 'Hidden details (author name, software, dates) were removed from this PDF.' : 'Hidden details are removed from the PDF before it is published.'; ?></small>
                                <?php else: ?>
                                    <input type="hidden" name="pdf_public" value="<?php echo (int) $row['pdf_public'] === 1 ? '1' : '0'; ?>">
                                <?php endif; ?>
                                <button type="submit" class="btn-secondary">Save</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status_key === 'approved'): ?>
                            <p class="report-navigation">
                                <a href="publications.php?id=<?php echo (int) $row['id']; ?>">Read the published report</a>
                                <a href="verification.php?report_id=<?php echo (int) $row['id']; ?>">Check the blockchain record</a>
                            </p>
                        <?php endif; ?>

                        <?php if ((int) $row['user_id'] === $user_id && in_array($status_key, array('pending', 'rejected'), true)): ?>
                            <!-- Addition A: delete a report that is waiting or was rejected. -->
                            <details class="report-manage">
                                <summary class="report-manage__toggle">Delete&hellip;</summary>
                                <p>Are you sure? This deletes the report and its document. It cannot be undone.</p>
                                <form method="POST" action="reports.php">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="delete_report">
                                    <input type="hidden" name="report_id" value="<?php echo (int) $row['id']; ?>">
                                    <button type="submit" class="report-manage__danger">Yes, delete this report</button>
                                </form>
                            </details>
                        <?php elseif ((int) $row['user_id'] === $user_id && $status_key === 'approved'): ?>
                            <?php if ($row['removal_status'] === 'pending'): ?>
                                <p class="report-help">Removal requested. A reviewer will decide and you will get an email.</p>
                            <?php else: ?>
                                <?php if ($row['removal_status'] === 'kept'): ?>
                                    <p class="report-help">Your last removal request was declined<?php echo $row['removal_reason'] ? ': ' . e($row['removal_reason']) : '.'; ?></p>
                                <?php endif; ?>
                                <!-- Addition A: published reports cannot be deleted; ask for their removal. -->
                                <details class="report-manage">
                                    <summary class="report-manage__toggle">Request removal&hellip;</summary>
                                    <form method="POST" action="reports.php">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="request_removal">
                                        <input type="hidden" name="report_id" value="<?php echo (int) $row['id']; ?>">
                                        <label for="removalReason<?php echo (int) $row['id']; ?>">Why should it be removed?</label>
                                        <textarea id="removalReason<?php echo (int) $row['id']; ?>" name="removal_reason" rows="2" maxlength="500" required placeholder="For example: Duplicate"></textarea>
                                        <small class="report-help">A reviewer decides. If it is withdrawn, it disappears from Publications and search; its blockchain record stays.</small>
                                        <button type="submit" class="btn-secondary">Send removal request</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>