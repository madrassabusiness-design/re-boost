<?php
// =============================================================
//  RE-BOOST — réglages publics du paiement (sans secret)
//  Le prix se modifie dans l'application admin (rubrique « Prix ») :
//  celui indiqué ici n'est que le prix par défaut, utilisé tant qu'aucun
//  prix n'a été enregistré dans l'admin.
//  Ce fichier est sur GitHub : une modification ici (devise…)
//  est mise en ligne automatiquement après un push.
//  Les secrets (clés SasPay, Firebase) sont dans config.php.
// =============================================================

return [
    // Devise et offre vendue. months = 0 : accès à vie (pas d'expiration)
    'currency' => 'CDF',
    'plans' => [
        'lifetime' => ['name' => 'Formation boostage réseaux sociaux — accès à vie', 'months' => 0, 'price' => '25000.00'],
    ],
];
