<?php
// =============================================================
//  RE-BOOST — facture PDF d'une commande payée
// =============================================================

declare(strict_types=1);

require_once __DIR__ . '/pdf.php';

const INVOICE_TZ = 'Africa/Kinshasa';

function seller(): array
{
    return cfg()['seller'] ?? ['name' => 'Madrassa Business Technology'];
}

function order_time(mixed $ts): int
{
    return $ts instanceof FsTimestamp ? $ts->unix : time();
}

function fmt_date(int $unix, bool $withTime = false): string
{
    $d = (new DateTimeImmutable('@' . $unix))->setTimezone(new DateTimeZone(INVOICE_TZ));
    return $d->format($withTime ? 'd/m/Y à H:i' : 'd/m/Y');
}

function fmt_amount(string|float|int $amount, string $currency): string
{
    $value = (float) $amount;
    $decimals = fmod($value, 1.0) == 0.0 ? 0 : 2;
    $text = number_format($value, $decimals, ',', ' ');
    return $currency === 'CDF' ? "$text FC" : "$text $currency";
}

// Numéro de facture stable : MBT-AAAAMMJJ-XXXXXX (date du paiement + début du n° de commande)
function invoice_number(array $order): string
{
    $paid = (new DateTimeImmutable('@' . order_time($order['paidAt'] ?? null)))->setTimezone(new DateTimeZone(INVOICE_TZ));
    return 'MBT-' . $paid->format('Ymd') . '-' . strtoupper(substr((string) $order['orderId'], 0, 6));
}

function invoice_filename(array $order): string
{
    return 'Facture-' . invoice_number($order) . '.pdf';
}

