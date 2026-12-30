<?php
/**
 * Ventes de forfaits en magasin et commission des magasins.
 *
 * Stripe prévient le site à chaque événement (stripe-evenements.php) ; chaque événement utile devient UNE ligne
 * de la base des ventes (SQLite), au-dessus du dossier du site. Les montants affichés (encaissé, commission) sont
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

require_once __DIR__ . '/espace-pro-conseillers.php';

const IZR_COMMISSION_TAUX = 0.30;
/** Les prix Stripe du compte IZENRIDE (identifiants publics, pas des secrets) et leur formule. */
const IZR_STRIPE_PRIX = [
    'price_1UrSHO6yYgFxwKrARkZPRmmk' => 'mensuel',
    'price_1UrSHO6yYgFxwKrAgwm2ahFI' => 'annuel',
];
const IZR_FORMULES = ['mensuel' => 'Mensuel', 'annuel' => 'Annuel'];

function izr_fichier_ventes(): string
{
    return dirname(__DIR__) . '/espace-pro-ventes.sqlite';
}

/**
 * La base des ventes (SQLite, un seul fichier au-dessus du dossier du site). Avec plus de 130 magasins sur un an,
 * le nombre d'opérations se compte en centaines de milliers : une base indexée retrouve un paiement ou additionne
 * un mois sans relire tout l'historique. $creer = true la crée au premier événement Stripe ; sinon une base
 * absente rend null (« ventes pas encore ouvertes »).
 */
