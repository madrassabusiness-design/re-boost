<?php
// =============================================================
//  RE-BOOST — email envoyé au client quand son paiement est validé,
//  avec sa facture PDF en pièce jointe.
// =============================================================

declare(strict_types=1);

require_once __DIR__ . '/invoice.php';
require_once __DIR__ . '/mailer.php';

function order_email_content(array $order): array
{
    $s = seller();
    $name = trim((string) $order['customerName']);
    $first = $name !== '' ? explode(' ', $name)[0] : '';
    $amount = fmt_amount($order['amount'], (string) $order['currency']);
    $plan = (string) ($order['planName'] ?? 'Formation RE-BOOST');
    $key = (string) ($order['licenseKey'] ?? '');
    $site = site_url();
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

    $subject = 'Votre facture — Formation RE-BOOST';

    $text = "Bonjour $first,\n\n"
        . "Merci pour votre paiement ! Votre inscription à la formation est confirmée.\n\n"
        . "Formation : $plan\nMontant payé : $amount\nFacture n° " . invoice_number($order) . "\n"
        . ($key !== '' ? "Clé de licence : $key\n" : '')
        . "\nVotre facture (PDF) est jointe à cet email.\n\n"
        . "Votre espace RE-BOOST : $site\n"
        . "Connectez-vous avec l'adresse $order[customerEmail] : vos modules de formation (français et lingala) sont dans la rubrique « Formations », et votre facture y reste téléchargeable.\n\n"
        . "Besoin d'aide ? Écrivez-nous à " . ($s['email'] ?? '') . ' ou sur WhatsApp au ' . ($s['phone'] ?? '') . ".\n\n"
        . ($s['trainer'] ?? '') . "\n" . $s['name'] . "\n";

    $row = fn($label, $value) => '<tr><td style="padding:6px 0;color:#606a7d;font-size:14px">' . $h($label)
        . '</td><td style="padding:6px 0;color:#1c212d;font-size:14px;font-weight:bold;text-align:right">' . $h($value) . '</td></tr>';

    $html = '<!DOCTYPE html><html lang="fr"><body style="margin:0;padding:0;background:#f2f5fa;font-family:Arial,Helvetica,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f5fa;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #d6dde8">'
        . '<tr><td style="background:#0b3a8f;padding:22px 28px">'
        . '<div style="color:#ffffff;font-size:18px;font-weight:bold;letter-spacing:.5px">' . $h(mb_strtoupper($s['name'])) . '</div>'
        . '<div style="color:#ffb27a;font-size:13px;margin-top:4px">' . $h($s['tagline'] ?? '') . '</div></td></tr>'
        . '<tr><td style="padding:28px">'
        . '<p style="margin:0 0 14px;font-size:16px;color:#1c212d">Bonjour ' . $h($first) . ',</p>'
        . '<p style="margin:0 0 20px;font-size:15px;line-height:1.55;color:#1c212d"><strong>Merci pour votre paiement !</strong> Votre inscription à la formation est confirmée.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e3e8f0;border-bottom:1px solid #e3e8f0;margin-bottom:20px">'
        . $row('Formation', $plan) . $row('Montant payé', $amount) . $row('Facture n°', invoice_number($order))
        . ($key !== '' ? $row('Clé de licence', $key) : '')
        . '</table>'
        . '<p style="margin:0 0 22px;font-size:15px;color:#1c212d">Votre <strong>facture</strong> (PDF) est jointe à cet email.</p>'
        . '<p style="margin:0 0 24px;text-align:center"><a href="' . $h($site) . '" style="display:inline-block;background:#e86212;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;padding:13px 26px;border-radius:8px">Accéder à mon espace RE-BOOST</a></p>'
        . '<p style="margin:0;font-size:13px;line-height:1.55;color:#606a7d">Connectez-vous avec l\'adresse <strong>' . $h($order['customerEmail']) . '</strong> : vos modules de formation (français et lingala) sont dans la rubrique « Formations », et votre facture y reste téléchargeable. '
        . 'Besoin d\'aide ? ' . $h($s['email'] ?? '') . ' ou WhatsApp ' . $h($s['phone'] ?? '') . '.</p>'
        . '</td></tr>'
        . '<tr><td style="background:#f6f8fb;padding:16px 28px;font-size:12px;color:#606a7d;border-top:1px solid #e3e8f0">'
        . $h($s['name']) . (!empty($s['trainer']) ? ' — ' . $h($s['trainer']) : '') . '</td></tr>'
        . '</table></td></tr></table></body></html>';

    return [$subject, $html, $text];
}

/**
 * Envoie la facture au client, puis note le résultat dans la commande
 * (emailStatus : sent | failed | disabled). Ne lève jamais d'exception.
 */
function send_order_documents(array $order): void
{
    $orderId = (string) $order['orderId'];
    try {
        if (mail_config() === null) {
            fs_update('orders/' . $orderId, ['emailStatus' => 'disabled']);
            return;
        }
        [$subject, $html, $text] = order_email_content($order);
        $attachments = [['name' => invoice_filename($order), 'type' => 'application/pdf', 'data' => invoice_pdf($order)]];
        send_mail((string) $order['customerEmail'], (string) $order['customerName'], $subject, $html, $text, $attachments);
        fs_update('orders/' . $orderId, ['emailStatus' => 'sent', 'emailSentAt' => new FsTimestamp(time()), 'emailError' => null]);
    } catch (Throwable $e) {
        log_error($e);
        try {
            fs_update('orders/' . $orderId, ['emailStatus' => 'failed', 'emailError' => mb_substr($e->getMessage(), 0, 300)]);
        } catch (Throwable $ignored) {}
    }
}
