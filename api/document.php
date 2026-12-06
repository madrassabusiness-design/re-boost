<?php
// GET api/document.php?order=ID&doc=facture
// Téléchargement de la facture d'une commande PAYÉE.
// Le numéro de commande (20 caractères aléatoires) n'est connu que de l'acheteur.
require __DIR__ . '/boot.php';
require_method('GET');
rate_limit('document', 40, 600);

require_once __DIR__ . '/order-mail.php';

$orderId = (string) ($_GET['order'] ?? '');
$docType = (string) ($_GET['doc'] ?? '');
if (!is_valid_order_id($orderId) || !$docType === 'facture') fail('Document invalide.');

try {
    $order = fs_get('orders/' . $orderId);
} catch (Throwable $e) {
    log_error($e);
    fail('Service momentanément indisponible. Réessayez plus tard.', 503);
}
if ($order === null || ($order['status'] ?? '') !== 'paid') fail('Document introuvable.', 404);

$data = invoice_pdf($order);
$filename = invoice_filename($order);

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($data));
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
echo $data;