function invoice_pdf(array $order): string
{
    $s = seller();
    $blue = [11, 58, 143];
    $orange = [232, 98, 18];
    $dark = [28, 33, 45];
    $muted = [96, 106, 125];
    $border = [214, 221, 232];
    $soft = [244, 247, 251];
    $L = 48;                          // marge gauche
    $R = SimplePdf::WIDTH - 48;       // bord droit
    $currency = (string) $order['currency'];
    $amount = fmt_amount($order['amount'], $currency);

    $pdf = new SimplePdf();

    // --- En-tête ---------------------------------------------
    $pdf->jpeg(__DIR__ . '/documents/logo-facture.jpg', $L, 40, 54, 54);
    $pdf->setFont(16, true);
    $pdf->text($L + 66, 62, mb_strtoupper($s['name']), $blue);
    $pdf->setFont(9.5, true);
    $pdf->text($L + 66, 78, $s['tagline'] ?? '', $orange);

    $pdf->setFont(20, true);
    $pdf->text($R, 60, 'FACTURE', $blue, 'R');
    $pdf->setFont(9.5);
    $pdf->text($R, 76, 'N° ' . invoice_number($order), $dark, 'R');
    $pdf->text($R, 89, 'Date : ' . fmt_date(order_time($order['paidAt'] ?? null)), $muted, 'R');

    $pdf->rect($L, 108, $R - $L, 2.5, $blue);

    // --- Vendeur / client -------------------------------------
    $col = ($R - $L) / 2;
    $y = 138;
    $pdf->setFont(8, true);
    $pdf->text($L, $y, 'ÉMISE PAR', $orange);
    $pdf->text($L + $col + 10, $y, 'FACTURÉE À', $orange);

    $sellerLines = [[true, $s['name']]];
    if (!empty($s['trainer'])) $sellerLines[] = [false, $s['trainer']];
    if (!empty($s['email']))   $sellerLines[] = [false, $s['email']];
    if (!empty($s['phone']))   $sellerLines[] = [false, 'Tél. / WhatsApp : ' . $s['phone']];
    if (!empty($s['country'])) $sellerLines[] = [false, $s['country']];
    foreach (($s['legal_ids'] ?? []) as $label => $value) {
        if ((string) $value !== '') $sellerLines[] = [false, "$label : $value"];
    }

    $clientLines = [[true, (string) $order['customerName']], [false, (string) $order['customerEmail']]];
    if (!empty($order['customerPhone'])) $clientLines[] = [false, 'Tél. : ' . $order['customerPhone']];

    $blockEnd = [];
    foreach ([[$L, $sellerLines], [$L + $col + 10, $clientLines]] as [$x, $lines]) {
        $ly = $y + 17;
        foreach ($lines as [$bold, $text]) {
            $pdf->setFont($bold ? 11 : 9.5, $bold);
            foreach ($pdf->wrap($text, $col - 16) as $part) {
                $pdf->text($x, $ly, $part, $bold ? $dark : $muted);
                $ly += $bold ? 15 : 13;
            }
        }
        $blockEnd[] = $ly;
    }
    $y = max($blockEnd) + 18;

    // --- Tableau ----------------------------------------------
    $cQty = $R - 190;
    $cUnit = $R - 105;
    $pdf->rect($L, $y, $R - $L, 26, $blue);
    $pdf->setFont(8.5, true);
    $white = [255, 255, 255];
    $pdf->text($L + 12, $y + 17, 'DÉSIGNATION', $white);
    $pdf->text($cQty, $y + 17, 'QTÉ', $white, 'C');
    $pdf->text($cUnit, $y + 17, 'PRIX UNITAIRE', $white, 'R');
    $pdf->text($R - 12, $y + 17, 'MONTANT', $white, 'R');
    $y += 26;

    $pdf->setFont(10.5, true);
    $titleLines = $pdf->wrap((string) ($order['planName'] ?? 'Formation RE-BOOST'), $cQty - $L - 24);
    $rowH = 22 + count($titleLines) * 14 + 14;
    $pdf->rect($L, $y, $R - $L, $rowH, [255, 255, 255], $border);
    $ty = $y + 20;
    foreach ($titleLines as $part) {
        $pdf->text($L + 12, $ty, $part, $dark);
        $ty += 14;
    }
    $pdf->setFont(8.5);
    $pdf->text($L + 12, $ty, 'Formation bilingue (français & lingala) • Plateforme RE-BOOST', $muted);
    $pdf->setFont(10);
    $pdf->text($cQty, $y + 20, '1', $dark, 'C');
    $pdf->text($cUnit, $y + 20, $amount, $dark, 'R');
    $pdf->setFont(10, true);
    $pdf->text($R - 12, $y + 20, $amount, $dark, 'R');
    $y += $rowH + 14;

    // --- Total ------------------------------------------------
    $tx = $R - 220;
    $pdf->setFont(9.5);
    $pdf->text($tx + 12, $y + 12, 'Sous-total', $muted);
    $pdf->text($R - 12, $y + 12, $amount, $dark, 'R');
    $y += 22;
    $pdf->rect($tx, $y, 220, 30, $soft, $border);
    $pdf->setFont(11, true);
    $pdf->text($tx + 12, $y + 19.5, 'TOTAL PAYÉ', $blue);
    $pdf->setFont(13, true);
    $pdf->text($R - 12, $y + 20, $amount, $blue, 'R');
    $y += 54;

    // --- Paiement ---------------------------------------------
    $details = [
        ['Statut', 'Payée'],
        ['Mode de paiement', 'Mobile Money (via SasPay)'],
        ['Date du paiement', fmt_date(order_time($order['paidAt'] ?? null), true)],
    ];
    if (!empty($order['transactionId'])) $details[] = ['Référence de transaction', (string) $order['transactionId']];
    $details[] = ['N° de commande', (string) $order['orderId']];
    if (!empty($order['licenseKey'])) $details[] = ['Clé de licence', (string) $order['licenseKey']];

    $boxH = 34 + count($details) * 16;
    $pdf->rect($L, $y, $R - $L, $boxH, [255, 247, 238]);
    $pdf->rect($L, $y, 4, $boxH, $orange);
    $pdf->setFont(10.5, true);
    $pdf->text($L + 18, $y + 21, 'Paiement reçu — merci pour votre confiance !', $dark);
    $dy = $y + 40;
    foreach ($details as [$label, $value]) {
        $pdf->setFont(9);
        $pdf->text($L + 18, $dy, $label, $muted);
        $pdf->setFont(9, true);
        $pdf->text($L + 170, $dy, $value, $dark);
        $dy += 16;
    }
    $y += $boxH + 26;

    // --- Note -------------------------------------------------
    $pdf->setFont(9);
    $note = 'Vos modules de formation (français et lingala) sont accessibles dans votre espace RE-BOOST'
        . (!empty($s['website']) ? ' (' . $s['website'] . ')' : '')
        . ', rubrique « Formations ». Cette facture y reste téléchargeable à tout moment.';
    foreach ($pdf->wrap($note, $R - $L) as $part) {
        $pdf->text($L, $y, $part, $muted);
        $y += 13;
    }

    // --- Pied de page -----------------------------------------
    $fy = SimplePdf::HEIGHT - 52;
    $pdf->line($L, $fy, $R, $fy, $border);
    $pdf->setFont(8.5);
    $pdf->text($L, $fy + 16, $s['name'] . (!empty($s['trainer']) ? ' — ' . $s['trainer'] : ''), $muted);
    $contact = implode(' • ', array_filter([$s['email'] ?? '', $s['phone'] ?? '']));
    $pdf->text($R, $fy + 16, $contact, $muted, 'R');

    return $pdf->output();
}
