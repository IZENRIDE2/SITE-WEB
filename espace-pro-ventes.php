<?php
/**
 * Ventes de forfaits en magasin et commission des magasins.
 *
 * Stripe prévient le site à chaque événement (stripe-evenements.php) ; chaque événement utile devient UNE ligne
 * d'un journal en ajout seul, au-dessus du dossier du site. Les montants affichés (encaissé, commission) sont
 * toujours recalculés depuis ce journal : rien n'est saisi à la main.
 *
 * Le journal ne contient AUCUNE donnée personnelle : ni nom, ni e-mail, ni carte. Seulement des identifiants
 * Stripe (abonnement, facture), l'identifiant du magasin et des montants.
 *
 * Ligne : date ISO ; type ; événement Stripe ; abonnement ; magasin ; formule ; montant en centimes ; référence
 *   souscription   le client a choisi un forfait après le scan d'un QR code (essai gratuit compris)
 *   paiement       une facture de l'abonnement a été encaissée (montant TTC) ; référence = facture|paiement|débit
 *   remboursement  tout ou partie d'un paiement a été remboursé (montant remboursé) ; même référence
 *   resiliation    l'abonnement a pris fin
 *
 * Règle de commission (décision de la direction du 28/12/2026) : 30 % du TTC réellement encaissé, calculés à chaque
 * paiement d'un forfait mensuel ou annuel, pour le magasin dont le QR code a été scanné. Un remboursement retire
 * la commission correspondante. Pendant l'essai gratuit, rien n'est encaissé : la commission naît au premier paiement.
 */

if (!defined('IZR_PRO')) {
    http_response_code(404);
    exit;
}

const IZR_COMMISSION_TAUX = 0.30;
/** Les prix Stripe du compte IZENRIDE (identifiants publics, pas des secrets) et leur formule. */
const IZR_STRIPE_PRIX = [
    'price_1UrSHO6yYgFxwKrARkZPRmmk' => 'mensuel',
    'price_1UrSHO6yYgFxwKrAgwm2ahFI' => 'annuel',
];
const IZR_FORMULES = ['mensuel' => 'Mensuel', 'annuel' => 'Annuel'];

function izr_fichier_ventes(): string
{
    return dirname(__DIR__) . '/espace-pro-ventes-journal.csv';
}

