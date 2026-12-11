<?php
/*
 * Old address of one published report (plan phase 1). Since 11/12/2026 reports are read on
 * publications.php, so old links keep working: publication.php?id=3 -> publications.php?id=3.
 * Withdrawn, pending and missing reports get their messages there.
 */
$id = $_GET['id'] ?? null;
$target = is_string($id) && $id !== '' ? 'publications.php?id=' . rawurlencode($id) : 'publications.php';
header('Location: ' . $target, true, 301);
exit;
