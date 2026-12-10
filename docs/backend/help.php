<?php
/*
 * Help page and help assistant (plan phase 2, 10/12/2026; migration 2026-12-10_help.sql).
 *
 * The questions and answers come from faq_items() in backend/content.php (one source for the
 * Help page, the assistant and, later, the translations). Each answer gets a stable id from
 * its section and question, used for the links "help.php#<id>".
 *
 * The assistant ("How can I help you?"):
 *  1. When AI_ENABLED=1 it asks dissent-ai (POST /help). That service searches a SEPARATE
 *     Chroma collection ("help") built only from these answers, exported to
 *     backend/help/help_answers.json. It never searches reports, messages or user data.
 *  2. If the AI is off, unreachable, slow or out of date, a keyword search over the same
 *     answers is used, so the box always works.
 *  3. The 1-3 best answers are shown with links; with no good match: "Sorry, I couldn't find
 *     an answer. Please use the contact form".
 * The question text is never stored or logged. Only daily counts are kept (help_stats:
 * questions, answered by the AI, answered by keywords, unanswered). At most HELP_PER_MINUTE
 * questions a minute per visitor (IP address, auth_attempts kind 'help_question').
 */

const HELP_PER_MINUTE = 20;
const HELP_QUESTION_MAX = 500;
const HELP_AI_TIMEOUT = 3;          // seconds
const HELP_AI_MIN_SCORE = 0.33;     // cosine similarity of the best answer (tested: real questions
                                    // 0.37-0.74, unrelated questions 0.05-0.23)
const HELP_AI_SPREAD = 0.08;        // further answers must be this close to the best one

function help_slug($text, $max = 60)
{
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $text), '-'));
    return rtrim(substr($slug, 0, $max), '-');
}

// The Help sections: faq_items() with a stable id for every answer.
function help_sections()
{
    $sections = faq_items();
    foreach ($sections as &$section) {
        foreach ($section['items'] as &$item) {
            if (empty($item['id'])) {
                $item['id'] = $section['id'] . '-' . help_slug($item['q'], 50);
            }
        }
        unset($item);
    }
    unset($section);
    return $sections;
}

// id => item (with 'section' and 'section_title').
function help_index()
{
    $out = array();
    foreach (help_sections() as $section) {
        foreach ($section['items'] as $item) {
            $item['section'] = $section['id'];
            $item['section_title'] = $section['title'];
            $out[$item['id']] = $item;
        }
    }
    return $out;
}

// Plain text of an answer: question, answer and steps.
function help_item_text(array $item)
{
    return trim($item['q'] . "\n" . $item['a'] . (empty($item['steps']) ? '' : "\n" . implode("\n", $item['steps'])));
}

// A short version of the answer for the assistant (about $words words).
function help_item_excerpt(array $item, $words = 40)
{
    $parts = preg_split('/\s+/u', trim($item['a']), -1, PREG_SPLIT_NO_EMPTY);
    return count($parts) <= $words ? trim($item['a']) : implode(' ', array_slice($parts, 0, $words)) . ' …';
}

/*
 * Writes backend/help/help_answers.json for dissent-ai when the answers changed.
 * Returns the SHA-256 of the file content (sent with every question, so the AI service can
 * tell whether its copy is up to date), or '' when it could not be written.
 */
