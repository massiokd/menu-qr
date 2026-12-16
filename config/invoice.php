<?php
// config/invoice.php — émission et lecture des factures.
// - numérotation continue sans trou (FAC-AAAA-0001), repart à 1 chaque année ;
// - toutes les données sont FIGÉES dans la table `invoices` à l'émission (jamais modifiables ensuite) ;
// - une facture n'est émise qu'une seule fois par paiement.

// ---------------------------------------------------------------
// Montant en toutes lettres (français)
// ---------------------------------------------------------------
if (!function_exists('fr_words_below100')) {
    function fr_words_below100($n) {
        $units = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
        $tens = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];
        if ($n < 20) return $units[$n];
        if ($n < 70) {
            $t = intdiv($n, 10);
            $u = $n % 10;
            if ($u === 0) return $tens[$t];
            if ($u === 1) return $tens[$t] . ' et un';
            return $tens[$t] . '-' . $units[$u];
        }
        if ($n < 80) {
            $u = $n - 60;
            if ($u === 11) return 'soixante et onze';
            return 'soixante-' . $units[$u];
        }
        $u = $n - 80;
        if ($u === 0) return 'quatre-vingts';
        return 'quatre-vingt-' . $units[$u];
    }
}
if (!function_exists('fr_words_below1000')) {
    function fr_words_below1000($n, $terminal) {
        $units = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf'];
        $h = intdiv($n, 100);
        $r = $n % 100;
        $parts = [];
        if ($h > 0) {
            $s = ($h === 1) ? 'cent' : ($units[$h] . ' cent');
            if ($r === 0 && $terminal && $h > 1) $s .= 's';
            $parts[] = $s;
        }
        if ($r > 0) {
            $parts[] = ($r === 80 && !$terminal) ? 'quatre-vingt' : fr_words_below100($r);
        }
        return implode(' ', $parts);
    }
}
if (!function_exists('fr_words')) {
    function fr_words($n) {
        $n = (int)$n;
        if ($n === 0) return 'zéro';
        $m = intdiv($n, 1000000);
        $th = intdiv($n, 1000) % 1000;
        $rest = $n % 1000;
        $p = [];
        if ($m > 0) $p[] = ($m === 1) ? 'un million' : (fr_words_below1000($m, true) . ' millions');
        if ($th > 0) $p[] = ($th === 1) ? 'mille' : (fr_words_below1000($th, false) . ' mille');
        if ($rest > 0) $p[] = fr_words_below1000($rest, true);
        return implode(' ', $p);
    }
}
if (!function_exists('fr_amount_in_words')) {
    // 900 -> "Neuf cents dinars algériens"
    function fr_amount_in_words($amount) {
        $amount = round((float)$amount, 2);
        $int = (int)floor($amount);
        $cents = (int)round(($amount - $int) * 100);
        $text = fr_words($int) . ' dinar' . ($int > 1 ? 's' : '') . ' algérien' . ($int > 1 ? 's' : '');
        if ($cents > 0) {
            $text .= ' et ' . fr_words($cents) . ' centime' . ($cents > 1 ? 's' : '');
        }
        return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
    }
}

// ---------------------------------------------------------------
// Libellés
// ---------------------------------------------------------------
if (!function_exists('invoice_plan_label')) {
    function invoice_plan_label($plan) {
        $labels = ['monthly' => 'Mensuelle (1 mois)', '3_months' => 'Trimestrielle (3 mois)', 'yearly' => 'Annuelle (12 mois)'];
        return $labels[$plan] ?? (string)$plan;
    }
}
if (!function_exists('invoice_payment_label')) {
    function invoice_payment_label($method) {
        if ($method === 'chargily') return 'Carte CIB / Edahabia (paiement en ligne Chargily Pay)';
        return 'Virement CCP / BaridiMob';
    }
}

