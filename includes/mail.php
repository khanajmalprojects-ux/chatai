<?php
declare(strict_types=1);

/**
 * Minimal dependency-free SMTP client for sending access-code (and support)
 * email through the Hostinger mailboxes. No Composer, no sockets extension —
 * just PHP stream wrappers.
 *
 * Configure via .env:
 *   CHATAIOPS_SMTP_HOST=smtp.hostinger.com
 *   CHATAIOPS_SMTP_PORT=465            (465 = implicit TLS, 587 = STARTTLS)
 *   CHATAIOPS_SMTP_USER=codes@chataiopensource.com
 *   CHATAIOPS_SMTP_PASS=...
 *   CHATAIOPS_SMTP_FROM=codes@chataiopensource.com
 *   CHATAIOPS_SMTP_FROM_NAME=chataiopensource
 */

require_once __DIR__ . '/env.php';

if (!function_exists('mail_smtp_config')) {
    /**
     * @return array{host:string,port:int,user:string,pass:string,from:string,from_name:string}
     */
    function mail_smtp_config(): array
    {
        $host = (string) env('CHATAIOPS_SMTP_HOST', 'smtp.hostinger.com');
        $port = (int) env('CHATAIOPS_SMTP_PORT', '465');
        $user = (string) env('CHATAIOPS_SMTP_USER');
        $pass = (string) env('CHATAIOPS_SMTP_PASS');
        $from = (string) env('CHATAIOPS_SMTP_FROM', $user !== '' ? $user : 'no-reply@' . gethostname());
        $fromName = (string) env('CHATAIOPS_SMTP_FROM_NAME', 'chataiopensource');
        return [
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'pass' => $pass,
            'from' => $from,
            'from_name' => $fromName,
        ];
    }
}

if (!function_exists('mail_smtp_command')) {
    /**
     * Write a command and read a (possibly multiline) reply. Returns the final
     * (3-digit code, message) tuple after multiline continuation.
     *
     * @return array{0:int,1:string}
     */
    function mail_smtp_command($fp, string $cmd): array
    {
        if ($cmd !== '') {
            fwrite($fp, $cmd . "\r\n");
        }
        $code = 0;
        $msg = '';
        do {
            $line = fgets($fp, 515);
            if ($line === false) {
                return [0, 'connection closed'];
            }
            $code = (int) substr($line, 0, 3);
            $msg .= substr($line, 4);
        } while (isset($line[3]) && $line[3] === '-');
        return [$code, trim($msg)];
    }
}

if (!function_exists('mail_smtp_auth')) {
    /**
     * Authenticate using AUTH LOGIN. Returns true on success.
     */
    function mail_smtp_auth($fp, string $user, string $pass): bool
    {
        [$code, $msg] = mail_smtp_command($fp, 'AUTH LOGIN');
        if ($code !== 334) {
            return false;
        }
        [$code] = mail_smtp_command($fp, base64_encode($user));
        if ($code !== 334) {
            return false;
        }
        [$code] = mail_smtp_command($fp, base64_encode($pass));
        return $code === 235;
    }
}

if (!function_exists('mail_send')) {
    /**
     * Send a UTF-8 HTML email via SMTP. Returns true on success.
     */
    function mail_send(string $to, string $subject, string $html): bool
    {
        $cfg = mail_smtp_config();
        if ($cfg['user'] === '' || $cfg['pass'] === '') {
            return false;
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $transport = ($cfg['port'] === 465) ? 'tls' : 'tcp';
        $remote = sprintf('%s://%s:%d', $transport, $cfg['host'], $cfg['port']);
        $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
        if ($fp === false) {
            return false;
        }
        stream_set_timeout($fp, 15);

        [$code] = mail_smtp_command($fp, '');
        if ($code !== 220) {
            fclose($fp);
            return false;
        }

        [$code] = mail_smtp_command($fp, 'EHLO ' . (gethostname() ?: 'localhost'));
        if ($code !== 250) {
            fclose($fp);
            return false;
        }

        // STARTTLS if connecting on 587.
        if ($cfg['port'] !== 465) {
            [$code] = mail_smtp_command($fp, 'STARTTLS');
            if ($code === 220) {
                $ok = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($ok === false) {
                    fclose($fp);
                    return false;
                }
                mail_smtp_command($fp, 'EHLO ' . (gethostname() ?: 'localhost'));
            }
        }

        if (!mail_smtp_auth($fp, $cfg['user'], $cfg['pass'])) {
            fclose($fp);
            return false;
        }

        [$code] = mail_smtp_command($fp, 'MAIL FROM:<' . $cfg['from'] . '>');
        if ($code !== 250) {
            fclose($fp);
            return false;
        }
        [$code] = mail_smtp_command($fp, 'RCPT TO:<' . $to . '>');
        if ($code !== 250 && $code !== 251) {
            fclose($fp);
            return false;
        }

        [$code] = mail_smtp_command($fp, 'DATA');
        if ($code !== 354) {
            fclose($fp);
            return false;
        }

        $fromName = mb_encode_mimeheader($cfg['from_name'], 'UTF-8', 'B', "\n");
        $subjectMime = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\n");
        $body =
            'From: ' . $fromName . ' <' . $cfg['from'] . ">\r\n" .
            'To: <' . $to . ">\r\n" .
            'Subject: ' . $subjectMime . "\r\n" .
            'MIME-Version: 1.0' . "\r\n" .
            'Content-Type: text/html; charset=UTF-8' . "\r\n" .
            'Content-Transfer-Encoding: quoted-printable' . "\r\n" .
            "\r\n" .
            quoted_printable_encode($html);
        // Escape bare dots per RFC 5321.
        $body = preg_replace('/^\./m', '..', $body) . "\r\n.";

        fwrite($fp, $body . "\r\n");
        [$code] = mail_smtp_command($fp, '');
        mail_smtp_command($fp, 'QUIT');
        fclose($fp);

        return $code === 250;
    }
}