function help_export_sync()
{
    $items = array();
    foreach (help_index() as $id => $item) {
        $items[] = array('id' => $id, 'section' => $item['section'], 'text' => help_item_text($item));
    }
    $json = json_encode(array('items' => $items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    $hash = hash('sha256', $json);
    $dir = __DIR__ . '/help';
    $file = $dir . '/help_answers.json';

    if (is_file($file) && hash_file('sha256', $file) === $hash) {
        return $hash;
    }
    $tmp = $dir . '/.help_answers-' . bin2hex(random_bytes(4)) . '.json';
    if (!is_dir($dir) || @file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        error_log('DiSSENT: help answers could not be exported for the AI service.');
        return '';
    }
    return $hash;
}

// True when this visitor asked HELP_PER_MINUTE questions in the last minute. Records this one.
function help_rate_limited()
{
    global $conn;

    try {
        $kind = 'help_question';
        $ip = auth_client_ip();
        $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM auth_attempts WHERE kind = ? AND ip = ? AND created_at >= NOW() - INTERVAL 1 MINUTE');
        mysqli_stmt_bind_param($stmt, 'ss', $kind, $ip);
        mysqli_stmt_execute($stmt);
        $count = (int) mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
        mysqli_stmt_close($stmt);
        if ($count >= HELP_PER_MINUTE) {
            return true;
        }
        // No question text: the "email" part is a fixed word, only the IP is kept (one day).
        auth_record_attempt($kind, 'help');
        return false;
    } catch (Throwable $error) {
        error_log('DiSSENT: help limit check failed: ' . get_class($error));
        return false;
    }
}

// Daily counts only (never the question). $result: 'ai', 'keywords' or 'none'.
function help_count($result)
{
    global $conn;

    $column = array('ai' => 'answered_ai', 'keywords' => 'answered_keywords', 'none' => 'unanswered')[$result] ?? 'unanswered';
    try {
        mysqli_query($conn, "INSERT INTO help_stats (day, asked, $column) VALUES (UTC_DATE(), 1, 1)
                             ON DUPLICATE KEY UPDATE asked = asked + 1, $column = $column + 1");
    } catch (Throwable $error) {
        error_log('DiSSENT: help counts not saved.');
    }
}

// Words of a question or answer, lower case, without very common words; simple endings removed.
function help_words($text)
{
    static $stop = array(
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'your', 'all', 'can', 'her', 'was', 'one', 'our', 'out', 'has', 'have',
        'how', 'what', 'when', 'where', 'who', 'why', 'which', 'with', 'this', 'that', 'there', 'their', 'they', 'them', 'from',
        'does', 'did', 'doing', 'into', 'about', 'will', 'would', 'should', 'could', 'may', 'might', 'its', 'it', 'is', 'do', 'to',
        'of', 'in', 'on', 'or', 'an', 'a', 'my', 'me', 'i', 'be', 'if', 'at', 'as', 'by', 'so', 'than', 'then', 'also', 'any',
        'get', 'got', 'want', 'need', 'please', 'help', 'dissent', 'thing', 'some', 'only', 'more', 'other', 'very',
    );
    preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower((string) $text, 'UTF-8'), $m);
    $out = array();
    foreach ($m[0] as $word) {
        if (mb_strlen($word, 'UTF-8') < 3 || in_array($word, $stop, true)) {
            continue;
        }
        $word = preg_replace('/(ing|ed|es|s)$/u', '', $word);
        if (mb_strlen($word, 'UTF-8') >= 3) {
            $out[$word] = true;
        }
    }
    return array_keys($out);
}

/*
 * Keyword search over the Help answers. Returns up to 3 ids, best first. A word found in the
 * question of an answer counts more than one found only in its text.
 */
function help_keyword_search($question)
{
    $words = help_words($question);
    if (!$words) {
        return array();
    }
    $scores = array();
    foreach (help_index() as $id => $item) {
        $q_words = array_flip(help_words($item['q']));
        $all_words = array_flip(help_words(help_item_text($item)));
        $score = 0.0;
        $matched = 0;
        foreach ($words as $word) {
            if (isset($q_words[$word])) {
                $score += 3;
                $matched++;
            } elseif (isset($all_words[$word])) {
                $score += 1;
                $matched++;
            }
        }
        // At least half of the question's words, and at least one strong match.
        if ($matched > 0 && $matched * 2 >= count($words) && $score >= 3) {
            $scores[$id] = $score / count($words);
        }
    }
    arsort($scores);
    $best = reset($scores);
    $out = array();
    foreach ($scores as $id => $score) {
        if (count($out) < 3 && $score >= $best * 0.6) {
            $out[] = $id;
        }
    }
    return $out;
}

/*
 * Asks dissent-ai. Returns an array of ids (possibly empty = no good match), or null when the
 * AI is off, unreachable, slow, out of date or answered badly (then keywords are used).
 */
function help_ai_search($question)
{
    if (getenv('AI_ENABLED') !== '1' || !function_exists('curl_init')) {
        return null;
    }
    $hash = help_export_sync();
    if ($hash === '') {
        return null;
    }
    $url = rtrim((string) (getenv('AI_SERVICE_URL') ?: 'http://ai:8000'), '/') . '/help';
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('question' => $question, 'content_hash' => $hash)),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => HELP_AI_TIMEOUT,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ));
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($data) || ($data['status'] ?? '') !== 'ok' || !is_array($data['results'] ?? null)) {
        return null;
    }
    $index = help_index();
    $out = array();
    $best = null;
    foreach ($data['results'] as $row) {
        $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
        $score = is_array($row) ? (float) ($row['score'] ?? 0) : 0;
        if (!isset($index[$id]) || $score < HELP_AI_MIN_SCORE) {
            continue;
        }
        $best = $best ?? $score;
        if ($score >= $best - HELP_AI_SPREAD && count($out) < 3) {
            $out[] = $id;
        }
    }
    return $out;
}

