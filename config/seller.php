<?php
// config/seller.php — identité de l'émetteur des factures.
// Ces informations sont COPIÉES sur chaque facture au moment de l'émission : les modifier ici
// n'affecte jamais les factures déjà émises.
return [
    'name'        => 'OUAKED Massinissa',
    'trade_name'  => 'FenneTech',
    'status'      => 'Auto-entrepreneur',
    'activity'    => 'Concepteur développeur informatique',
    'address'     => "Village Igher L'maiz, commune d'Ath Aissa Mimoun, wilaya de Tizi Ouzou",
    'city'        => 'Tizi Ouzou',
    'phone'       => '0559 32 25 18',
    'email'       => 'contact@fennetech.com',
    'ae_number'   => '100502130079726339',   // N° d'immatriculation (carte d'auto-entrepreneur)
    'nif'         => '10515010079718301580',
    'nis'         => '',                      // laisser vide si vous n'en avez pas : la ligne n'est pas affichée
    'ai'          => '',                      // article d'imposition (idem)
    'vat_mention' => 'TVA non applicable',
    'stamp_image' => '',                      // déprécié : le cachet+signature est une image composite unique (config/stamp-signature.png) servie par receipt.php derrière le lien signé HMAC
];
