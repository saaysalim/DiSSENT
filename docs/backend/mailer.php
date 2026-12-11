<?php
/*
 * DiSSENT email sending (PHPMailer over SMTP).
 *
 * Settings come from the environment (docker-compose.yml reads them from .env):
 *   SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS, SMTP_FROM, SMTP_SECURE
 * With the default .env (empty values) every email goes to the local Mailpit
 * inbox at http://127.0.0.1:8025 and nothing leaves this computer.
 *
 * Sending never shows technical details to visitors: failures are logged
 * (docker logs dissent-web) and the page carries on.
 *
 * Needs backend/content.php (e(), app_page_url()) to be loaded first.
 */

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

// PHPMailer is installed by docker/web/Dockerfile into /var/www/vendor (outside the web root).
$dissent_mailer_autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';

if (is_file($dissent_mailer_autoload)) {
    require_once $dissent_mailer_autoload;
}


function mail_settings()
{
    $from = trim((string) getenv('SMTP_FROM'));
    $from_name = 'DiSSENT';
    $from_address = 'no-reply@dissent.local';

    // Accept "Name <address>" or just "address".
    if (preg_match('/^\s*(.*?)\s*<([^<>\s]+)>\s*$/', $from, $parts)) {
        $from_name = $parts[1] !== '' ? trim($parts[1], " \"'") : $from_name;
        $from_address = $parts[2];
    } elseif ($from !== '') {
        $from_address = $from;
    }

    return array(
        'host' => trim((string) getenv('SMTP_HOST')) ?: 'mailpit',
        'port' => (int) (getenv('SMTP_PORT') ?: 1025),
        'user' => (string) getenv('SMTP_USER'),
        'pass' => (string) getenv('SMTP_PASS'),
        'secure' => strtolower(trim((string) getenv('SMTP_SECURE'))),
        'from_address' => $from_address,
        'from_name' => $from_name,
    );
}


// Sends one email. Returns true when the SMTP server accepted it.
// $purpose is a short label for the log ("welcome", "password reset").
function send_app_email($to, $subject, $html, $text, $purpose)
{
    if (!class_exists(PHPMailer::class)) {
        error_log('DiSSENT: ' . $purpose . ' email not sent: PHPMailer is not installed (rebuild the web container).');
        return false;
    }

    if (!is_string($to) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        error_log('DiSSENT: ' . $purpose . ' email not sent: invalid recipient address.');
        return false;
    }

    $settings = mail_settings();
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = $settings['host'];
        $mail->Port = $settings['port'];
        $mail->Timeout = 10;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;

        if ($settings['user'] !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $settings['user'];
            $mail->Password = $settings['pass'];
        }

        if ($settings['secure'] === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($settings['secure'] === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            // No encryption (the local Mailpit inbox).
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }

        $mail->setFrom($settings['from_address'], $settings['from_name']);
        $mail->addAddress($to);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = $text;

        $mail->send();
        return true;
    } catch (MailerException $error) {
        // Never log passwords or the email body; ErrorInfo describes the SMTP problem.
        error_log('DiSSENT: ' . $purpose . ' email could not be sent: ' . $mail->ErrorInfo);
        return false;
    } catch (Throwable $error) {
        error_log('DiSSENT: ' . $purpose . ' email could not be sent: ' . get_class($error));
        return false;
    }
}