function izr_ventes_base(bool $creer = false): ?PDO
{
    static $base = null;
    if ($base instanceof PDO) {
        return $base;
    }
    $fichier = izr_fichier_ventes();
    if (!$creer && !is_file($fichier)) {
        return null;
    }
    if (!extension_loaded('pdo_sqlite')) {
        izr_alerte('ventes-base', 'L\'hébergement ne propose pas SQLite : les ventes de forfaits ne peuvent pas être enregistrées.');
        throw new RuntimeException('base des ventes indisponible');
    }
    try {
        $pdo = new PDO('sqlite:' . $fichier, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8]);
        $pdo->exec('PRAGMA busy_timeout = 8000');
        $pdo->exec('PRAGMA synchronous = FULL');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ventes (n INTEGER PRIMARY KEY, instant TEXT NOT NULL, jour TEXT NOT NULL, type TEXT NOT NULL, evenement TEXT NOT NULL,
            abonnement TEXT NOT NULL, formule TEXT NOT NULL, montant INTEGER NOT NULL, commission INTEGER NOT NULL, reference TEXT NOT NULL, de INTEGER, UNIQUE (evenement, type))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ventes_jour ON ventes (jour)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ventes_abonnement ON ventes (abonnement)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ventes_de ON ventes (de)');
        // Un abonnement appartient au magasin de sa souscription, quel que soit l'ordre d'arrivée des événements.
        $pdo->exec('CREATE TABLE IF NOT EXISTS abonnements (abonnement TEXT PRIMARY KEY, magasin TEXT, formule TEXT NOT NULL DEFAULT \'\') WITHOUT ROWID');
        // Chaque morceau de référence d'un paiement (facture, paiement, débit) mène à sa ligne : c'est ainsi qu'un remboursement retrouve sa vente.
        $pdo->exec('CREATE TABLE IF NOT EXISTS refs (ref TEXT PRIMARY KEY, paiement INTEGER NOT NULL) WITHOUT ROWID');
        // Le code du vendeur en magasin qui a fait la vente ('' : vente du magasin seul). Ajouté le 2026-12-30.
        if (!in_array('vendeur', array_column($pdo->query('PRAGMA table_info(abonnements)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE abonnements ADD COLUMN vendeur TEXT NOT NULL DEFAULT \'\'');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS abonnements_vendeur ON abonnements (vendeur)');
        @chmod($fichier, 0600);
    } catch (PDOException $e) {
        izr_alerte('ventes-base', 'La base des ventes n\'a pas pu être ouverte : les événements Stripe ne sont pas enregistrés, Stripe les renverra.');
        throw new RuntimeException('base des ventes indisponible');
    }
    return $base = $pdo;
}

/** La ligne de paiement que désignent ces morceaux de référence : ['n' => …, 'abonnement' => …], ou null. */
function izr_vente_paiement(PDO $pdo, array $morceaux): ?array
{
    $morceaux = array_values(array_filter($morceaux, fn ($m): bool => is_string($m) && $m !== ''));
    if (!$morceaux) {
        return null;
    }
    $q = $pdo->prepare('SELECT v.n, v.abonnement FROM refs r JOIN ventes v ON v.n = r.paiement WHERE r.ref IN (' . implode(',', array_fill(0, count($morceaux), '?')) . ') LIMIT 1');
    $q->execute($morceaux);
    $l = $q->fetch();
    return $l === false ? null : ['n' => (int) $l['n'], 'abonnement' => (string) $l['abonnement']];
}

/**
 * Enregistre une opération. Rend false si l'événement y figure déjà (Stripe renvoie parfois deux fois le même).
 * $cumul = true (remboursement) : $montant est le CUMUL remboursé sur le paiement ; seul ce qui dépasse les
 * remboursements déjà notés est enregistré, dans la même transaction (deux appels simultanés ne comptent pas double).
 * Lève RuntimeException si la base ne peut pas être écrite, ou 'paiement inconnu' si un remboursement ne retrouve pas sa vente.
 */
function izr_vente_noter(string $type, string $evenement, string $abonnement, string $magasin, string $formule, int $montant, string $reference, ?DateTimeImmutable $quand = null, bool $cumul = false, string $vendeur = ''): bool
{
    $quand = $quand ?? new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $propre = fn (string $v): string => (string) preg_replace('/[^A-Za-z0-9_|.-]/', '', $v);
    [$type, $evenement, $abonnement, $magasin, $formule, $reference, $vendeur] = array_map($propre, [$type, $evenement, $abonnement, $magasin, $formule, $reference, $vendeur]);
    $pdo = izr_ventes_base(true);
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $de = null;
        if ($type === 'remboursement') {
            $paiement = izr_vente_paiement($pdo, explode('|', $reference));
            if ($paiement === null) {
                $pdo->exec('ROLLBACK');
                throw new DomainException('paiement inconnu');
            }
            $de = $paiement['n'];
            $abonnement = $paiement['abonnement'];
            if ($cumul) {
                $q = $pdo->prepare('SELECT COALESCE(SUM(montant), 0) FROM ventes WHERE type = \'remboursement\' AND de = ?');
                $q->execute([$de]);
                $montant -= (int) $q->fetchColumn();
                if ($montant <= 0) {
                    $pdo->exec('ROLLBACK');
                    return false;
                }
            }
        }
        $commission = $type === 'paiement' ? izr_commission($montant) : ($type === 'remboursement' ? -izr_commission($montant) : 0);
        $q = $pdo->prepare('INSERT OR IGNORE INTO ventes (instant, jour, type, evenement, abonnement, formule, montant, commission, reference, de) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([$quand->format('Y-m-d\TH:i:sP'), $quand->format('Y-m-d'), $type, $evenement, $abonnement, $formule, $montant, $commission, $reference, $de]);
        if ($q->rowCount() === 0) {
            $pdo->exec('ROLLBACK');
            return false;
        }
        $n = (int) $pdo->lastInsertId();
        if ($abonnement !== '' && $type !== 'remboursement') {
            $pdo->prepare('INSERT OR IGNORE INTO abonnements (abonnement, magasin, formule) VALUES (?, NULL, \'\')')->execute([$abonnement]);
            if ($type === 'souscription') {
                $pdo->prepare('UPDATE abonnements SET magasin = ?, vendeur = ? WHERE abonnement = ?')->execute([$magasin, $vendeur, $abonnement]);
            }
            if ($formule !== '') {
                $pdo->prepare('UPDATE abonnements SET formule = ? WHERE abonnement = ?')->execute([$formule, $abonnement]);
            }
        }
        if ($type === 'paiement') {
            $r = $pdo->prepare('INSERT OR IGNORE INTO refs (ref, paiement) VALUES (?, ?)');
            foreach (array_filter(explode('|', $reference)) as $morceau) {
                $r->execute([$morceau, $n]);
            }
        }
        $pdo->exec('COMMIT');
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        izr_alerte('ventes-base', 'La base des ventes n\'a pas pu être écrite : l\'événement Stripe ' . $evenement . ' n\'est pas enregistré, Stripe le renverra.');
        throw new RuntimeException('base des ventes non écrite');
    }
}

/** Vrai dès qu'une première opération est enregistrée. */
function izr_ventes_ouvertes(): bool
{
    try {
        $pdo = izr_ventes_base();
        return $pdo !== null && $pdo->query('SELECT 1 FROM ventes LIMIT 1')->fetchColumn() !== false;
    } catch (RuntimeException | PDOException $e) {
        return false;
    }
}

/** La commission d'un montant encaissé, en centimes, arrondie au centime le plus proche. */
function izr_commission(int $centimes): int
{
    return (int) round($centimes * IZR_COMMISSION_TAUX);
}

/**
 * La rétrocommission du vendeur en magasin : 5 % des montants TTC encaissés avec son code, remboursements déduits
 * (décision de la direction du 2026-12-30). Elle est due au vendeur PAR SON MAGASIN, qui la prélève sur sa propre
 * commission : le site en fournit la base de calcul, il ne verse rien. null la désactive (ventes comptées sans montant).
 */
const IZR_RETRO_VENDEUR_TAUX = 0.05;

/** La rétrocommission d'un vendeur sur un montant net encaissé, en centimes ; null si le taux n'est pas fixé. */
function izr_retro_vendeur(int $centimes): ?int
{
    return IZR_RETRO_VENDEUR_TAUX === null ? null : (int) round($centimes * IZR_RETRO_VENDEUR_TAUX);
}

/**
 * Les ventes par vendeur en magasin entre deux jours inclus, pour les magasins donnés.
 * Rend [code => ['magasin', 'forfaits', 'mensuel', 'annuel', 'encaisse', 'rembourse', 'resiliations']], du plus vendeur au moins vendeur.
 * Seules les ventes faites avec un code vendeur y figurent.
 */
function izr_ventes_bilan_vendeurs(array $ids, string $du, string $au): array
{
    $ids = array_values($ids);
    if (!$ids || !izr_ventes_ouvertes()) {
        return [];
    }
    $q = izr_ventes_base()->prepare('SELECT a.vendeur, a.magasin, v.type, a.formule, COUNT(*) AS nombre, SUM(v.montant) AS montant
        FROM ventes v JOIN abonnements a ON a.abonnement = v.abonnement
        WHERE v.jour BETWEEN ? AND ? AND a.vendeur <> \'\' AND a.magasin IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY 1, 2, 3, 4');
    $q->execute(array_merge([$du, $au], $ids));
    $vide = ['magasin' => '', 'forfaits' => 0, 'mensuel' => 0, 'annuel' => 0, 'encaisse' => 0, 'rembourse' => 0, 'resiliations' => 0];
    $bilan = [];
    foreach ($q as $l) {
        $code = (string) $l['vendeur'];
        $bilan[$code] = $bilan[$code] ?? array_merge($vide, ['magasin' => (string) $l['magasin']]);
        if ($l['type'] === 'souscription') {
            $bilan[$code]['forfaits'] += (int) $l['nombre'];
            if (isset(IZR_FORMULES[$l['formule']])) {
                $bilan[$code][$l['formule']] += (int) $l['nombre'];
            }
        } elseif ($l['type'] === 'paiement') {
            $bilan[$code]['encaisse'] += (int) $l['montant'];
        } elseif ($l['type'] === 'remboursement') {
            $bilan[$code]['rembourse'] += (int) $l['montant'];
        } elseif ($l['type'] === 'resiliation') {
            $bilan[$code]['resiliations'] += (int) $l['nombre'];
        }
    }
    uasort($bilan, fn (array $a, array $b): int => [$b['encaisse'] - $b['rembourse'], $b['forfaits']] <=> [$a['encaisse'] - $a['rembourse'], $a['forfaits']]);
    return $bilan;
}

/**
 * Le bloc « Vendeurs en magasin » des tableaux de bord : les ventes par code vendeur sur la période, puis tous les codes
 * du périmètre et le formulaire qui en crée un. $role : 'magasin', 'enseigne' ou 'direction'. $retour : message du dernier envoi.
 */
function izr_tb_vendeurs(array $ids, array $c, string $role, string $jeton, array $retour = []): void
{
    $du = $c['jours'][$c['d']]->format('Y-m-d');
    $au = $c['aujourdhui']->format('Y-m-d');
    $annuaire = izr_annuaire();
    $permis = array_flip($ids);
    $tous = array_filter(izr_conseillers_lire(), fn (array $v): bool => isset($permis[$v['magasin']]));
    $ventes = izr_ventes_bilan_vendeurs($ids, $du, $au);
    echo '<section class="tb2-carte" id="vendeurs" aria-label="Vendeurs en magasin"><div class="tb2-carte-tete"><h2>Vendeurs en magasin</h2></div>';
    if (($retour['message'] ?? '') !== '') {
        echo '<p class="tb2-note" role="status"><b>' . izr_h($retour['message']) . '</b></p>';
    }
    if (($retour['erreur'] ?? '') !== '') {
        echo '<p class="tb2-note tb2-alerte" role="alert">' . izr_h($retour['erreur']) . '</p>';
    }
    echo '<p class="tb2-note">Chaque vendeur formé reçoit par e-mail un code personnel. Le client le saisit au moment de choisir son forfait : la vente est alors attribuée au vendeur.'
        . (IZR_RETRO_VENDEUR_TAUX === null ? '' : ' Sa rétrocommission est de ' . rtrim(rtrim(number_format(IZR_RETRO_VENDEUR_TAUX * 100, 1, ',', ''), '0'), ',') . ' % des montants encaissés avec son code, remboursements déduits. Elle lui est versée par son magasin : ce tableau en donne la base de calcul.') . '</p>';
    if (!$tous) {
        echo '<p class="tb2-note">Aucun vendeur n\'a encore de code' . ($role === 'magasin' ? ' dans ce magasin' : '') . '.</p>';
    } else {
        echo '<div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col" class="tb2-g">Vendeur</th>' . ($role === 'magasin' ? '' : '<th scope="col" class="tb2-g">Magasin</th>') . '<th scope="col" class="tb2-g">Code</th><th scope="col">Forfaits</th><th scope="col">Résiliations</th><th scope="col">Encaissé net</th>'
            . (IZR_RETRO_VENDEUR_TAUX === null ? '' : '<th scope="col">Rétrocommission</th>') . '<th scope="col" class="tb2-g">État</th><th scope="col" class="tb2-g">Actions</th></tr></thead><tbody>';
        $ordre = array_keys($ventes + $tous);
        foreach ($ordre as $code) {
            if (!isset($tous[$code])) {
                continue;
            }
            $v = $tous[$code];
            $b = $ventes[$code] ?? ['forfaits' => 0, 'encaisse' => 0, 'rembourse' => 0, 'resiliations' => 0];
            $net = $b['encaisse'] - $b['rembourse'];
            $form = '<form method="post" action="/espace-pro.html#vendeurs" class="tb2-ligne-form"><input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="code" value="' . $code . '">';
            echo '<tr><td class="tb2-g">' . izr_h($v['nom']) . '<br><small>' . izr_h($v['email']) . '</small></td>' . ($role === 'magasin' ? '' : '<td class="tb2-g">' . izr_h($annuaire[$v['magasin']]['nom']) . '</td>')
                . '<td class="tb2-g"><code>' . substr($code, 0, 3) . ' ' . substr($code, 3) . '</code></td><td>' . izr_tb_nf($b['forfaits']) . '</td><td>' . izr_tb_nf($b['resiliations']) . '</td><td>' . izr_euros($net) . '</td>'
                . (IZR_RETRO_VENDEUR_TAUX === null ? '' : '<td>' . izr_euros((int) izr_retro_vendeur($net)) . '</td>')
                . '<td class="tb2-g">' . ($v['actif'] ? 'Actif' : 'Fermé') . '</td><td class="tb2-g">' . $form
                . ($v['actif'] ? '<button class="tb2-btn" name="action" value="vendeur_code_renvoyer">Renvoyer le code</button> <button class="tb2-btn" name="action" value="vendeur_code_fermer">Fermer</button>'
                    : '<button class="tb2-btn" name="action" value="vendeur_code_rouvrir">Rouvrir</button>') . '</form></td></tr>';
        }
        echo '</tbody></table></div><p class="tb2-note">Forfaits, résiliations et montants : période affichée. Les remboursements sont déduits de l\'encaissé. Un code fermé n\'est plus accepté au paiement ; les ventes déjà faites restent attribuées.</p>';
    }
    $lienFormation = 'https://izenride.fr/formation-vendeurs.php' . ($role === 'magasin' ? '?magasin=' . rawurlencode($ids[0]) : '');
    echo '<p class="tb2-note"><b>Former un vendeur.</b> Transmettez-lui ce lien : <a href="' . izr_h($lienFormation) . '">' . izr_h($lienFormation) . '</a>. Il suit la formation sur son téléphone (20 minutes), répond au questionnaire, et reçoit son code vendeur par e-mail. Vous êtes prévenu à chaque nouveau vendeur formé.</p>';
    echo '<form method="post" action="/espace-pro.html#vendeurs" class="tb2-ajout"><input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="action" value="vendeur_code_creer">'
        . '<h3>Créer un code vendeur sans formation</h3>';
    if ($role === 'magasin') {
        echo '<input type="hidden" name="magasin" value="' . izr_h($ids[0]) . '">';
    } else {
        echo '<label for="tb2-vm">Magasin</label><select id="tb2-vm" name="magasin" required><option value="">Choisir un magasin</option>';
        foreach ($ids as $id) {
            echo '<option value="' . izr_h($id) . '">' . izr_h($annuaire[$id]['nom']) . '</option>';
        }
        echo '</select>';
    }
    echo '<label for="tb2-vn">Prénom et nom du vendeur</label><input id="tb2-vn" name="nom" type="text" required maxlength="80" autocomplete="off">'
        . '<label for="tb2-ve">Adresse e-mail du vendeur</label><input id="tb2-ve" name="email" type="email" required maxlength="160" autocomplete="off">'
        . '<button class="tb2-btn tb2-btn-fort">Créer le code et l\'envoyer par e-mail</button></form></section>';
}

/** Traite un envoi du bloc « Vendeurs en magasin ». $ids : les magasins que le compte connecté peut gérer. Rend ['message' => …] ou ['erreur' => …]. */
function izr_tb_vendeurs_traiter(array $ids, array $post): array
{
    $action = (string) ($post['action'] ?? '');
    $permis = array_flip($ids);
    if ($action === 'vendeur_code_creer') {
        $magasin = (string) ($post['magasin'] ?? '');
        if (!isset($permis[$magasin])) {
            return ['erreur' => 'Choisissez un magasin de votre périmètre.'];
        }
        [$code, $erreur] = izr_conseiller_creer($magasin, (string) ($post['nom'] ?? ''), (string) ($post['email'] ?? ''), 'console');
        if ($erreur !== '') {
            return ['erreur' => $erreur];
        }
        $lisible = substr($code, 0, 3) . ' ' . substr($code, 3);
        return izr_conseiller_envoyer_code($code) ? ['message' => 'Code vendeur ' . $lisible . ' créé et envoyé par e-mail.']
            : ['erreur' => 'Le code ' . $lisible . ' est créé, mais l\'e-mail n\'est pas parti. Utilisez « Renvoyer le code ».'];
    }
    $code = izr_code_vendeur_propre((string) ($post['code'] ?? ''));
    $v = izr_conseillers_lire()[$code] ?? null;
    if ($v === null || !isset($permis[$v['magasin']])) {
        return ['erreur' => 'Ce code vendeur n\'existe pas dans votre périmètre.'];
    }
    if ($action === 'vendeur_code_renvoyer') {
        return izr_conseiller_envoyer_code($code) ? ['message' => 'Code renvoyé à ' . $v['nom'] . '.'] : ['erreur' => 'L\'e-mail n\'est pas parti. Réessayez dans un instant.'];
    }
    if ($action === 'vendeur_code_fermer' || $action === 'vendeur_code_rouvrir') {
        $actif = $action === 'vendeur_code_rouvrir';
        return izr_conseiller_activer($code, $actif) ? ['message' => 'Code de ' . $v['nom'] . ($actif ? ' rouvert.' : ' fermé : il n\'est plus accepté au paiement.')]
            : ['erreur' => 'Le fichier des vendeurs n\'a pas pu être écrit.'];
    }
    return ['erreur' => 'Action inconnue.'];
}

/**
 * Le bilan des ventes entre deux jours inclus ('Y-m-d'), pour les magasins donnés.
 * Rend ['magasins' => [id => [forfaits, mensuel, annuel, encaisse, rembourse, commission, resiliations]], 'total' => idem,
 *       'sans_magasin' => idem (ventes sans QR code reconnu, jamais attribuées à un magasin), 'ouvert' => bool].
 * La commission est figée à chaque paiement et retirée à chaque remboursement : une période peut donc porter le
 * remboursement d'une vente d'une période précédente, et afficher une commission négative.
 */
function izr_ventes_bilan(array $ids, string $du, string $au): array
{
    $vide = ['forfaits' => 0, 'mensuel' => 0, 'annuel' => 0, 'encaisse' => 0, 'rembourse' => 0, 'commission' => 0, 'resiliations' => 0];
    $bilan = ['magasins' => [], 'total' => $vide, 'sans_magasin' => $vide, 'ouvert' => false];
    if (!izr_ventes_ouvertes()) {
        return $bilan;
    }
    $bilan['ouvert'] = true;
    $permis = array_flip($ids);
    $annuaire = izr_annuaire();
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
    $q = izr_ventes_base()->prepare('SELECT COALESCE(a.magasin, \'\') AS magasin, v.type, COALESCE(a.formule, \'\') AS formule, COUNT(*) AS nombre, SUM(v.montant) AS montant, SUM(v.commission) AS commission
        FROM ventes v LEFT JOIN abonnements a ON a.abonnement = v.abonnement WHERE v.jour BETWEEN ? AND ? GROUP BY 1, 2, 3');
    $q->execute([$du, $au]);
    foreach ($q as $l) {
        $magasin = isset($annuaire[$l['magasin']]) && $annuaire[$l['magasin']]['type'] === 'magasin' ? $l['magasin'] : '';
        if ($l['type'] === 'souscription') {
            $ajouter($magasin, 'forfaits', (int) $l['nombre']);
            if (isset(IZR_FORMULES[$l['formule']])) {
                $ajouter($magasin, $l['formule'], (int) $l['nombre']);
            }
        } elseif ($l['type'] === 'paiement') {
            $ajouter($magasin, 'encaisse', (int) $l['montant']);
            $ajouter($magasin, 'commission', (int) $l['commission']); // 18,00 € sur 59,99 €, 2,10 € sur 6,99 €
        } elseif ($l['type'] === 'remboursement') {
            $ajouter($magasin, 'rembourse', (int) $l['montant']);
            $ajouter($magasin, 'commission', (int) $l['commission']);
        } elseif ($l['type'] === 'resiliation') {
            $ajouter($magasin, 'resiliations', (int) $l['nombre']);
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

/** Au-delà, le détail opération par opération ne tient plus dans une pièce jointe : le relevé joint le récapitulatif par magasin. */
const IZR_RELEVE_LIGNES_MAX = 20000;
const IZR_MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

/**
 * Le détail des opérations entre deux jours inclus, pour les magasins donnés : une ligne par opération, avec le
 * magasin retrouvé, la référence Stripe de la facture et la commission de la ligne (négative pour un remboursement).
 */
function izr_ventes_lignes(array $ids, string $du, string $au, int $limite = IZR_RELEVE_LIGNES_MAX): array
{
    $ids = array_values($ids);
    if (!$ids || !izr_ventes_ouvertes()) {
        return [];
    }
    $libelles = ['souscription' => 'Forfait pris', 'paiement' => 'Paiement encaissé', 'remboursement' => 'Remboursement ou litige', 'resiliation' => 'Résiliation'];
    $q = izr_ventes_base()->prepare('SELECT v.jour, v.type, v.abonnement, v.montant, v.commission, v.reference, a.magasin, a.formule, a.vendeur
        FROM ventes v JOIN abonnements a ON a.abonnement = v.abonnement
        WHERE v.jour BETWEEN ? AND ? AND a.magasin IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY v.jour, v.n LIMIT ' . ($limite + 1));
    $q->execute(array_merge([$du, $au], $ids));
    $lignes = [];
    foreach ($q as $l) {
        $signe = $l['type'] === 'remboursement' ? -1 : ($l['type'] === 'paiement' ? 1 : 0);
        $lignes[] = ['date' => $l['jour'], 'magasin' => $l['magasin'], 'operation' => $libelles[$l['type']] ?? $l['type'], 'formule' => IZR_FORMULES[$l['formule']] ?? '',
            'abonnement' => $l['abonnement'], 'vendeur' => (string) $l['vendeur'], 'reference' => explode('|', $l['reference'])[0], 'montant' => $signe * (int) $l['montant'], 'commission' => $signe === 0 ? 0 : (int) $l['commission']];
    }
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
    $parVendeur = izr_ventes_bilan_vendeurs($ids, $debut->format('Y-m-d'), $fin->format('Y-m-d'));
    if ($parVendeur) {
        $conseillers = izr_conseillers_lire();
        $texte .= 'PAR VENDEUR (ventes faites avec un code vendeur' . (IZR_RETRO_VENDEUR_TAUX === null ? '' : ' ; rétrocommission de ' . rtrim(rtrim(number_format(IZR_RETRO_VENDEUR_TAUX * 100, 1, ',', ''), '0'), ',') . ' % due par le magasin à son vendeur') . ")\n";
        foreach ($parVendeur as $code => $v) {
            $net = $v['encaisse'] - $v['rembourse'];
            $texte .= ($conseillers[$code]['nom'] ?? 'Vendeur') . ' (code ' . $code . ', ' . $annuaire[$v['magasin']]['nom'] . ') : ' . $v['forfaits'] . ' forfait' . ($v['forfaits'] > 1 ? 's' : '')
                . ', ' . $v['resiliations'] . ' résiliation' . ($v['resiliations'] > 1 ? 's' : '') . ', ' . $e($net) . ' encaissés' . (IZR_RETRO_VENDEUR_TAUX === null ? '' : ', rétrocommission ' . $e((int) izr_retro_vendeur($net))) . "\n";
        }
        $texte .= "\n";
    }
    $nombre = fn (int $centimes): string => number_format($centimes / 100, 2, ',', '');
    $detail = count($lignes) <= IZR_RELEVE_LIGNES_MAX;
    if ($detail) {
        $texte .= "Le fichier joint détaille chaque opération, avec la référence de la facture Stripe : il s'ouvre dans Excel.\n";
        $csv = "\u{FEFF}" . 'Relevé;Date;Enseigne;Magasin;Opération;Formule;Code vendeur;Référence Stripe;Abonnement;Montant TTC (€);Commission (€)' . "\r\n";
        foreach ($lignes as $l) {
            $csv .= implode(';', [$numero, DateTimeImmutable::createFromFormat('Y-m-d', $l['date'])->format('d/m/Y'), $annuaire[$l['magasin']]['enseigne'], $annuaire[$l['magasin']]['nom'],
                $l['operation'], $l['formule'], $l['vendeur'], $l['reference'], $l['abonnement'], $nombre($l['montant']), $nombre($l['commission'])]) . "\r\n";
        }
        $csv .= implode(';', [$numero, '', '', 'TOTAL', '', '', '', '', '', $nombre($t['encaisse'] - $t['rembourse']), $nombre($t['commission'])]) . "\r\n";
    } else {
        $texte .= "La période compte plus de " . number_format(IZR_RELEVE_LIGNES_MAX, 0, ',', ' ') . " opérations : le fichier joint donne le récapitulatif par magasin. Le détail opération par opération figure dans le relevé de chaque magasin.\n";
        $csv = "\u{FEFF}" . 'Relevé;Enseigne;Magasin;Forfaits pris;Mensuels;Annuels;Encaissé TTC (€);Remboursé (€);Encaissé net (€);Commission (€);Résiliations' . "\r\n";
        foreach ($b['magasins'] as $id => $m) {
            $csv .= implode(';', [$numero, $annuaire[$id]['enseigne'], $annuaire[$id]['nom'], $m['forfaits'], $m['mensuel'], $m['annuel'], $nombre($m['encaisse']), $nombre($m['rembourse']),
                $nombre($m['encaisse'] - $m['rembourse']), $nombre($m['commission']), $m['resiliations']]) . "\r\n";
        }
        $csv .= implode(';', [$numero, '', 'TOTAL', $t['forfaits'], $t['mensuel'], $t['annuel'], $nombre($t['encaisse']), $nombre($t['rembourse']), $nombre($t['encaisse'] - $t['rembourse']), $nombre($t['commission']), $t['resiliations']]) . "\r\n";
    }
    $texte .= "Ce relevé est établi automatiquement à partir des paiements reçus. Il sert de justificatif du calcul de la commission ; ce n'est pas une facture.\n";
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
    if (!izr_ventes_ouvertes()) {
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
                if (!$essai) {
                    // Écrit après CHAQUE envoi : un passage interrompu (délai dépassé) ne renvoie pas deux fois le même relevé.
                    $etat[$cle] = $faits;
                    @file_put_contents($fichier, json_encode($etat), LOCK_EX);
                }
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
