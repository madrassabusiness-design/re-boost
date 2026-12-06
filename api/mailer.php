<?php
// =============================================================
//  RE-BOOST — envoi d'emails par SMTP (Gmail) avec pièces jointes
//  Réglages dans config.php > 'mail' (adresse Gmail + mot de passe
//  d'application Google, jamais le mot de passe normal du compte).
// =============================================================

declare(strict_types=1);

function mail_config(): ?array
{
    $m = cfg()['mail'] ?? null;
    if (!is_array($m) || empty($m['username']) || empty($m['password'])
        || str_contains((string) $m['password'], 'MOT_DE_PASSE')) {
        return null; // envoi d'emails non configuré
    }
    return $m + ['smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465];
}

function mime_header(string $text): string
{
    return preg_match('/[^\x20-\x7E]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
}

// Construit le message MIME complet (en-têtes + texte + HTML + pièces jointes)
function build_mime_message(string $from, string $fromName, string $to, string $toName, string $subject,
                            string $html, string $text, array $attachments, string $replyTo = ''): string
{
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    $mixed = 'mix_' . bin2hex(random_bytes(8));
    $alt = 'alt_' . bin2hex(random_bytes(8));
    $headers = [
        'Date: ' . date('r'),
        'From: ' . mime_header($fromName) . " <$from>",
        'To: ' . ($toName !== '' ? mime_header($toName) . ' ' : '') . "<$to>",
        'Subject: ' . mime_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
        'MIME-Version: 1.0',
        "Content-Type: multipart/mixed; boundary=\"$mixed\"",
    ];
    if ($replyTo !== '') $headers[] = "Reply-To: <$replyTo>";

    $body = "--$mixed
Content-Type: multipart/alternative; boundary=\"$alt\"

"
        . "--$alt
Content-Type: text/plain; charset=UTF-8
Content-Transfer-Encoding: base64

"
        . chunk_split(base64_encode($text))
        . "--$alt
Content-Type: text/html; charset=UTF-8
Content-Transfer-Encoding: base64

"
        . chunk_split(base64_encode($html))
        . "--$alt--
";
    foreach ($attachments as $a) {
        $name = mime_header($a['name']);
        $body .= "--$mixed
Content-Type: {$a['type']}; name=\"$name\"
"
            . "Content-Disposition: attachment; filename=\"$name\"
Content-Transfer-Encoding: base64

"
            . chunk_split(base64_encode($a['data']));
    }
    $body .= "--$mixed--
";
    return implode("
", $headers) . "

" . $body;
}

/**
 * Envoie un email. $attachments : [['name' => 'x.pdf', 'type' => 'application/pdf', 'data' => '...'], …]
 * Lève une exception en cas d'échec.
 */
function send_mail(string $to, string $toName, string $subject, string $html, string $text, array $attachments = []): void
{
    $m = mail_config();
    if ($m === null) throw new RuntimeException("Envoi d'emails non configuré (config.php > mail).");

    $from = (string) ($m['from_email'] ?? '') ?: (string) $m['username'];
    $bcc = (string) ($m['bcc'] ?? '');
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    $message = build_mime_message($from, (string) ($m['from_name'] ?? 'Madrassa Business Technology'), $to, $toName,
        $subject, $html, $text, $attachments, (string) ($m['reply_to'] ?? ''));

    // --- Dialogue SMTP (SSL direct, port 465) -----------------
    $port = (int) $m['smtp_port'];
    $scheme = $port === 465 ? 'ssl' : 'tcp';
    $socket = @stream_socket_client("$scheme://{$m['smtp_host']}:$port", $errno, $errstr, 20);
    if (!$socket) throw new RuntimeException("Connexion SMTP impossible : $errstr ($errno)");
    stream_set_timeout($socket, 30);

    $read = function () use ($socket): string {
        $response = '';
        while (($line = fgets($socket, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $response;
    };
    $cmd = function (?string $command, array $expect) use ($socket, $read): string {
        if ($command !== null) fwrite($socket, $command . "\r\n");
        $response = $read();
        if (!in_array((int) substr($response, 0, 3), $expect, true)) {
            $shown = $command === null ? 'connexion' : (str_starts_with($command, 'AUTH') ? 'AUTH' : strtok($command, ' '));
            throw new RuntimeException("SMTP ($shown) : " . trim($response));
        }
        return $response;
    };

    try {
        $cmd(null, [220]);
        $cmd("EHLO $domain", [250]);
        if ($scheme === 'tcp') { // port 587 : passage en chiffré
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP : chiffrement TLS impossible');
            }
            $cmd("EHLO $domain", [250]);
        }
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode((string) $m['username']), [334]);
        $cmd(base64_encode(str_replace(' ', '', (string) $m['password'])), [235]);
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
        if ($bcc !== '') $cmd("RCPT TO:<$bcc>", [250, 251]);
        $cmd('DATA', [354]);
        // Une ligne commençant par « . » doit être doublée
        $cmd(preg_replace('/^\./m', '..', $message) . "\r\n.", [250]);
        try { $cmd('QUIT', [221]); } catch (Throwable $ignored) {} // message déjà accepté
    } finally {
        fclose($socket);
    }
}