// Builds the HTML and plain-text versions of a DiSSENT email.
// $paragraphs are plain text (escaped here); the button links to $button_url.
function email_layout($heading, $paragraphs, $button_label, $button_url, $small_print)
{
    $navy = '#10244d';
    $button = '#354f91';
    $muted = '#4c5d75';

    $body = '';

    foreach ($paragraphs as $paragraph) {
        $body .= '<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#1e293b;">'
            . e($paragraph) . '</p>';
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . e($heading) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f7fc;font-family:Arial,Helvetica,sans-serif;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f7fc;padding:24px 12px;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #d9e1ee;border-radius:12px;overflow:hidden;">'
        . '<tr><td style="background:' . $navy . ';padding:20px 28px;color:#ffffff;font-size:24px;font-weight:bold;letter-spacing:0.5px;">DiSSENT</td></tr>'
        . '<tr><td style="padding:28px;">'
        . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:' . $navy . ';">' . e($heading) . '</h1>'
        . $body
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 20px;"><tr>'
        . '<td style="border-radius:8px;background:' . $button . ';">'
        . '<a href="' . e($button_url) . '" style="display:inline-block;padding:14px 26px;color:#ffffff;font-size:16px;font-weight:bold;text-decoration:none;border-radius:8px;">'
        . e($button_label) . '</a></td></tr></table>'
        . '<p style="margin:0 0 8px;font-size:13px;line-height:1.6;color:' . $muted . ';">If the button does not work, copy this link into your browser:<br>'
        . '<a href="' . e($button_url) . '" style="color:' . $button . ';word-break:break-all;">' . e($button_url) . '</a></p>'
        . '<p style="margin:16px 0 0;font-size:13px;line-height:1.6;color:' . $muted . ';">' . e($small_print) . '</p>'
        . '</td></tr>'
        . '<tr><td style="background:#f4f7fc;padding:16px 28px;font-size:12px;color:' . $muted . ';">'
        . 'DiSSENT — cross-border journalism platform. This is an automatic message; please do not reply.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';

    $text = "DiSSENT\n\n" . $heading . "\n\n"
        . implode("\n\n", $paragraphs) . "\n\n"
        . $button_label . ":\n" . $button_url . "\n\n"
        . $small_print . "\n\n"
        . "-- \nDiSSENT — cross-border journalism platform. This is an automatic message; please do not reply.\n";

    return array('html' => $html, 'text' => $text);
}


// "Welcome to DiSSENT" after a successful registration.
function send_welcome_email($email, $fullname)
{
    $name = trim((string) $fullname) !== '' ? trim((string) $fullname) : 'there';

    $content = email_layout(
        'Welcome to DiSSENT',
        array(
            'Hello ' . $name . ',',
            'Your registration was successful. Your DiSSENT account is ready, and you can now log in to submit reports, send secure messages and follow editorial review.',
        ),
        'Log in to DiSSENT',
        app_page_url('login.php'),
        'If you did not create this account, you can ignore this email.'
    );

    return send_app_email($email, 'Welcome to DiSSENT', $content['html'], $content['text'], 'welcome');
}


// "Reset your DiSSENT password" with a link that is valid for 60 minutes.
function send_password_reset_email($email, $reset_link)
{
    $content = email_layout(
        'Reset your DiSSENT password',
        array(
            'We received a request to reset the password for your DiSSENT account, and sent this email straight away.',
            'Press the button below to choose a new password. You do not need to wait: the link works now and for the next 60 minutes, and can be used once.',
        ),
        'Choose a new password',
        $reset_link,
        'If you did not ask to reset your password, you can ignore this email. Your password will not change.'
    );

    return send_app_email($email, 'Reset your DiSSENT password', $content['html'], $content['text'], 'password reset');
}


// "Your DiSSENT password was changed" (reset, Profile and Settings).
function send_password_changed_email($email)
{
    $time = (new DateTime('now', new DateTimeZone('Europe/Dublin')))->format('j F Y, H:i');

    $content = email_layout(
        'Your DiSSENT password was changed',
        array(
            'The password for your DiSSENT account was changed on ' . $time . ' (Irish time).',
            "If this was you, you do not need to do anything. If this wasn't you, reset your password now.",
        ),
        'Reset my password',
        app_page_url('forgot_password.php'),
        'You receive this email every time your password changes, to help keep your account safe.'
    );

    return send_app_email($email, 'Your DiSSENT password was changed', $content['html'], $content['text'], 'password changed');
}


// Sent to the owner when someone uses their email on the Register page
// (the page itself never says the email is taken). At most one per hour.
function send_register_attempt_email($email)
{
    $content = email_layout(
        'Someone tried to register with your email',
        array(
            'Someone tried to create a DiSSENT account with this email address. You already have an account, so no new account was made.',
            "If this was you, you can log in as normal. If you forgot your password, you can reset it. If this wasn't you, you do not need to do anything.",
        ),
        'Reset my password',
        app_page_url('forgot_password.php'),
        'We send this email so that nobody can find out from the website which email addresses use DiSSENT.'
    );

    return send_app_email($email, 'Someone tried to register with your DiSSENT email', $content['html'], $content['text'], 'register attempt');
}


// "Your DiSSENT account has been deleted" (Settings). Uses the address from before the deletion.
function send_account_deleted_email($email)
{
    $content = email_layout(
        'Your DiSSENT account has been deleted',
        array(
            'Your DiSSENT account has been deleted, as requested in Settings. You can no longer log in with it.',
            'Reports that were already approved stay published, and people you messaged keep their conversations. Your name is replaced with "Deleted user" in both places.',
        ),
        'Contact the DiSSENT team',
        app_page_url('contact_us.php'),
        "If you did not delete your account, please contact the DiSSENT team."
    );

    return send_app_email($email, 'Your DiSSENT account has been deleted', $content['html'], $content['text'], 'account deleted');
}


// Automatic reply to the Contact form. Anyone can type someone else's address, so it
// repeats nothing the visitor typed.
function send_contact_reply_email($email)
{
    $content = email_layout(
        'We received your message',
        array(
            'Hello,',
            'Thank you for contacting DiSSENT. We received your message and the team will read it.',
        ),
        'Visit DiSSENT',
        app_page_url('home.php'),
        'If you did not write to us, you can ignore this email.'
    );

    return send_app_email($email, 'We received your message', $content['html'], $content['text'], 'contact reply');
}


// Tells ADMIN_EMAIL that a Contact message arrived (not its full text).
function send_contact_admin_email($name, $email, $subject)
{
    $to = trim((string) getenv('ADMIN_EMAIL'));

    if ($to === '') {
        if (mail_settings()['host'] !== 'mailpit') {
            error_log('DiSSENT: contact notification not sent: ADMIN_EMAIL is empty.');
            return false;
        }
        $to = 'admin@dissent.local';
    }

    $content = email_layout(
        'New contact message',
        array(
            'Someone used the Contact form on DiSSENT.',
            'From: ' . $name . ' (' . $email . ')',
            'Subject: ' . (trim((string) $subject) !== '' ? $subject : '(No subject)'),
        ),
        'Read it on the Admin page',
        app_page_url('admin.php') . '#contactMessages',
        'The full message is only shown on the Admin page.'
    );

    return send_app_email($to, 'New contact message on DiSSENT', $content['html'], $content['text'], 'contact notification');
}


// "You are invited to join <organisation> on DiSSENT" (partner review workflow, step 4).
// The link works once and for 7 days (backend/invites.php).
function send_invite_email($email, $organisation_name, $inviter_name, $invite_link)
{
    $organisation_name = trim((string) $organisation_name) !== '' ? trim((string) $organisation_name) : 'a partner organisation';
    $inviter = trim((string) $inviter_name) !== '' ? trim((string) $inviter_name) : 'A partner administrator';

    $content = email_layout(
        'Join ' . $organisation_name . ' on DiSSENT',
        array(
            $inviter . ' from ' . $organisation_name . ' invited you to join ' . $organisation_name . ' on DiSSENT as a journalist.',
            'Your reports will then be reviewed by ' . $organisation_name . '\'s partner administrators before they are published.',
            'Press the button below to accept. If you do not have a DiSSENT account yet, you can create one with this email address. The link works once and for the next 7 days.',
        ),
        'Accept the invite',
        $invite_link,
        'If you were not expecting this invite, you can ignore this email. Nothing changes until you accept it.'
    );

    return send_app_email($email, 'Invite to join ' . $organisation_name . ' on DiSSENT', $content['html'], $content['text'], 'invite');
}


// "Your report was published / not published" (partner review workflow, step 5).
// Only the title, the decision and (when rejected) the reviewer's reason; never the report text.
// $report_id: the button opens that report (its article when published, its details otherwise).
function send_report_status_email($email, $report_title, $published, $reason, $report_id = 0)
{
    $report_id = (int) $report_id;
    $title = trim((string) $report_title) !== '' ? trim((string) $report_title) : 'your report';

    if ($published) {
        $content = email_layout(
            'Your report was published',
            array(
                'Good news: your report "' . $title . '" was reviewed by a partner admin and is now published on DiSSENT (Publications and the Media Centre).',
                'Its fingerprint is recorded on the blockchain right after publication (if the service is offline, a little later).',
            ),
            'Read your published report',
            app_page_url($report_id > 0 ? 'publications.php?id=' . $report_id : 'publications.php'),
            'You get these emails because "Report updates" is on in your Settings.'
        );
        $subject = 'Your report was published on DiSSENT';
    } else {
        $content = email_layout(
            'Your report was not published',
            array(
                'Your report "' . $title . '" was reviewed by a partner admin and was not published.',
                'Reason: ' . (trim((string) $reason) !== '' ? trim((string) $reason) : '(no reason given)'),
                'You can see the reason with the report under "My reports".',
            ),
            'Open your report',
            app_page_url($report_id > 0 ? 'reports.php?review=' . $report_id : 'reports.php'),
            'You get these emails because "Report updates" is on in your Settings.'
        );
        $subject = 'Your report was not published on DiSSENT';
    }

    return send_app_email($email, $subject, $content['html'], $content['text'], 'report status');
}


// "Confirm your email address" (phase 7). After registering ($welcome) or "Resend link".
// The link works once and for 24 hours (backend/email_confirm.php).
function send_email_confirmation_email($email, $fullname, $confirm_link, $welcome = false)
{
    $name = trim((string) $fullname) !== '' ? trim((string) $fullname) : 'there';
    $paragraphs = array('Hello ' . $name . ',');
    if ($welcome) {
        $paragraphs[] = 'Welcome to DiSSENT. Your account is ready and you can log in now.';
    }
    $paragraphs[] = 'Please confirm your email address by pressing the button below. After that you can submit reports and send message requests. The link works once and for the next 24 hours.';

    $content = email_layout(
        $welcome ? 'Welcome to DiSSENT: please confirm your email' : 'Confirm your email address',
        $paragraphs,
        'Confirm my email address',
        $confirm_link,
        'If you did not create a DiSSENT account, you can ignore this email. Nothing happens unless the button is pressed.'
    );

    return send_app_email($email, 'Confirm your email address for DiSSENT', $content['html'], $content['text'], 'email confirmation');
}


// "Your verification request" (phase 7): approved or declined, with the reason when declined.
function send_verification_outcome_email($email, $approved, $reason)
{
    $reason = trim((string) $reason);

    if ($approved) {
        $paragraphs = array(
            'Good news: the DiSSENT team checked your request and you are now a verified independent journalist.',
            'Your profile and your name in Messaging show the badge "Verified independent journalist", and your published reports show "Independent". Your reports are still read by a partner admin before they are published.',
        );
        if ($reason !== '') {
            $paragraphs[] = 'Note from the reviewer: ' . $reason;
        }
        $heading = 'You are now a verified independent journalist';
    } else {
        $paragraphs = array(
            'The DiSSENT team checked your request to be verified as an independent journalist and could not approve it this time.',
            'Reason: ' . ($reason !== '' ? $reason : '(no reason given)'),
            'You keep your member account and can still submit reports. You can apply again with more examples of your published work.',
        );
        $heading = 'Your verification request was not approved';
    }
    $paragraphs[] = 'The details you sent with the request are deleted 30 days after this decision.';

    $content = email_layout(
        $heading,
        $paragraphs,
        'Open DiSSENT',
        app_page_url('apply_verification.php'),
        'You get this email because you applied for verification on DiSSENT.'
    );

    return send_app_email($email, $heading, $content['html'], $content['text'], 'verification outcome');
}


// "Your report was withdrawn" / "Your report stays published" (addition A): the answer to a
// removal request. Only the title and the reviewer's reason; never the report text.
function send_report_removal_email($email, $report_title, $withdrawn, $reason)
{
    $title = trim((string) $report_title) !== '' ? trim((string) $report_title) : 'your report';
    $reason = trim((string) $reason);

    if ($withdrawn) {
        $heading = 'Your report was withdrawn';
        $paragraphs = array(
            'As you asked, your report "' . $title . '" was withdrawn. It no longer appears in Publications, the Media Centre or search, and its page now says that it was withdrawn.',
            'Its fingerprint stays on the blockchain, because blockchain records cannot be deleted; the Verification page shows the report as withdrawn.',
        );
        if ($reason !== '') {
            $paragraphs[] = 'Note from the reviewer: ' . $reason;
        }
    } else {
        $heading = 'Your report stays published';
        $paragraphs = array(
            'A reviewer looked at your request to remove your report "' . $title . '" and decided to keep it published.',
            'Reason: ' . ($reason !== '' ? $reason : '(no reason given)'),
            'If you have questions, please use the Contact page.',
        );
    }

    $content = email_layout($heading, $paragraphs, 'Open My reports', app_page_url('reports.php'), 'You get this email because you asked for one of your reports to be removed.');
    return send_app_email($email, $heading, $content['html'], $content['text'], 'report removal');
}