/** Ajoute une ligne au journal. Rend false si l'événement y figure déjà (Stripe renvoie parfois deux fois le même). */
function izr_vente_noter(string $type, string $evenement, string $abonnement, string $magasin, string $formule, int $montant, string $reference, ?DateTimeImmutable $quand = null): bool
{
    $quand = $quand ?? new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $f = @fopen(izr_fichier_ventes(), 'c+');
    if ($f === false || !flock($f, LOCK_EX)) {
        if ($f !== false) {
            fclose($f);
        }
        izr_alerte('ventes-journal', 'Le journal des ventes n\'a pas pu être ouvert : l\'événement Stripe ' . $evenement . ' n\'est pas enregistré, Stripe le renverra.');
        throw new RuntimeException('journal des ventes indisponible');
    }
    try {
        while (($ligne = fgetcsv($f, 0, ';', '"', '')) !== false) {
            if (($ligne[2] ?? '') === $evenement && ($ligne[1] ?? '') === $type) {
                return false;
            }
        }
        fseek($f, 0, SEEK_END);
        $propre = fn (string $v): string => preg_replace('/[^A-Za-z0-9_|.-]/', '', $v);
        if (fputcsv($f, [$quand->format('Y-m-d\TH:i:sP'), $propre($type), $propre($evenement), $propre($abonnement), $propre($magasin), $propre($formule), $montant, $propre($reference)], ';', '"', '') === false || !fflush($f)) {
            izr_alerte('ventes-journal', 'Le journal des ventes n\'a pas pu être écrit : l\'événement Stripe ' . $evenement . ' n\'est pas enregistré, Stripe le renverra.');
            throw new RuntimeException('journal des ventes non écrit');
        }
        return true;
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

/** Toutes les lignes du journal, dans l'ordre d'arrivée. */
function izr_ventes_lire(): array
{
    $lignes = [];
    $f = @fopen(izr_fichier_ventes(), 'r');
    if ($f === false) {
        return $lignes;
    }
    flock($f, LOCK_SH);
    while (($l = fgetcsv($f, 0, ';', '"', '')) !== false) {
        if (count($l) >= 8) {
            $lignes[] = ['date' => substr((string) $l[0], 0, 10), 'type' => $l[1], 'abonnement' => $l[3], 'magasin' => $l[4], 'formule' => $l[5], 'montant' => (int) $l[6], 'reference' => $l[7]];
        }
    }
    flock($f, LOCK_UN);
    fclose($f);
    return $lignes;
}

/** La commission d'un montant encaissé, en centimes, arrondie au centime le plus proche. */
function izr_commission(int $centimes): int
{
    return (int) round($centimes * IZR_COMMISSION_TAUX);
}

/**
 * Le bilan des ventes entre deux jours inclus ('Y-m-d'), pour les magasins donnés.
 * Rend ['magasins' => [id => [forfaits, mensuel, annuel, encaisse, rembourse, commission, resiliations]], 'total' => idem,
 *       'sans_magasin' => idem (ventes sans QR code reconnu, jamais attribuées à un magasin), 'ouvert' => bool].
 * La commission s'additionne paiement par paiement et se retire remboursement par remboursement : une période
 * peut donc porter le remboursement d'une vente d'une période précédente, et afficher une commission négative.
 */
function izr_ventes_bilan(array $ids, string $du, string $au): array
{
    $vide = ['forfaits' => 0, 'mensuel' => 0, 'annuel' => 0, 'encaisse' => 0, 'rembourse' => 0, 'commission' => 0, 'resiliations' => 0];
    $bilan = ['magasins' => [], 'total' => $vide, 'sans_magasin' => $vide, 'ouvert' => false];
    $lignes = izr_ventes_lire();
    if (!$lignes) {
        return $bilan;
    }
    $bilan['ouvert'] = true;
    $permis = array_flip($ids);
    $annuaire = izr_annuaire();
    // Un abonnement appartient au magasin de sa souscription, quel que soit l'ordre d'arrivée des événements.
    $magasinDe = [];
    $formuleDe = [];
    $abonnementDe = []; // morceau de référence (facture, paiement, débit) -> abonnement, pour retrouver un remboursement
    foreach ($lignes as $l) {
        if ($l['type'] === 'souscription') {
            $magasinDe[$l['abonnement']] = isset($annuaire[$l['magasin']]) && $annuaire[$l['magasin']]['type'] === 'magasin' ? $l['magasin'] : '';
        }
        if ($l['formule'] !== '' && $l['abonnement'] !== '') {
            $formuleDe[$l['abonnement']] = $l['formule'];
        }
        if ($l['type'] === 'paiement') {
            foreach (array_filter(explode('|', $l['reference'])) as $r) {
                $abonnementDe[$r] = $l['abonnement'];
            }
        }
    }
    $ajouter = function (string $magasin, string $cle, int $v) use (&$bilan, $permis, $vide): void {
        if ($magasin === '') {
            $bilan['sans_magasin'][$cle] += $v;
            return;
        }
        if (!isset($permis[$magasin])) {
            return; // hors du périmètre du compte connecté
        }
        $bilan['magasins'][$magasin] = $bilan['magasins'][$magasin] ?? $vide;
        $bilan['magasins'][$magasin][$cle] += $v;
        $bilan['total'][$cle] += $v;
    };
    foreach ($lignes as $l) {
        if ($l['date'] < $du || $l['date'] > $au) {
            continue;
        }
        $abonnement = $l['abonnement'];
        if ($l['type'] === 'remboursement' && $abonnement === '') {
            foreach (array_filter(explode('|', $l['reference'])) as $r) {
                if (isset($abonnementDe[$r])) {
                    $abonnement = $abonnementDe[$r];
                    break;
                }
            }
        }
        $magasin = $magasinDe[$abonnement] ?? '';
        if ($l['type'] === 'souscription') {
            $ajouter($magasin, 'forfaits', 1);
            $formule = $formuleDe[$abonnement] ?? '';
            if (isset(IZR_FORMULES[$formule])) {
                $ajouter($magasin, $formule, 1);
            }
        } elseif ($l['type'] === 'paiement') {
            $ajouter($magasin, 'encaisse', $l['montant']);
            $ajouter($magasin, 'commission', izr_commission($l['montant'])); // 18,00 € sur 59,99 €, 2,10 € sur 6,99 €
        } elseif ($l['type'] === 'remboursement') {
            $ajouter($magasin, 'rembourse', $l['montant']);
            $ajouter($magasin, 'commission', -izr_commission($l['montant']));
        } elseif ($l['type'] === 'resiliation') {
            $ajouter($magasin, 'resiliations', 1);
        }
    }
    // La commission se calcule paiement par paiement : le total est donc la somme exacte des lignes du relevé.
    $bilan['sans_magasin']['commission'] = 0; // une vente sans QR code reconnu ne donne droit à aucune commission
    uasort($bilan['magasins'], fn (array $a, array $b): int => ($b['encaisse'] - $b['rembourse']) <=> ($a['encaisse'] - $a['rembourse']));
    return $bilan;
}

function izr_euros(int $centimes): string
{
    return number_format($centimes / 100, 2, ',', "\u{202F}") . "\u{00A0}€";
}

/** Le bloc « Forfaits et commission » des tableaux de bord. $role : 'magasin', 'enseigne' ou 'direction'. */
function izr_tb_ventes(array $ids, array $c, string $role): void
{
    $du = $c['jours'][$c['d']]->format('Y-m-d');
    $au = $c['aujourdhui']->format('Y-m-d');
    $b = izr_ventes_bilan($ids, $du, $au);
    $annuaire = izr_annuaire();
    echo '<section class="tb2-carte" id="forfaits" aria-label="Forfaits et commission"><div class="tb2-carte-tete"><h2>Forfaits et commission</h2>';
    if ($b['ouvert'] && $role !== 'magasin') {
        echo '<a class="tb2-btn" href="' . izr_tb_lien($c['periode'], '&amp;export=commissions') . '">Exporter le relevé</a>';
    }
    echo '</div>';
    if (!$b['ouvert']) {
        echo '<p class="tb2-note">La vente des forfaits par QR code n\'est pas encore ouverte. Dès la première vente, les forfaits pris, le montant encaissé et la commission de ' . (int) round(IZR_COMMISSION_TAUX * 100) . '&nbsp;% s\'afficheront ici, sans aucune saisie.</p></section>';
        return;
    }
    $t = $b['total'];
    $net = $t['encaisse'] - $t['rembourse'];
    echo '<div class="tb2-ventes">'
        . '<div><span class="tb2-lab">Forfaits pris</span><b>' . izr_tb_nf($t['forfaits']) . '</b><small>' . izr_tb_nf($t['mensuel']) . ' mensuel' . ($t['mensuel'] > 1 ? 's' : '') . ', ' . izr_tb_nf($t['annuel']) . ' annuel' . ($t['annuel'] > 1 ? 's' : '') . '</small></div>'
        . '<div><span class="tb2-lab">Encaissé TTC</span><b>' . izr_euros($net) . '</b><small>' . ($t['rembourse'] > 0 ? 'dont ' . izr_euros($t['rembourse']) . ' remboursés déduits' : 'Aucun remboursement') . '</small></div>'
        . '<div class="tb2-ventes-fort"><span class="tb2-lab">' . ($role === 'direction' ? 'Commission due aux magasins' : 'Votre commission') . '</span><b>' . izr_euros($t['commission']) . '</b><small>' . (int) round(IZR_COMMISSION_TAUX * 100) . '&nbsp;% du TTC encaissé</small></div>'
        . '<div><span class="tb2-lab">Résiliations</span><b>' . izr_tb_nf($t['resiliations']) . '</b><small>Sur la période</small></div></div>';
    if ($role !== 'magasin' && $b['magasins']) {
        echo '<div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col" class="tb2-g">Magasin</th>' . ($role === 'direction' ? '<th scope="col" class="tb2-g">Enseigne</th>' : '')
            . '<th scope="col">Forfaits</th><th scope="col">Mensuels</th><th scope="col">Annuels</th><th scope="col">Encaissé TTC</th><th scope="col">Commission</th></tr></thead><tbody>';
        foreach ($b['magasins'] as $id => $m) {
            echo '<tr><th scope="row" class="tb2-g">' . izr_h($annuaire[$id]['nom']) . '</th>' . ($role === 'direction' ? '<td class="tb2-pale tb2-g">' . izr_h($annuaire[$id]['enseigne']) . '</td>' : '')
                . '<td>' . izr_tb_nf($m['forfaits']) . '</td><td>' . izr_tb_nf($m['mensuel']) . '</td><td>' . izr_tb_nf($m['annuel']) . '</td><td>' . izr_euros($m['encaisse'] - $m['rembourse']) . '</td><td><b>' . izr_euros($m['commission']) . '</b></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    if ($role === 'direction' && $b['sans_magasin']['forfaits'] + $b['sans_magasin']['encaisse'] > 0) {
        $s = $b['sans_magasin'];
        echo '<p class="tb2-note">Hors magasin : ' . izr_tb_nf($s['forfaits']) . ' forfait' . ($s['forfaits'] > 1 ? 's' : '') . ' et ' . izr_euros($s['encaisse'] - $s['rembourse']) . ' encaissés sans QR code reconnu. Aucune commission n\'est attribuée sur ces ventes.</p>';
    }
    echo '<p class="tb2-note">Calcul automatique à chaque paiement reçu par Stripe. Pendant les 7 jours d\'essai du forfait mensuel, le forfait est compté mais rien n\'est encore encaissé : la commission apparaît au premier prélèvement. Un remboursement la retire.</p></section>';
}

/** Le relevé des commissions de la période, par magasin, en tableur. */
function izr_ventes_exporter(array $ids, int $periode, string $nomFichier): void
{
    $c = izr_tb_calcul($ids, $periode);
    $du = $c['jours'][$c['d']];
    $b = izr_ventes_bilan($ids, $du->format('Y-m-d'), $c['aujourdhui']->format('Y-m-d'));
    $annuaire = izr_annuaire();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9-]/', '', $nomFichier) . '-' . $c['aujourdhui']->format('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $f = fopen('php://output', 'w');
    fwrite($f, "\u{FEFF}");
    $nombre = fn (int $centimes): string => number_format($centimes / 100, 2, ',', '');
    fputcsv($f, ['Du', 'Au', 'Enseigne', 'Magasin', 'Forfaits pris', 'Mensuels', 'Annuels', 'Encaissé TTC (€)', 'Remboursé (€)', 'Encaissé net (€)', 'Commission 30 % (€)', 'Résiliations'], ';');
    foreach ($b['magasins'] as $id => $m) {
        fputcsv($f, [$du->format('d/m/Y'), $c['aujourdhui']->format('d/m/Y'), $annuaire[$id]['enseigne'], $annuaire[$id]['nom'], $m['forfaits'], $m['mensuel'], $m['annuel'],
            $nombre($m['encaisse']), $nombre($m['rembourse']), $nombre($m['encaisse'] - $m['rembourse']), $nombre($m['commission']), $m['resiliations']], ';');
    }
    fclose($f);
    exit;
}

/* ───────────────────────── Relevés de commission (justificatifs) ───────────────────────── */

const IZR_MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

/**
 * Le détail des opérations entre deux jours inclus, pour les magasins donnés : une ligne par opération, avec le
 * magasin retrouvé, la référence Stripe de la facture et la commission de la ligne (négative pour un remboursement).
 */
function izr_ventes_lignes(array $ids, string $du, string $au): array
{
    $permis = array_flip($ids);
    $annuaire = izr_annuaire();
    $toutes = izr_ventes_lire();
    $magasinDe = [];
    $formuleDe = [];
    $abonnementDe = [];
    foreach ($toutes as $l) {
        if ($l['type'] === 'souscription') {
            $magasinDe[$l['abonnement']] = isset($annuaire[$l['magasin']]) && $annuaire[$l['magasin']]['type'] === 'magasin' ? $l['magasin'] : '';
        }
        if ($l['formule'] !== '' && $l['abonnement'] !== '') {
            $formuleDe[$l['abonnement']] = $l['formule'];
        }
        if ($l['type'] === 'paiement') {
            foreach (array_filter(explode('|', $l['reference'])) as $r) {
                $abonnementDe[$r] = $l['abonnement'];
            }
        }
    }
    $libelles = ['souscription' => 'Forfait pris', 'paiement' => 'Paiement encaissé', 'remboursement' => 'Remboursement ou litige', 'resiliation' => 'Résiliation'];
    $lignes = [];
    foreach ($toutes as $l) {
        if ($l['date'] < $du || $l['date'] > $au) {
            continue;
        }
        $abonnement = $l['abonnement'];
        if ($abonnement === '') {
            foreach (array_filter(explode('|', $l['reference'])) as $r) {
                if (isset($abonnementDe[$r])) {
                    $abonnement = $abonnementDe[$r];
                    break;
                }
            }
        }
        $magasin = $magasinDe[$abonnement] ?? '';
        if ($magasin === '' || !isset($permis[$magasin])) {
            continue;
        }
        $signe = $l['type'] === 'remboursement' ? -1 : ($l['type'] === 'paiement' ? 1 : 0);
        $lignes[] = ['date' => $l['date'], 'magasin' => $magasin, 'operation' => $libelles[$l['type']] ?? $l['type'], 'formule' => IZR_FORMULES[$formuleDe[$abonnement] ?? ''] ?? '',
            'abonnement' => $abonnement, 'reference' => explode('|', $l['reference'])[0], 'montant' => $signe * $l['montant'], 'commission' => $signe * izr_commission($l['montant'])];
    }
    usort($lignes, fn (array $x, array $y): int => strcmp($x['date'], $y['date']));
    return $lignes;
}

/**
 * Compose un relevé de commission : [objet, texte, pièces jointes]. $qui : identifiant d'un magasin, d'une maison
 * mère, ou 'direction'. $cle : '2027-01' (mensuel) ou '2027-AN' (annuel).
 */
function izr_releve_composer(string $qui, string $cle): array
{
    $annuaire = izr_annuaire();
    [$annee, $partie] = explode('-', $cle);
    $annuel = $partie === 'AN';
    $fuseau = new DateTimeZone(IZR_FUSEAU_DAFFICHAGE);
    $debut = new DateTimeImmutable($annee . '-' . ($annuel ? '01' : $partie) . '-01', $fuseau);
    $fin = $annuel ? $debut->modify('last day of december this year') : $debut->modify('last day of this month');
    $periode = $annuel ? 'l\'année ' . $annee : IZR_MOIS[(int) $partie - 1] . ' ' . $annee;
    if ($qui === 'direction') {
        $ids = array_keys(array_filter($annuaire, fn (array $a): bool => $a['type'] === 'magasin'));
        $nom = 'Réseau partenaires IZEN RIDE';
    } else {
        $ids = $annuaire[$qui]['type'] === 'magasin' ? [$qui] : izr_magasins_du_compte($qui);
        $nom = $annuaire[$qui]['type'] === 'magasin' ? $annuaire[$qui]['nom'] : 'Magasins ' . $annuaire[$qui]['enseigne'];
    }
    $b = izr_ventes_bilan($ids, $debut->format('Y-m-d'), $fin->format('Y-m-d'));
    $lignes = izr_ventes_lignes($ids, $debut->format('Y-m-d'), $fin->format('Y-m-d'));
    $numero = 'REL-' . $cle . '-' . $qui;
    $t = $b['total'];
    $e = fn (int $centimes): string => number_format($centimes / 100, 2, ',', ' ') . ' €';
    $versement = $annuel ? 'Chaque mois a fait l\'objet de son propre relevé et de son propre versement.'
        : 'Versement prévu : ' . IZR_MOIS[(int) $fin->modify('first day of +2 months')->format('n') - 1] . ' ' . $fin->modify('first day of +2 months')->format('Y') . ', par virement, sur facture.';
    $texte = "RELEVÉ DE COMMISSION N° " . $numero . "\n"
        . $nom . "\nPériode : " . $periode . ' (du ' . $debut->format('d/m/Y') . ' au ' . $fin->format('d/m/Y') . ")\n\n"
        . 'Forfaits pris : ' . $t['forfaits'] . ' (' . $t['mensuel'] . ' mensuel' . ($t['mensuel'] > 1 ? 's' : '') . ', ' . $t['annuel'] . ' annuel' . ($t['annuel'] > 1 ? 's' : '') . ")\n"
        . 'Encaissé TTC : ' . $e($t['encaisse']) . "\n"
        . 'Remboursements et litiges : ' . $e($t['rembourse']) . "\n"
        . 'Encaissé net TTC : ' . $e($t['encaisse'] - $t['rembourse']) . "\n"
        . 'Résiliations : ' . $t['resiliations'] . "\n\n"
        . 'COMMISSION (' . (int) round(IZR_COMMISSION_TAUX * 100) . ' % du TTC encaissé, paiement par paiement) : ' . $e($t['commission']) . "\n"
        . ($t['commission'] < 0 ? "Les remboursements de la période dépassent les encaissements : ce montant est à déduire du prochain versement.\n" : $versement . "\n") . "\n";
    if (count($ids) > 1) {
        $texte .= "PAR MAGASIN\n";
        foreach ($b['magasins'] as $id => $m) {
            $texte .= $annuaire[$id]['nom'] . ' : ' . $m['forfaits'] . ' forfait' . ($m['forfaits'] > 1 ? 's' : '') . ', ' . $e($m['encaisse'] - $m['rembourse']) . ' encaissés, commission ' . $e($m['commission']) . "\n";
        }
        $texte .= "\n";
    }
    $texte .= "Le fichier joint détaille chaque opération, avec la référence de la facture Stripe : il s'ouvre dans Excel.\n"
        . "Ce relevé est établi automatiquement à partir des paiements reçus. Il sert de justificatif du calcul de la commission ; ce n'est pas une facture.\n";
    $nombre = fn (int $centimes): string => number_format($centimes / 100, 2, ',', '');
    $csv = "\u{FEFF}" . 'Relevé;Date;Enseigne;Magasin;Opération;Formule;Référence Stripe;Abonnement;Montant TTC (€);Commission (€)' . "\r\n";
    foreach ($lignes as $l) {
        $csv .= implode(';', [$numero, DateTimeImmutable::createFromFormat('Y-m-d', $l['date'])->format('d/m/Y'), $annuaire[$l['magasin']]['enseigne'], $annuaire[$l['magasin']]['nom'],
            $l['operation'], $l['formule'], $l['reference'], $l['abonnement'], $nombre($l['montant']), $nombre($l['commission'])]) . "\r\n";
    }
    $csv .= implode(';', [$numero, '', '', 'TOTAL', '', '', '', '', $nombre($t['encaisse'] - $t['rembourse']), $nombre($t['commission'])]) . "\r\n";
    $objet = 'IZEN RIDE : relevé de commission de ' . $periode . ' (' . $nom . ')';
    return [$objet, $texte, [['nom' => strtolower($numero) . '.csv', 'type' => 'text/csv; charset=UTF-8', 'contenu' => $csv]], $t, count($lignes)];
}

/**
 * Envoie les relevés dus : celui du mois écoulé du 1er au 10 de chaque mois, celui de l'année écoulée du 1er au
 * 15 janvier. Chaque destinataire ne reçoit chaque relevé qu'une fois (état dans espace-pro-releves.json).
 * Destinataires : la direction (toujours, relevé complet), chaque maison mère au compte validé (tous ses magasins),
 * chaque magasin au compte validé qui a eu au moins une opération sur la période.
 * $plafond borne le nombre d'e-mails par passage. Rend le nombre d'e-mails partis (ou qui partiraient, à l'essai).
 */
function izr_releves_envoyer(DateTimeImmutable $maintenant, int $plafond = 40, bool $essai = false): int
{
    if (!is_file(izr_fichier_ventes())) {
        return 0; // les ventes ne sont pas ouvertes : rien à justifier
    }
    $jour = (int) $maintenant->format('j');
    $dus = [];
    if ($jour <= 10) {
        $dus[] = $maintenant->modify('first day of last month')->format('Y-m');
    }
    if ($maintenant->format('n') === '1' && $jour <= 15) {
        $dus[] = ((int) $maintenant->format('Y') - 1) . '-AN';
    }
    if (!$dus) {
        return 0;
    }
    $fichier = dirname(__DIR__) . '/espace-pro-releves.json';
    $etat = json_decode((string) @file_get_contents($fichier), true);
    $etat = is_array($etat) ? $etat : [];
    $annuaire = izr_annuaire();
    $comptes = izr_comptes_lire();
    $partis = 0;
    foreach ($dus as $cle) {
        $faits = $etat[$cle] ?? [];
        $destinataires = ['direction' => IZR_ALERTE_A];
        foreach ($annuaire as $id => $a) {
            $c = $comptes[$id] ?? [];
            $email = (string) ($c['contact']['email'] ?? '');
            if (!empty($c['valide']) && !empty($c['actif']) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $destinataires[$id] = $email;
            }
        }
        foreach ($destinataires as $qui => $email) {
            if (in_array($qui, $faits, true)) {
                continue;
            }
            if ($partis >= $plafond) {
                break 2;
            }
            [$objet, $texte, $pieces, $total, $nbLignes] = izr_releve_composer($qui, $cle);
            $estMagasin = $qui !== 'direction' && $annuaire[$qui]['type'] === 'magasin';
            if ($estMagasin && $nbLignes === 0) {
                $faits[] = $qui; // aucun mouvement : pas de relevé vide dans la boîte du magasin
                continue;
            }
            if ($qui === 'direction') {
                $texte .= "\nCe relevé complet est à conserver et à transmettre aux magasins qui n'ont pas encore de compte validé : eux ne reçoivent rien directement.\n";
            }
            if ($essai || izr_courriel($email, $objet, $texte, $pieces)) {
                $faits[] = $qui;
                $partis++;
            } else {
                izr_alerte('releve-commission', 'Le relevé de commission ' . $cle . ' n\'a pas pu être envoyé à ' . $qui . '. Il sera retenté au prochain passage.');
            }
        }
        $etat[$cle] = $faits;
    }
    if (!$essai) {
        @file_put_contents($fichier, json_encode($etat), LOCK_EX);
    }
    return $partis;
}
