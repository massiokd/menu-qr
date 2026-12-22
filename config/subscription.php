<?php
// config/subscription.php — calcul UNIQUE des périodes d'abonnement (carte, justificatif, prolongation manuelle).
// Règles :
//  - une période commence le jour même (ou le lendemain de la fin de l'abonnement en cours : les achats s'additionnent) ;
//  - elle se termine la veille du même jour N mois plus tard, à 23:59:59 (ex : du 15/12 au 14/01) ;
//  - jamais de débordement de fin de mois (31 janvier + 1 mois = 28 février, pas le 3 mars).

// ---------------------------------------------------------------
// Grille tarifaire : prix catalogue de base 1200 / 3000 / 10000 DA (à vie 14900),
// remise « 10 premiers clients » (is_early_adopter) : 25 % mensuel, 20 % 3 mois, 16 % annuel.
// Prix payés après remise : 900 / 2400 / 8400 DA. Le catalogue est lu dans app_settings
// (price_monthly, price_3_months, price_yearly, price_lifetime), ces valeurs ne sont que des replis.
// ---------------------------------------------------------------
if (!function_exists('sub_catalogue_prices')) {
    function sub_catalogue_prices($pdo = null) {
        $prices = ['monthly' => 1200.0, '3_months' => 3000.0, 'yearly' => 10000.0, 'lifetime' => 14900.0];
        if ($pdo !== null) {
            $keys = ['monthly' => 'price_monthly', '3_months' => 'price_3_months', 'yearly' => 'price_yearly', 'lifetime' => 'price_lifetime'];
            $stmt = $pdo->query("SELECT key, value FROM app_settings WHERE key IN ('price_monthly', 'price_3_months', 'price_yearly', 'price_lifetime')");
            while ($row = $stmt->fetch()) {
                foreach ($keys as $plan => $key) {
                    if ($row['key'] === $key && (float)$row['value'] > 0) $prices[$plan] = (float)$row['value'];
                }
            }
        }
        return $prices;
    }
}
if (!function_exists('sub_plan_pricing')) {
    // Renvoie [catalogue, discount_rate, discount, payable] pour un plan et un statut « premiers clients ».
    function sub_plan_pricing($catalogue, $plan, $isEarlyAdopter) {
        $rates = ['monthly' => 0.25, '3_months' => 0.20, 'yearly' => 0.16, 'lifetime' => 0.0];
        $rate = !empty($isEarlyAdopter) ? ($rates[$plan] ?? 0.0) : 0.0;
        $cat = round((float)$catalogue, 2);
        $discount = round($cat * $rate, 2);
        return [
            'catalogue'     => $cat,
            'discount_rate' => $rate,
            'discount'      => $discount,
            'payable'       => round($cat - $discount, 2),
        ];
    }
}

if (!function_exists('sub_plan_months')) {
    function sub_plan_months($plan) {
        $map = ['monthly' => 1, '3_months' => 3, 'yearly' => 12];
        return $map[$plan] ?? null; // null : essai ou à vie (pas de durée)
    }
}

if (!function_exists('sub_add_months')) {
    function sub_add_months(DateTime $date, $months) {
        $d = clone $date;
        $day = (int)$d->format('j');
        $d->modify('first day of this month');
        $d->modify('+' . (int)$months . ' months');
        $last = (int)$d->format('t');
        $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, $last));
        return $d;
    }
}

if (!function_exists('sub_period')) {
    // $current_expiry : date d'expiration actuelle (heure d'Algérie) ou vide. Renvoie ['start' => ..., 'end' => ...] ou null.
    function sub_period($current_expiry, $plan) {
        $months = sub_plan_months($plan);
        if ($months === null) return null;

        $start = new DateTime('today'); // 00:00, heure d'Algérie
        if (!empty($current_expiry)) {
            $prevEnd = new DateTime($current_expiry);
            if ($prevEnd->getTimestamp() > time()) { // abonnement encore actif : on enchaîne le lendemain de sa fin
                $next = clone $prevEnd;
                $next->setTime(0, 0, 0);
                $next->modify('+1 day');
                if ($next > $start) $start = $next;
            }
        }
        $end = sub_add_months($start, $months);
        $end->modify('-1 day');
        $end->setTime(23, 59, 59);

        return ['start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')];
    }
}