/*
 * The "How can I help you?" box. $variant: 'page' (top of help.php) or 'panel' ("Need help?").
 * $question / $result: a question asked without JavaScript (POST to help.php) and its answer.
 * POST, not GET, so the question never appears in an address or in the web server's log.
 * Texts for the script are in data attributes (translatable later).
 */
function help_box_html($variant, $question = '', $result = null)
{
    $id = 'helpQuestion' . ucfirst($variant);
    $log = '';
    if ($question !== '' && is_array($result)) {
        $log .= '<li class="help-bubble help-bubble--question"><p>' . e($question) . '</p></li><li class="help-bubble help-bubble--answer">';
        if ($result['status'] === 'ok') {
            $log .= '<p>These answers may help:</p><ul class="help-answers">';
            foreach ($result['items'] as $item) {
                $log .= '<li><a class="help-answers__link" href="help.php#' . e($item['id']) . '">' . e($item['q']) . '</a>'
                    . '<p class="help-answers__excerpt">' . e($item['excerpt']) . '</p></li>';
            }
            $log .= '</ul>';
        } elseif ($result['status'] === 'limited') {
            $log .= '<p>You asked many questions in the last minute. Please wait a minute and try again.</p>';
        } elseif ($result['status'] === 'invalid') {
            $log .= '<p>Please type a question of up to 500 characters.</p>';
        } else {
            $log .= '<p>Sorry, I couldn&rsquo;t find an answer. Please use the contact form.</p><a class="help-answers__contact" href="contact_us.php">Open the contact form</a>';
        }
        $log .= '</li>';
    }

    return '<div class="help-box help-box--' . e($variant) . '" data-help-box'
        . ' data-ask-url="help_ask.php" data-help-page="help.php" data-contact-page="contact_us.php"'
        . ' data-msg-searching="Looking for answers…"'
        . ' data-msg-found="These answers may help:"'
        . ' data-msg-none="Sorry, I couldn&rsquo;t find an answer. Please use the contact form."'
        . ' data-msg-contact="Open the contact form"'
        . ' data-msg-limited="You asked many questions in the last minute. Please wait a minute and try again."'
        . ' data-msg-invalid="Please type a question of up to 500 characters.">'
        . '<ol class="help-log" data-help-log aria-live="polite"' . ($log === '' ? ' hidden' : '') . '>' . $log . '</ol>'
        . '<form class="help-form" method="POST" action="help.php#helpAssistant" data-help-form role="search" aria-label="Ask the help assistant">'
        . '<label for="' . e($id) . '">Your question</label>'
        . '<div class="help-form__row">'
        . '<input id="' . e($id) . '" type="text" name="q" maxlength="' . HELP_QUESTION_MAX . '" autocomplete="off" required'
        . ' placeholder="e.g. hide my name">'
        . '<button type="submit" class="btn-primary">Ask</button>'
        . '</div></form>'
        . '<p class="help-box__note">Answers come only from the Help page. Your question is not saved.</p>'
        . '</div>';
}

/*
 * Answers a question. Returns array(
 *   'status'  => 'ok' | 'none' (no good match) | 'limited' (too many) | 'invalid',
 *   'items'   => list of array(id, q, excerpt, section_title),
 *   'source'  => 'ai' | 'keywords' | '')
 */
function help_answer($question)
{
    $question = is_string($question) ? trim(preg_replace('/\s+/u', ' ', $question)) : '';
    if ($question === '' || preg_match('//u', $question) !== 1 || mb_strlen($question, 'UTF-8') > HELP_QUESTION_MAX) {
        return array('status' => 'invalid', 'items' => array(), 'source' => '');
    }
    if (help_rate_limited()) {
        return array('status' => 'limited', 'items' => array(), 'source' => '');
    }

    $ids = help_ai_search($question);
    $source = 'ai';
    if ($ids === null) {
        $ids = help_keyword_search($question);
        $source = 'keywords';
    }
    help_count($ids ? $source : 'none');

    $index = help_index();
    $items = array();
    foreach ($ids as $id) {
        $items[] = array('id' => $id, 'q' => $index[$id]['q'], 'excerpt' => help_item_excerpt($index[$id]), 'section_title' => $index[$id]['section_title']);
    }
    return array('status' => $items ? 'ok' : 'none', 'items' => $items, 'source' => $items ? $source : '');
}