// ---------------------------------------------------------------
// Émission d'une facture (à appeler DANS la transaction qui valide le paiement)
// Renvoie le numéro de la facture. Idempotent : si elle existe déjà, renvoie son numéro.
// ---------------------------------------------------------------
if (!function_exists('invoice_issue')) {
    function invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $period_end, $montant, $method = '') {
        $stmt = $pdo->prepare("SELECT number FROM invoices WHERE payment_id = ? AND doc_type = 'facture'");
        $stmt->execute([(int)$payment_id]);
        $existing = $stmt->fetchColumn();
        if ($existing) return $existing;

        $seller = require __DIR__ . '/seller.php';

        // Acheteur : coordonnées de facturation si renseignées, sinon les informations de l'établissement
        $stmt = $pdo->prepare("SELECT nom, adresse, telephone, email, billing_name, billing_address, billing_nif, billing_rc, billing_nis, billing_activity FROM restaurants WHERE id = ?");
        $stmt->execute([(int)$resto_id]);
        $r = $stmt->fetch();
        if (!$r) throw new Exception('Établissement introuvable pour la facture.');
        $stmtMail = $pdo->prepare("SELECT email FROM users WHERE restaurant_id = ? AND role = 'gerant' ORDER BY id LIMIT 1");
        $stmtMail->execute([(int)$resto_id]);
        $login_email = (string)$stmtMail->fetchColumn();
        $buyer = [
            'name'     => trim((string)($r['billing_name'] ?? '')) !== '' ? trim($r['billing_name']) : (string)$r['nom'],
            'shop'     => (string)$r['nom'],
            'address'  => trim((string)($r['billing_address'] ?? '')) !== '' ? trim($r['billing_address']) : (string)($r['adresse'] ?? ''),
            'phone'    => (string)($r['telephone'] ?? ''),
            'email'    => $login_email !== '' ? $login_email : (string)($r['email'] ?? ''),
            'activity' => (string)($r['billing_activity'] ?? ''),
            'nif'      => (string)($r['billing_nif'] ?? ''),
            'rc'       => (string)($r['billing_rc'] ?? ''),
            'nis'      => (string)($r['billing_nis'] ?? ''),
        ];

        // Prix catalogue (pour afficher une éventuelle remise « premiers clients »)
        $stmt = $pdo->query("SELECT key, value FROM app_settings WHERE key IN ('price_monthly', 'price_3_months', 'price_yearly')");
        $settings = [];
        while ($row = $stmt->fetch()) { $settings[$row['key']] = (float)$row['value']; }
        $price_keys = ['monthly' => 'price_monthly', '3_months' => 'price_3_months', 'yearly' => 'price_yearly'];
        $list_price = (float)($settings[$price_keys[$plan] ?? ''] ?? 0);

        $montant = round((float)$montant, 2);
        if ($list_price < $montant) $list_price = $montant; // jamais de remise négative
        $discount = round($list_price - $montant, 2);

        $period_txt = '';
        if (!empty($period_start) && !empty($period_end)) {
            $period_txt = 'du ' . date('d/m/Y', strtotime($period_start)) . ' au ' . date('d/m/Y', strtotime($period_end));
        }
        $lines = [[
            'designation' => 'Abonnement FenneTech — Menu digital avec QR code — Formule ' . invoice_plan_label($plan),
            'detail'      => $period_txt,
            'qty'         => 1,
            'unit_price'  => $list_price,
            'amount'      => $list_price,
        ]];
        if ($discount > 0) {
            $lines[] = ['designation' => 'Remise offre de lancement (premiers clients)', 'detail' => '', 'qty' => 1, 'unit_price' => -$discount, 'amount' => -$discount];
        }

        // Numéro continu sans trou : le compteur est verrouillé par cette transaction
        $year = (int)date('Y');
        $stmt = $pdo->prepare("INSERT INTO invoice_counters (year, doc_type, last_seq) VALUES (?, 'facture', 1)
                               ON CONFLICT (year, doc_type) DO UPDATE SET last_seq = invoice_counters.last_seq + 1
                               RETURNING last_seq");
        $stmt->execute([$year]);
        $seq = (int)$stmt->fetchColumn();
        $number = sprintf('FAC-%d-%04d', $year, $seq);

        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO invoices
            (doc_type, year, seq, number, restaurant_id, payment_id, issued_at, period_start, period_end,
             payment_method, payment_label, paid_at, seller, buyer, lines, total_ttc, total_letters, vat_mention)
            VALUES ('facture', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb, ?, ?, ?)");
        $stmt->execute([
            $year, $seq, $number, (int)$resto_id, (int)$payment_id, $now,
            !empty($period_start) ? $period_start : null, !empty($period_end) ? $period_end : null,
            (string)$method, invoice_payment_label($method), $now,
            json_encode($seller, JSON_UNESCAPED_UNICODE), json_encode($buyer, JSON_UNESCAPED_UNICODE), json_encode($lines, JSON_UNESCAPED_UNICODE),
            $montant, fr_amount_in_words($montant), (string)($seller['vat_mention'] ?? 'TVA non applicable'),
        ]);
        return $number;
    }
}

// ---------------------------------------------------------------
// Lecture d'une facture (avec rattrapage si elle n'a pas pu être émise au moment du paiement)
// ---------------------------------------------------------------
if (!function_exists('invoice_get_or_issue')) {
    function invoice_get_or_issue($pdo, $payment_id) {
        $find = function () use ($pdo, $payment_id) {
            $stmt = $pdo->prepare("SELECT * FROM invoices WHERE payment_id = ? AND doc_type = 'facture'");
            $stmt->execute([(int)$payment_id]);
            return $stmt->fetch();
        };
        $inv = $find();
        if ($inv) return $inv;

        $stmt = $pdo->prepare("SELECT p.*, r.expires_at AS resto_expires FROM payments p LEFT JOIN restaurants r ON r.id = p.restaurant_id WHERE p.id = ? AND p.statut = 'valide'");
        $stmt->execute([(int)$payment_id]);
        $p = $stmt->fetch();
        if (!$p || empty($p['restaurant_id'])) return false;

        $end = !empty($p['resto_expires']) ? $p['resto_expires'] : date('Y-m-d 23:59:59');
        $months = ['monthly' => 1, '3_months' => 3, 'yearly' => 12][$p['plan']] ?? 0;
        $start = null;
        if ($months > 0) {
            // début = lendemain de la fin, moins la durée (cohérent avec sub_period)
            $d = new DateTime(date('Y-m-d', strtotime($end)));
            $d->modify('+1 day');
            $d->modify('-' . $months . ' months');
            $start = $d->format('Y-m-d 00:00:00');
        }
        try {
            $pdo->beginTransaction();
            invoice_issue($pdo, $p['id'], $p['restaurant_id'], $p['plan'], $start, $end, $p['montant'], $p['payment_method'] ?? '');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Facture (rattrapage) non émise : ' . $e->getMessage());
        }
        return $find();
    }
}
