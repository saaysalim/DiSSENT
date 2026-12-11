<?php
/*
 * Public publications (plan phase 1, 10/12/2026; migration 2026-12-10_publications.sql).
 *
 * Only APPROVED reports are ever returned. Every public place that shows an author
 * (Publications, Media Centre, Verification) uses publication_byline_sql(): the author's
 * name unless they ticked "Hide my name" (reports.show_author_name = 0, since 11/12/2026), otherwise
 * "DiSSENT contributor". Searching by name only finds reports whose author shows their name.
 * The PDF is public only when the author agreed (reports.pdf_public); it is served by
 * publication_file.php, never by a direct file path, and only after its metadata was removed
 * (backend/pdf_clean.php).
 */

const PUBLICATION_ANONYMOUS_BYLINE = 'DiSSENT contributor';
const PUBLICATIONS_PER_PAGE = 10;

// SQL for the byline of a report (aliases: r = reports, u = users).
function publication_byline_sql()
{
    return "IF(r.show_author_name = 1 AND u.id IS NOT NULL, u.fullname, '" . PUBLICATION_ANONYMOUS_BYLINE . "')";
}

// SQL for the organisation shown on a published report (o = organisations of the report).
function publication_org_sql()
{
    return "CASE WHEN o.id IS NOT NULL THEN o.name WHEN u.role = 'independent_journalist' THEN 'Independent' ELSE NULL END";
}

function publications_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Publications could not be loaded.');
    }
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// Organisation filter choices with at least one published report: key => label.
function publication_org_filters()
{
    $out = array();
    foreach (publications_query(
        "SELECT o.slug, o.name FROM organisations o
         WHERE EXISTS (SELECT 1 FROM reports r WHERE r.organisation_id = o.id AND r.status = 'Approved')
         ORDER BY o.name"
    ) as $row) {
        $out[$row['slug']] = $row['name'];
    }
    $independent = publications_query(
        "SELECT 1 FROM reports r JOIN users u ON u.id = r.user_id
         WHERE r.status = 'Approved' AND r.organisation_id IS NULL AND u.role = 'independent_journalist' LIMIT 1"
    );
    if ($independent) {
        $out['independent'] = 'Independent';
    }
    return $out;
}

/*
 * One page of published reports, newest first.
 * $org: '' (all), an organisation slug, or 'independent'. Returns array(rows, total).
 */
function publications_list($search, $org, $page)
{
    $where = array("r.status = 'Approved'");
    $types = '';
    $values = array();

    $search = is_string($search) ? trim($search) : '';
    if ($search !== '') {
        // The author's name is only searched when it is shown publicly.
        $where[] = "(r.title LIKE ? OR r.description LIKE ? OR r.category LIKE ? OR o.name LIKE ?
                     OR (r.show_author_name = 1 AND u.fullname LIKE ?))";
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $types .= 'sssss';
        array_push($values, $like, $like, $like, $like, $like);
    }
    if ($org === 'independent') {
        $where[] = "r.organisation_id IS NULL AND u.role = 'independent_journalist'";
    } elseif ($org !== '') {
        $where[] = 'o.slug = ?';
        $types .= 's';
        $values[] = $org;
    }

    $from = 'FROM reports r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN organisations o ON o.id = r.organisation_id
             WHERE ' . implode(' AND ', $where);
    $total = (int) publications_query('SELECT COUNT(*) AS n ' . $from, $types, $values)[0]['n'];

    $page = max(1, (int) $page);
    $offset = ($page - 1) * PUBLICATIONS_PER_PAGE;
    $rows = publications_query(
        'SELECT r.id, r.title, r.category, r.description, COALESCE(r.approved_at, r.created_at) AS approved_at, '
        . publication_byline_sql() . ' AS byline, ' . publication_org_sql() . ' AS organisation '
        . $from . ' ORDER BY COALESCE(r.approved_at, r.created_at) DESC, r.id DESC LIMIT ' . (int) $offset . ', ' . PUBLICATIONS_PER_PAGE,
        $types,
        $values
    );

    return array($rows, $total);
}

/*
 * One published report with its PDF (only when the author agreed to publish it) and its
 * latest blockchain record. Null when the report does not exist or is not approved.
 */
function publication_get($id)
{
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $rows = publications_query(
        'SELECT r.id, r.title, r.category, r.description, r.location, r.evidence, r.pdf_public,
                COALESCE(r.approved_at, r.created_at) AS approved_at, '
        . publication_byline_sql() . ' AS byline, ' . publication_org_sql() . " AS organisation,
                d.stored_name, d.file_size, d.cleaned_at,
                (SELECT vc.block_hash FROM verification_chain vc WHERE vc.report_id = r.id ORDER BY vc.created_at DESC, vc.id DESC LIMIT 1) AS block_hash
         FROM reports r
         LEFT JOIN users u ON u.id = r.user_id
         LEFT JOIN organisations o ON o.id = r.organisation_id
         LEFT JOIN report_documents d ON d.report_id = r.id
         WHERE r.id = ? AND r.status = 'Approved'
         LIMIT 1",
        'i',
        array($id)
    );
    if (!$rows) {
        return null;
    }
    $row = $rows[0];
    // The PDF is only public when the author agreed, its metadata was removed (pdf_clean.php)
    // and the stored name is a real upload.
    $row['has_pdf'] = (int) $row['pdf_public'] === 1 && $row['cleaned_at'] !== null && preg_match('/\A[a-f0-9]{48}\.pdf\z/', (string) $row['stored_name']) === 1;
    return $row;
}

// True when the report was published and later withdrawn (addition A).
function publication_is_withdrawn($id)
{
    $id = (int) $id;
    return $id > 0 && (bool) publications_query("SELECT 1 FROM reports WHERE id = ? AND status = 'Withdrawn'", 'i', array($id));
}

// About $words words of plain text, with "…" when it was shortened.
function publication_summary($text, $words = 40)
{
    $parts = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || count($parts) <= $words) {
        return trim((string) $text);
    }
    return implode(' ', array_slice($parts, 0, $words)) . ' …';
}

// Full path of a published PDF, or null.
function publication_pdf_path(array $publication)
{
    if (empty($publication['has_pdf'])) {
        return null;
    }
    $path = dirname(__DIR__, 2) . '/private/report-documents/' . $publication['stored_name'];
    return is_file($path) ? $path : null;
}
