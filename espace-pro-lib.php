<?php
/**
 * Espace pro — comptes des maisons mères et des magasins.
 *
 * Les comptes sont rangés dans un fichier placé AU-DESSUS du dossier du site (jamais servi, jamais
 * versionné) : espace-pro-comptes.json. Il ne contient que des empreintes bcrypt : un mot de passe
 * généré est affiché une seule fois à l'administrateur, puis il n'existe plus nulle part en clair.
 */
declare(strict_types=1);
if (!defined('IZR_PRO')) { http_response_code(404); exit; }

const IZR_FUSEAU_DAFFICHAGE = 'Europe/Paris'; // les dates de la console sont lues par l'équipe IzenRide, en France

function izr_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function izr_annuaire(): array
{
    static $a = null;
    if ($a === null) {
        $a = require __DIR__ . '/espace-pro-annuaire.php';
    }
    return $a;
}

function izr_fichier_vendeurs(): string
{
    return dirname(__DIR__) . '/espace-pro-vendeurs.json';
}

/** Les vendeurs agréés, ajoutés depuis la console : identifiant => ['type' => 'vendeur', 'nom', 'email', …]. */
function izr_vendeurs_lire(): array
{
    $brut = @file_get_contents(izr_fichier_vendeurs());
    $d = is_string($brut) ? json_decode($brut, true) : null;
    $vendeurs = [];
    foreach (is_array($d) ? $d : [] as $id => $v) {
        if (is_string($id) && preg_match('/^vendeur-[a-z0-9-]{1,60}$/', $id) && is_array($v)) {
            $vendeurs[$id] = ['type' => 'vendeur', 'enseigne' => '', 'dept' => '', 'nom' => (string) ($v['nom'] ?? $id), 'email' => (string) ($v['email'] ?? ''), 'cree' => (int) ($v['cree'] ?? 0)];
        }
    }
    return $vendeurs;
}

function izr_vendeurs_modifier(callable $modifier): bool
{
    $fichier = izr_fichier_vendeurs();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return false;
    }
    try {
        $brut = @file_get_contents($fichier);
        $vendeurs = is_string($brut) ? json_decode($brut, true) : [];
        $vendeurs = is_array($vendeurs) ? $vendeurs : [];
        $modifier($vendeurs);
        $json = json_encode($vendeurs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($fichier . '.tmp', $json) === false) {
            return false;
        }
        @chmod($fichier . '.tmp', 0600);
        return @rename($fichier . '.tmp', $fichier);
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Tous les comptes qui peuvent se connecter : maisons mères et magasins (annuaire fixe), puis vendeurs. */
function izr_repertoire(): array
{
    return izr_annuaire() + izr_vendeurs_lire();
}

function izr_fichier_comptes(): string
{
    return dirname(__DIR__) . '/espace-pro-comptes.json';
}

function izr_comptes_lire(): array
{
    $brut = @file_get_contents(izr_fichier_comptes());
    $d = is_string($brut) ? json_decode($brut, true) : null;
    return is_array($d) ? $d : [];
}

/** Lit, modifie et réécrit le fichier des comptes sous verrou. Rend false si l'écriture échoue. */
function izr_comptes_modifier(callable $modifier): bool
{
    $fichier = izr_fichier_comptes();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return false;
    }
    try {
        $comptes = izr_comptes_lire();
        $modifier($comptes);
        $tmp = $fichier . '.tmp';
        $json = json_encode($comptes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($tmp, $json) === false) {
            return false;
        }
        @chmod($tmp, 0600);
        return @rename($tmp, $fichier);
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Douze caractères sans ambiguïté (ni 0/o, ni 1/l/i), en trois groupes faciles à recopier. */
function izr_mot_de_passe(): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $s = '';
    for ($i = 0; $i < 12; $i++) {
        $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        if ($i === 3 || $i === 7) {
            $s .= '-';
        }
    }
    return $s;
}

function izr_empreinte_session(string $id, array $compte): string
{
    return hash('sha256', $id . '|' . ($compte['empreinte'] ?? ''));
}

/** Vérifie un identifiant de maison mère ou de magasin. Rend l'identifiant, ou null. */
function izr_verifier_partenaire(string $identifiant, string $motDePasse): ?string
{
    $comptes = izr_comptes_lire();
    $repertoire = izr_repertoire();
    if (str_contains($identifiant, '@')) { // un vendeur peut se connecter avec son adresse e-mail
        foreach ($repertoire as $i => $a) {
            if (($a['type'] ?? '') === 'vendeur' && ($a['email'] ?? '') !== '' && hash_equals(strtolower($a['email']), $identifiant)) {
                $identifiant = $i;
                break;
            }
        }
    }
    $c = isset($repertoire[$identifiant]) ? ($comptes[$identifiant] ?? null) : null;
    // Une empreinte factice garde le même temps de réponse quand le compte n'existe pas.
    $empreinte = is_array($c) && !empty($c['empreinte']) ? (string) $c['empreinte'] : '$2y$10$gWugiSut7..4F5p3wnNCjeOFqAb6LnKMEundO3U1NlV5MbuVhBRrm';
    $ok = password_verify($motDePasse, $empreinte);
    if (!$ok || !is_array($c) || empty($c['empreinte']) || empty($c['actif'])) {
        return null;
    }
    izr_comptes_modifier(function (array &$tous) use ($identifiant): void {
        if (isset($tous[$identifiant])) {
            $tous[$identifiant]['derniere_connexion'] = time();
        }
    });
    return $identifiant;
}

function izr_fichier_admin(): string
{
    return dirname(__DIR__) . '/espace-pro-admin.json';
}

function izr_admin_enregistrer(string $empreinte): bool
{
    $tmp = izr_fichier_admin() . '.tmp';
    if (@file_put_contents($tmp, json_encode(['empreinte' => $empreinte, 'change' => time()]), LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, izr_fichier_admin());
}

/** L'adresse privée du centre de commandement, posée par l'administrateur. Ce dépôt est public : elle ne s'y écrit jamais. */
function izr_fichier_commandement(): string
{
    return dirname(__DIR__) . '/espace-pro-commandement.txt';
}

/** Rend l'adresse au propre, ou '' : l'onglet ne mène qu'à une page privée d'un sous-domaine d'izenride.fr. */
function izr_commandement_adresse(string $saisie): string
{
    $adresse = 'https://' . preg_replace('#^https://#i', '', trim($saisie));
    return preg_match('#^https://[a-z0-9-]+\.izenride\.fr/(?:-?[a-z0-9]){16,64}$#Di', $adresse) ? $adresse : '';
}

function izr_commandement_lire(): string
{
    return izr_commandement_adresse((string) @file_get_contents(izr_fichier_commandement()));
}

function izr_commandement_enregistrer(string $adresse): bool
{
    $tmp = izr_fichier_commandement() . '.tmp';
    if (@file_put_contents($tmp, $adresse, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, izr_fichier_commandement());
}

const IZR_BILLET_DUREE = 60; // secondes : le temps d'une redirection

function izr_fichier_billets(): string
{
    return dirname(__DIR__) . '/espace-pro-billets.json';
}

/** Les billets encore valables : empreinte => échéance. */
function izr_billets_lire(): array
{
    $d = json_decode((string) @file_get_contents(izr_fichier_billets()), true);
    return array_filter(is_array($d) ? $d : [], static fn ($fin): bool => is_int($fin) && $fin >= time());
}

/** Lit, modifie et réécrit le fichier des billets sous verrou. Rend false si l'écriture échoue. */
function izr_billets_modifier(callable $modifier): bool
{
    $fichier = izr_fichier_billets();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return false;
    }
    try {
        $billets = izr_billets_lire();
        $modifier($billets);
        if (@file_put_contents($fichier . '.tmp', json_encode($billets)) === false) {
            return false;
        }
        @chmod($fichier . '.tmp', 0600);
        return @rename($fichier . '.tmp', $fichier);
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Un billet neuf, ou '' si l'hébergement refuse de l'écrire. Seule son empreinte est gardée. */
function izr_billet_creer(): string
{
    $billet = bin2hex(random_bytes(32));
    $ecrit = izr_billets_modifier(static function (array &$billets) use ($billet): void {
        $billets[hash('sha256', $billet)] = time() + IZR_BILLET_DUREE;
    });
    return $ecrit ? $billet : '';
}

/** Vrai une seule fois par billet, et dans la minute. */
function izr_billet_prendre(string $billet): bool
{
    $empreinte = hash('sha256', $billet);
    if (!isset(izr_billets_lire()[$empreinte])) {
        return false; // un inconnu ne fait rien écrire
    }
    $bon = false;
    $ecrit = izr_billets_modifier(static function (array &$billets) use ($empreinte, &$bon): void {
        $bon = isset($billets[$empreinte]);
        unset($billets[$empreinte]);
    });
    return $ecrit && $bon;
}

/**
 * Où mène l'onglet : l'adresse privée, et un billet qui dit au centre de commandement que l'administrateur du site vient
 * de cliquer. Il nous le rend aussitôt (espace-pro-billet.php). '' tant que l'onglet n'est pas relié.
 */
function izr_commandement_entree(): string
{
    $adresse = izr_commandement_lire();
    $billet = $adresse === '' ? '' : izr_billet_creer();
    return $billet === '' ? $adresse : $adresse . '?billet=' . $billet;
}

function izr_fichier_scans(): string
{
    return dirname(__DIR__) . '/espace-pro-scans.json';
}

/** Compte un scan pour ce magasin, au jour courant (heure française). Format : {"2027-01-01": {"maxxess-nice": 3}}. */
function izr_scan_noter(string $id): void
{
    $fichier = izr_fichier_scans();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return;
    }
    try {
        $brut = @file_get_contents($fichier);
        $scans = is_string($brut) ? json_decode($brut, true) : null;
        if (!is_array($scans)) {
            if (is_string($brut) && $brut !== '') {
                return; // fichier illisible : on ne l'écrase pas
            }
            $scans = [];
        }
        $jour = (new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE)))->format('Y-m-d');
        $scans[$jour][$id] = (int) ($scans[$jour][$id] ?? 0) + 1;
        $json = json_encode($scans);
        if ($json !== false && @file_put_contents($fichier . '.tmp', $json) !== false) {
            @chmod($fichier . '.tmp', 0600);
            @rename($fichier . '.tmp', $fichier);
        }
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Les scans des 30 derniers jours, aujourd'hui en dernier : ['jours' => [dates], 'scans' => [id => [30 nombres]]]. */
function izr_scans_30_jours(?array $ids = null, ?array $portee = null): array
{
    $permis = $ids === null ? null : array_flip($ids);
    $brut = @file_get_contents(izr_fichier_scans());
    $scans = is_string($brut) ? json_decode($brut, true) : null;
    $scans = is_array($scans) ? $scans : [];
    $aujourdhui = new DateTimeImmutable('today', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $jours = [];
    $parMagasin = [];
    for ($i = 0; $i < 30; $i++) {
        $jour = $aujourdhui->modify('-' . (29 - $i) . ' days')->format('Y-m-d');
        $jours[] = $jour;
        foreach (($scans[$jour] ?? []) as $id => $n) {
            if ($permis !== null && !isset($permis[$id])) {
                continue; // un compte partenaire ne reçoit que ses propres magasins
            }
            if (!isset($parMagasin[$id])) {
                $parMagasin[$id] = array_fill(0, 30, 0);
            }
            $parMagasin[$id][$i] = (int) $n;
        }
    }
    return ['jours' => $jours, 'scans' => $parMagasin, 'portee' => $portee];
}

/**
 * Scans des $n dernières semaines complètes (lundi-dimanche, heure française), la plus récente en dernier.
 * Rend ['etiquettes' => ['S50', …], 'debut' => DateTimeImmutable, 'fin' => DateTimeImmutable,
 *       'parMagasin' => [id => [$n nombres]], 'depuisLeDebut' => [id => total]].
 */
function izr_scans_semaines(array $ids, int $n = 12): array
{
    $brut = @file_get_contents(izr_fichier_scans());
    $scans = is_string($brut) ? json_decode($brut, true) : null;
    $scans = is_array($scans) ? $scans : [];
    $permis = array_flip($ids);
    $lundi = (new DateTimeImmutable('today', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE)))->modify('monday this week');
    $premier = $lundi->modify('-' . $n . ' weeks');
    $parMagasin = array_fill_keys($ids, array_fill(0, $n, 0));
    $total = array_fill_keys($ids, 0);
    foreach ($scans as $jour => $parId) {
        if (!is_array($parId) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $jour)) {
            continue;
        }
        $d = new DateTimeImmutable($jour, new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
        $rang = $d >= $premier && $d < $lundi ? intdiv((int) $premier->diff($d)->days, 7) : null;
        foreach ($parId as $id => $v) {
            if (!isset($permis[$id])) {
                continue;
            }
            $total[$id] += (int) $v;
            if ($rang !== null && $rang < $n) {
                $parMagasin[$id][$rang] += (int) $v;
            }
        }
    }
    $etiquettes = [];
    for ($i = 0; $i < $n; $i++) {
        $etiquettes[] = 'S' . $premier->modify('+' . $i . ' weeks')->format('W');
    }
    return ['etiquettes' => $etiquettes, 'debut' => $lundi->modify('-4 weeks'), 'fin' => $lundi->modify('-1 day'), 'parMagasin' => $parMagasin, 'depuisLeDebut' => $total];
}

/** Le tableau de bord d'une maison mère ou d'un magasin : uniquement des chiffres réels (les scans de ses QR codes). */
function izr_tableau_de_bord_afficher(string $id, array $a): void
{
    $ids = izr_magasins_du_compte($id);
    $annuaire = izr_annuaire();
    $s = izr_scans_semaines($ids);
    $n = fn (int $v): string => number_format($v, 0, ',', "\u{202F}");
    $serie = array_fill(0, 12, 0);
    $quatre = [];
    $precedent = [];
    foreach ($ids as $i) {
        foreach ($s['parMagasin'][$i] as $k => $v) {
            $serie[$k] += $v;
        }
        $quatre[$i] = array_sum(array_slice($s['parMagasin'][$i], 8, 4));
        $precedent[$i] = array_sum(array_slice($s['parMagasin'][$i], 4, 4));
    }
    $t4 = array_sum($quatre);
    $tp = array_sum($precedent);
    $total = array_sum($s['depuisLeDebut']);
    $estMagasin = $a['type'] === 'magasin';
    $delta = $tp > 0 ? ($t4 >= $tp ? '▲ +' : '▼ −') . number_format(abs($t4 - $tp) / $tp * 100, 0, ',', '') . ' %' : '';
    $carte = 'background: var(--deck); border: 1px solid var(--line); border-radius: 16px; padding: 20px';
    $etq = 'font-family: var(--display); font-weight: 600; font-size: 13px; letter-spacing: .14em; text-transform: uppercase; color: var(--mute)';
    $tuile = fn (string $titre, string $valeur, string $legende): string => '<div style="' . $carte . '; display: flex; flex-direction: column; gap: 6px"><div style="' . $etq . '">' . $titre
        . '</div><div style="font-size: 34px; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums">' . $valeur . '</div><div style="font-size: 14px; color: var(--mute)">' . $legende . '</div></div>';

    echo '<div><span class="kicker">Espace pro' . ($estMagasin ? ' · magasin' : ' · ' . count($ids) . ' magasins') . '</span>'
        . '<h1 style="margin: 4px 0 0; font-size: 40px; line-height: 1.05; font-weight: 700; letter-spacing: -.02em">' . izr_h($estMagasin ? $a['nom'] : $a['enseigne']) . '</h1>'
        . '<p style="margin: 8px 0 0; color: var(--mute)">Scans de ' . ($estMagasin ? 'votre QR code' : 'vos QR codes') . ' sur les 4 dernières semaines complètes, du ' . $s['debut']->format('d/m/Y') . ' au ' . $s['fin']->format('d/m/Y') . '.</p></div>';

    echo '<section aria-label="Chiffres clés" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 16px">'
        . $tuile('Scans du QR, 4 semaines', $n($t4), $delta !== '' ? '<span style="color: var(--trail); font-weight: 600">' . $delta . '</span> vs 4 sem. précédentes' : ($tp === 0 && $t4 === 0 ? 'Aucun scan sur la période' : 'Pas de période précédente à comparer'))
        . $tuile('Scans depuis le début', $n($total), 'Tous vos QR codes confondus')
        . ($estMagasin
            ? $tuile('Semaine la plus forte', $n(max($serie)), 'sur les 12 dernières semaines')
            : $tuile('Magasins actifs', $n(count(array_filter($quatre))) . ' sur ' . count($ids), 'avec au moins un scan sur 4 semaines'))
        . '</section>';

    $mesures = ['scans' => ['nom' => 'Scans', 'titre' => 'Scans du QR par semaine', 'unite' => 'scans', 'valeurs' => $serie, 'max' => max(4, (int) (ceil(max($serie) / 4) * 4))]];
    $json = fn ($v): string => izr_h((string) json_encode($v, JSON_UNESCAPED_UNICODE));
    echo '<div style="display: flex; flex-wrap: wrap; gap: 24px; align-items: flex-start"><div style="flex: 999 1 620px; min-width: 0; display: flex; flex-direction: column; gap: 24px">'
        . '<section style="' . $carte . '; padding: 24px"><div class="tb-graph" data-mesures="' . $json($mesures) . '" data-semaines="' . $json($s['etiquettes']) . '"><noscript><p>Ce graphique a besoin de JavaScript.</p></noscript></div>'
        . '<p style="margin: 10px 0 0; font-size: 13px; color: var(--mute)">Semaines complètes, du lundi au dimanche. Survolez une barre, ou parcourez-les au clavier, pour lire sa valeur.</p></section>';

    if (!$estMagasin) {
        uasort($quatre, fn ($x, $y) => $y <=> $x);
        $lignes = '';
        foreach (array_keys($quatre) as $i) {
            $lignes .= '<tr><th scope="row" style="text-align: left; font-weight: 600">' . izr_h($annuaire[$i]['nom']) . '</th><td style="text-align: right">' . izr_h($annuaire[$i]['dept']) . '</td><td style="text-align: right">' . $n($quatre[$i])
                . '</td><td style="text-align: right">' . $n($precedent[$i]) . '</td><td style="text-align: right">' . $n($s['depuisLeDebut'][$i]) . '</td></tr>';
        }
        echo '<section style="' . $carte . '; padding: 24px"><h2 style="margin: 0; font-size: 20px; font-weight: 600">Classement de vos magasins</h2><p style="margin: 4px 0 0; font-size: 14px; color: var(--mute)">Par scans sur les 4 dernières semaines.</p>'
            . '<div style="overflow: auto; max-height: 560px; margin-top: 12px"><table class="t" style="min-width: 560px"><thead><tr><th scope="col" style="width: 40%; text-align: left">Magasin</th><th scope="col" style="width: 12%; text-align: right">Dép.</th><th scope="col" style="width: 16%; text-align: right">4 semaines</th><th scope="col" style="width: 16%; text-align: right">4 précédentes</th><th scope="col" style="width: 16%; text-align: right">Depuis le début</th></tr></thead><tbody>'
            . $lignes . '</tbody><tfoot><tr><th scope="row" style="text-align: left">Total, ' . count($ids) . ' magasins</th><td><br></td><td style="text-align: right">' . $n($t4) . '</td><td style="text-align: right">' . $n($tp) . '</td><td style="text-align: right">' . $n($total) . '</td></tr></tfoot></table></div></section>';
    }
    echo '</div><aside style="flex: 1 1 320px; min-width: 0; display: flex; flex-direction: column; gap: 24px">';
    if ($estMagasin) {
        echo '<section style="' . $carte . '; padding: 24px"><h2 style="margin: 0; font-size: 20px; font-weight: 600">Le QR code du magasin</h2>'
            . '<img src="/assets/qr/2027/' . izr_h($id) . '.png" width="320" height="320" alt="QR code de ' . izr_h($a['nom']) . '" style="display: block; width: 100%; max-width: 320px; height: auto; margin-top: 14px; border-radius: 12px">'
            . '<p style="margin: 10px 0 0; font-size: 14px; color: var(--mute)">Valable du 1er janvier au 31 décembre 2027.</p>'
            . '<div style="display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px"><a class="btn btn-ghost" href="/assets/qr/2027/' . izr_h($id) . '.png" download="qr-code-2027-' . izr_h($id) . '.png">Télécharger en PNG</a><a class="btn btn-ghost" href="/assets/qr/2027/' . izr_h($id) . '.svg" download="qr-code-2027-' . izr_h($id) . '.svg">Télécharger en SVG</a></div></section>';
    }
    echo '<section style="' . $carte . '; padding: 24px"><h2 style="margin: 0; font-size: 20px; font-weight: 600">Bientôt dans votre espace</h2>'
        . '<p style="margin: 8px 0 0; color: var(--mute)">Les inscriptions et les ventes issues de ' . ($estMagasin ? 'votre QR code' : 'vos QR codes') . ' s\'afficheront ici dès qu\'elles seront reliées à l\'application. Aujourd\'hui, seuls les scans sont comptés.</p></section>'
        . '<section style="' . $carte . '; padding: 24px"><h2 style="margin: 0; font-size: 20px; font-weight: 600">Une question</h2><p style="margin: 8px 0 0; color: var(--mute)">Écrivez-nous à <a href="mailto:support@izenride.com">support@izenride.com</a>.</p></section>'
        . '</aside></div>';
}

/** Les magasins dont ce compte peut voir les chiffres : le sien, ou ceux de son enseigne pour une maison mère. */
function izr_magasins_du_compte(string $id): array
{
    $a = izr_annuaire()[$id] ?? null;
    if ($a === null) {
        return [];
    }
    if ($a['type'] === 'magasin') {
        return [$id];
    }
    $ids = [];
    foreach (izr_annuaire() as $i => $m) {
        if ($m['type'] === 'magasin' && $m['enseigne'] === $a['enseigne']) {
            $ids[] = $i;
        }
    }
    return $ids;
}

/** Total des scans enregistrés pour ces magasins, toutes dates confondues. */
function izr_scans_total(array $ids): int
{
    $brut = @file_get_contents(izr_fichier_scans());
    $scans = is_string($brut) ? json_decode($brut, true) : null;
    $n = 0;
    foreach (is_array($scans) ? $scans : [] as $jour) {
        foreach ($ids as $id) {
            $n += (int) ($jour[$id] ?? 0);
        }
    }
    return $n;
}

function izr_ligne(string $s, int $max): string
{
    return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? ''), 0, $max);
}

/** Le magasin (ou la maison mère) confirme ses coordonnées et valide son compte. Rend un message d'erreur, ou ''. */
function izr_valider_compte(string $id, array $post): string
{
    // Une validation ne se rejoue pas : sinon un compte connecté changerait son adresse et ferait
    // repartir l'e-mail d'informations autant de fois qu'il le veut.
    if (!empty(izr_comptes_lire()[$id]['valide'])) {
        return 'Ce compte est déjà validé. Pour modifier vos coordonnées, écrivez à support@izenride.com.';
    }
    $email = strtolower(izr_ligne((string) ($post['contact_email'] ?? ''), 160));
    $nom = izr_ligne((string) ($post['contact_nom'] ?? ''), 80);
    $tel = izr_ligne((string) ($post['contact_telephone'] ?? ''), 30);
    if ($nom === '') {
        return 'Indiquez le nom de la personne à contacter.';
    }
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return 'Cette adresse e-mail n\'est pas valide.';
    }
    if ($tel !== '' && !preg_match('/^[0-9 +().-]{6,30}$/', $tel)) {
        return 'Ce numéro de téléphone n\'est pas valide.';
    }
    if (($post['confirmation'] ?? '') !== 'oui') {
        return 'Cochez la case de confirmation pour valider votre compte.';
    }
    $ok = izr_comptes_modifier(function (array &$tous) use ($id, $email, $nom, $tel): void {
        if (isset($tous[$id])) {
            $tous[$id]['contact'] = ['email' => $email, 'nom' => $nom, 'telephone' => $tel];
            $tous[$id]['valide'] = time();
        }
    });
    return $ok ? '' : 'L\'enregistrement a échoué. Réessayez dans un instant.';
}

/** Envoie un e-mail en texte, avec d'éventuelles pièces jointes [['nom' => …, 'type' => …, 'contenu' => …]]. */
function izr_courriel(string $a, string $objet, string $texte, array $pieces = []): bool
{
    $limite = 'izr-' . bin2hex(random_bytes(12));
    $corps = '--' . $limite . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($texte));
    foreach ($pieces as $p) {
        $corps .= '--' . $limite . "\r\nContent-Type: " . $p['type'] . '; name="' . $p['nom'] . "\"\r\nContent-Transfer-Encoding: base64\r\n"
            . 'Content-Disposition: attachment; filename="' . $p['nom'] . "\"\r\n\r\n" . chunk_split(base64_encode($p['contenu']));
    }
    $corps .= '--' . $limite . "--\r\n";
    // Expéditeur sur izenride.fr (domaine rattaché à l'hébergement) : le relais d'OVH refuse support@izenride.com
    // (« From header domain does not align with authenticated domain », 2026-12-10). Les réponses vont au support.
    $entetes = "From: IzenRide <site@izenride.fr>\r\nReply-To: support@izenride.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"" . $limite . '"';
    return @mail($a, mb_encode_mimeheader($objet, 'UTF-8', 'B', "\r\n"), $corps, $entetes);
}

/** Envoie au compte validé ses accès, son QR code, le mode d'emploi et ses chiffres. Rend un message d'erreur, ou ''. */
function izr_envoyer_informations(string $id): string
{
    $a = izr_annuaire()[$id] ?? null;
    $c = izr_comptes_lire()[$id] ?? null;
    $email = is_array($c) ? (string) ($c['contact']['email'] ?? '') : '';
    if ($a === null || empty($c['valide']) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return 'Ce compte n\'a pas encore été validé : il n\'y a pas d\'adresse à laquelle écrire.';
    }
    $estMagasin = $a['type'] === 'magasin';
    $nomCourt = $estMagasin ? $a['nom'] : $a['enseigne'];
    $ids = [$id];
    if (!$estMagasin) {
        $ids = [];
        foreach (izr_annuaire() as $i => $m) {
            if ($m['type'] === 'magasin' && $m['enseigne'] === $a['enseigne']) {
                $ids[] = $i;
            }
        }
    }
    $aujourdhui = (new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE)))->format('d/m/Y');
    $t = 'Bonjour ' . ($c['contact']['nom'] ?? '') . ",\n\n"
        . 'Le compte IzenRide de ' . $nomCourt . " est validé. Voici vos informations.\n\n"
        . "VOS ACCÈS\n"
        . "Espace pro : https://izenride.fr/espace-pro.html\n"
        . 'Identifiant : ' . $id . "\n"
        . 'Mot de passe : celui qui vous a été remis' . ($estMagasin ? ' par votre enseigne' : ' par IzenRide') . ". Il ne figure pas dans cet e-mail.\n\n";
    if ($estMagasin) {
        $t .= "VOTRE QR CODE 2027\n"
            . "Il est joint à cet e-mail et disponible à cette adresse :\n"
            . 'https://izenride.fr/assets/qr/2027/' . $id . ".png\n"
            . "Il est valable du 1er janvier au 31 décembre 2027.\n\n"
            . "MODE D'EMPLOI\n"
            . "1. Imprimez le QR code (10 cm de côté au minimum) et affichez-le à l'accueil ou près de la caisse.\n"
            . "2. Votre client le scanne avec l'appareil photo de son téléphone.\n"
            . "3. Il arrive sur une page IzenRide au nom de votre magasin et télécharge l'application.\n"
            . "Chaque scan est compté pour votre magasin.\n\n"
            . "VOS CHIFFRES\n"
            . 'Scans de votre QR code au ' . $aujourdhui . ' : ' . izr_scans_total($ids) . "\n\n";
    } else {
        $t .= "MODE D'EMPLOI\n"
            . 'Chacun de vos ' . count($ids) . " magasins dispose de son propre QR code, valable du 1er janvier au 31 décembre 2027.\n"
            . "Le magasin l'affiche à l'accueil ou près de la caisse ; le client le scanne avec son téléphone,\n"
            . "arrive sur une page IzenRide au nom du magasin et télécharge l'application.\n"
            . "Chaque scan est compté pour le magasin concerné.\n\n"
            . "VOS CHIFFRES\n"
            . 'Scans des QR codes de vos magasins au ' . $aujourdhui . ' : ' . izr_scans_total($ids) . "\n\n";
    }
    $t .= "Une question ? Écrivez-nous à support@izenride.com.\n\nL'équipe IzenRide\n";

    $pieces = [];
    $image = $estMagasin ? @file_get_contents(__DIR__ . '/assets/qr/2027/' . $id . '.png') : false;
    if (is_string($image)) {
        $pieces[] = ['nom' => 'qr-code-2027-' . $id . '.png', 'type' => 'image/png', 'contenu' => $image];
    }
    if (!izr_courriel($email, 'IzenRide : vos informations partenaire (' . $nomCourt . ')', $t, $pieces)) {
        return 'L\'hébergement a refusé l\'envoi de l\'e-mail à ' . $email . '.';
    }
    izr_comptes_modifier(function (array &$tous) use ($id): void {
        if (isset($tous[$id])) {
            $tous[$id]['envoye'] = time();
        }
    });
    return '';
}

function izr_date(?int $t): string
{
    if (!$t) {
        return '—';
    }
    $d = (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    return $d->format('d/m/Y à H:i');
}

/** Applique une action de la console. Rend ['message' => …, 'erreur' => …, 'generes' => [id => mot de passe]]. */
function izr_console_traiter(array $post): array
{
    $r = ['message' => '', 'erreur' => '', 'generes' => []];
    $action = (string) ($post['action'] ?? '');

    if ($action === 'vendeur_ajouter') {
        $nom = izr_ligne((string) ($post['vendeur_nom'] ?? ''), 80);
        $email = strtolower(izr_ligne((string) ($post['vendeur_email'] ?? ''), 160));
        if ($nom === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $r['erreur'] = 'Indiquez le nom du vendeur et une adresse e-mail valide.';
            return $r;
        }
        $existants = izr_vendeurs_lire();
        foreach ($existants as $v) {
            if ($v['email'] === $email) {
                $r['erreur'] = 'Un vendeur utilise déjà cette adresse e-mail.';
                return $r;
            }
        }
        $base = 'vendeur-' . (trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(strtr($nom, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'É' => 'e', 'È' => 'e', 'À' => 'a', 'Ç' => 'c']))) ?? '', '-') ?: 'sans-nom');
        $base = substr($base, 0, 60);
        $id = $base;
        for ($n = 2; isset($existants[$id]); $n++) {
            $id = substr($base, 0, 56) . '-' . $n;
        }
        $clair = izr_mot_de_passe();
        $empreinte = password_hash($clair, PASSWORD_BCRYPT);
        $ok = izr_vendeurs_modifier(function (array &$tous) use ($id, $nom, $email): void {
            $tous[$id] = ['nom' => $nom, 'email' => $email, 'cree' => time()];
        }) && izr_comptes_modifier(function (array &$tous) use ($id, $empreinte): void {
            $tous[$id] = ['actif' => true, 'derniere_connexion' => null, 'empreinte' => $empreinte, 'genere' => time()];
        });
        if (!$ok) {
            $r['erreur'] = 'Le compte du vendeur n\'a pas pu être enregistré sur l\'hébergement.';
            return $r;
        }
        $r['generes'][$id] = $clair;
        return $r;
    }
    if ($action === 'vendeur_retirer') {
        $id = (string) ($post['compte'] ?? '');
        $vendeurs = izr_vendeurs_lire();
        if (!isset($vendeurs[$id])) {
            $r['erreur'] = 'Vendeur inconnu.';
            return $r;
        }
        $ok = izr_comptes_modifier(function (array &$tous) use ($id): void {
            unset($tous[$id]);
        }) && izr_vendeurs_modifier(function (array &$tous) use ($id): void {
            unset($tous[$id]);
        });
        $r[$ok ? 'message' : 'erreur'] = $ok ? $vendeurs[$id]['nom'] . ' : vendeur retiré, son accès est fermé.' : 'Le fichier des vendeurs n\'a pas pu être écrit sur l\'hébergement.';
        return $r;
    }

    $annuaire = izr_repertoire();
    $id = (string) ($post['compte'] ?? '');
    $cibles = [];

    if ($action === 'generer' && isset($annuaire[$id])) {
        $cibles = [$id];
    } elseif ($action === 'generer_manquants') {
        $enseigne = (string) ($post['enseigne'] ?? '');
        $comptes = izr_comptes_lire();
        foreach ($annuaire as $i => $a) {
            if ($a['enseigne'] === $enseigne && $a['type'] === 'magasin' && empty($comptes[$i]['empreinte'])) {
                $cibles[] = $i;
            }
        }
        if (!$cibles) {
            $r['message'] = 'Tous les magasins de cette enseigne ont déjà un mot de passe.';
            return $r;
        }
    }

    if ($cibles) {
        @set_time_limit(120);
        $nouveaux = [];
        foreach ($cibles as $i) {
            $clair = izr_mot_de_passe();
            $nouveaux[$i] = ['clair' => $clair, 'empreinte' => password_hash($clair, PASSWORD_BCRYPT)];
        }
        $ok = izr_comptes_modifier(function (array &$tous) use ($nouveaux): void {
            foreach ($nouveaux as $i => $n) {
                $tous[$i] = array_merge(['actif' => true, 'derniere_connexion' => null], $tous[$i] ?? [], [
                    'empreinte' => $n['empreinte'],
                    'genere' => time(),
                ]);
            }
        });
        if (!$ok) {
            $r['erreur'] = 'Le fichier des comptes n\'a pas pu être écrit sur l\'hébergement. Aucun mot de passe n\'a été changé.';
            return $r;
        }
        foreach ($nouveaux as $i => $n) {
            $r['generes'][$i] = $n['clair'];
        }
        return $r;
    }

    if (($action === 'suspendre' || $action === 'reactiver') && isset($annuaire[$id])) {
        $actif = $action === 'reactiver';
        $ok = izr_comptes_modifier(function (array &$tous) use ($id, $actif): void {
            if (isset($tous[$id])) {
                $tous[$id]['actif'] = $actif;
            }
        });
        if (!$ok) {
            $r['erreur'] = 'Le fichier des comptes n\'a pas pu être écrit sur l\'hébergement.';
        } else {
            $r['message'] = $annuaire[$id]['nom'] . ($actif ? ' : compte réactivé.' : ' : compte suspendu. La connexion est refusée et la session en cours est fermée.');
        }
        return $r;
    }

    if ($action === 'reinitialiser' && isset($annuaire[$id])) {
        $ok = izr_comptes_modifier(function (array &$tous) use ($id): void {
            unset($tous[$id]);
        });
        $r[$ok ? 'message' : 'erreur'] = $ok
            ? $annuaire[$id]['nom'] . ' : compte remis à zéro (mot de passe, validation et coordonnées effacés).'
            : 'Le fichier des comptes n\'a pas pu être écrit sur l\'hébergement.';
        return $r;
    }

    if ($action === 'envoyer' && isset($annuaire[$id])) {
        $erreur = izr_envoyer_informations($id);
        if ($erreur !== '') {
            $r['erreur'] = $erreur;
        } else {
            $r['message'] = $annuaire[$id]['nom'] . ' : informations envoyées à ' . (izr_comptes_lire()[$id]['contact']['email'] ?? '') . '.';
        }
        return $r;
    }

    $r['erreur'] = 'Action inconnue.';
    return $r;
}

function izr_console_ligne(string $id, array $a, array $c, string $jeton, string $retour): string
{
    $aMdp = !empty($c['empreinte']);
    $actif = $aMdp && !empty($c['actif']);
    $valide = !empty($c['valide']);
    $etat = !$aMdp ? ['Sans mot de passe', 'pc-gris'] : (!$actif ? ['Suspendu', 'pc-suspendu'] : ($valide ? ['Validé', 'pc-actif'] : ['En attente de validation', 'pc-attente']));
    $champs = '<input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="compte" value="' . izr_h($id) . '">';
    $form = '<form method="post" action="' . $retour . '">' . $champs;
    if (!$aMdp) {
        $actions = $form . '<button class="pc-btn pc-btn-fort" name="action" value="generer">Générer un mot de passe</button></form>';
    } else {
        $actions = '<details class="pc-details"><summary class="pc-btn">Nouveau mot de passe</summary>' . $form
            . '<p>L\'ancien mot de passe cessera de fonctionner tout de suite.</p><button class="pc-btn pc-btn-fort" name="action" value="generer">Confirmer</button></form></details>'
            . $form . '<button class="pc-btn" name="action" value="' . ($actif ? 'suspendre' : 'reactiver') . '">' . ($actif ? 'Suspendre' : 'Réactiver') . '</button></form>'
            . '<details class="pc-details"><summary class="pc-btn">Remettre à zéro</summary>' . $form
            . '<p>Efface le mot de passe, la validation et les coordonnées de ce compte. Les scans sont conservés.</p><button class="pc-btn pc-btn-fort" name="action" value="reinitialiser">Confirmer</button></form></details>';
    }
    if ($valide && $actif) {
        $actions = $form . '<button class="pc-btn pc-btn-fort" name="action" value="envoyer">' . (empty($c['envoye']) ? 'Envoyer les informations' : 'Renvoyer les informations') . '</button></form>' . $actions;
    }
    $contact = $valide
        ? '<span class="pc-date pc-contact"><small>Validé le ' . izr_date($c['valide']) . '</small>' . izr_h(($c['contact']['nom'] ?? '') . ' · ' . ($c['contact']['email'] ?? '') . (($c['contact']['telephone'] ?? '') !== '' ? ' · ' . $c['contact']['telephone'] : ''))
            . '<small>' . (empty($c['envoye']) ? 'Informations pas encore envoyées' : 'Informations envoyées le ' . izr_date($c['envoye'])) . '</small></span>'
        : '<span class="pc-date pc-contact"><small>Validation</small>—</span>';
    if ($a['type'] === 'vendeur') {
        $contact = '<span class="pc-date pc-contact"><small>Adresse e-mail</small>' . izr_h($a['email'] ?? '') . '</span>';
        $actions .= '<details class="pc-details"><summary class="pc-btn">Retirer le vendeur</summary>' . $form
            . '<p>Supprime ce vendeur et ferme son accès. À utiliser si l\'agrément est retiré.</p><button class="pc-btn pc-btn-fort" name="action" value="vendeur_retirer">Confirmer</button></form></details>';
    }
    if ($a['type'] === 'magasin') {
        $actions .= '<a class="pc-btn" href="/assets/qr/2027/' . izr_h($id) . '.svg" download="qr-2027-' . izr_h($id) . '.svg">QR code 2027</a>';
    }
    return '<li><div class="pc-qui"><b>' . izr_h($a['nom']) . '</b><code>' . izr_h($id) . '</code></div>'
        . '<span class="pc-etat ' . $etat[1] . '">' . $etat[0] . '</span>'
        . '<span class="pc-date"><small>Mot de passe généré</small>' . izr_date($c['genere'] ?? null) . '<small>Dernière connexion</small>' . izr_date($c['derniere_connexion'] ?? null) . '</span>'
        . $contact
        . '<div class="pc-actions">' . $actions . '</div></li>';
}

function izr_console_afficher(array $resultat, string $jeton, array $get): void
{
    $annuaire = izr_annuaire();
    $comptes = izr_comptes_lire();
    $enseignes = array_values(array_unique(array_column($annuaire, 'enseigne')));
    $vue = in_array($get['enseigne'] ?? '', $enseignes, true) ? (string) $get['enseigne'] : '';
    $q = trim((string) ($get['q'] ?? ''));
    $retour = 'espace-pro.html?' . izr_h(http_build_query(array_filter(['vue' => 'comptes', 'enseigne' => $vue, 'q' => $q], 'strlen')));

    $n = ['valide' => 0, 'attente' => 0, 'sans' => 0, 'suspendu' => 0];
    foreach ($annuaire as $id => $a) {
        $c = $comptes[$id] ?? [];
        $n[empty($c['empreinte']) ? 'sans' : (empty($c['actif']) ? 'suspendu' : (!empty($c['valide']) ? 'valide' : 'attente'))]++;
    }

    echo '<div class="ps pc"><div class="ps-tete"><div><span class="kicker">Administration IzenRide</span><h1>Comptes</h1>'
        . '<p class="lede">' . count($annuaire) . ' comptes : ' . count($enseignes) . ' maisons mères et ' . (count($annuaire) - count($enseignes)) . ' magasins</p></div></div>';

    if (!is_writable(is_file(izr_fichier_comptes()) ? izr_fichier_comptes() : dirname(izr_fichier_comptes()))) {
        echo '<p class="pro-alerte" role="alert">L\'hébergement refuse l\'écriture du fichier des comptes : aucun mot de passe ne pourra être enregistré.</p>';
    }
    if ($resultat['erreur'] !== '') {
        echo '<p class="pro-alerte" role="alert">' . izr_h($resultat['erreur']) . '</p>';
    }
    if ($resultat['message'] !== '') {
        echo '<p class="ps-note" role="status">' . izr_h($resultat['message']) . '</p>';
    }
    if ($resultat['generes']) {
        $lignes = '';
        $texte = '';
        $annuaire = izr_repertoire();
        foreach ($resultat['generes'] as $id => $clair) {
            $lignes .= '<li><div class="pc-qui"><b>' . izr_h($annuaire[$id]['nom']) . '</b><code>' . izr_h($id) . '</code></div><code class="pc-clair">' . izr_h($clair) . '</code></li>';
            $texte .= $annuaire[$id]['nom'] . ' ; ' . $id . ' ; ' . $clair . "\n";
        }
        echo '<section class="ps-bloc pc-generes" role="status"><div class="ps-titre"><h2>' . (count($resultat['generes']) > 1 ? count($resultat['generes']) . ' mots de passe générés' : 'Mot de passe généré') . '</h2></div>'
            . '<p class="ps-note"><strong>Notez-les maintenant.</strong> Ils ne seront plus jamais affichés : seule leur empreinte est conservée. En cas de perte, il faudra en générer un nouveau.</p>'
            . '<ul class="pc-liste-clair">' . $lignes . '</ul>'
            . '<label class="pc-copie">À copier (magasin ; identifiant ; mot de passe)<textarea readonly rows="' . min(12, count($resultat['generes']) + 1) . '">' . izr_h($texte) . '</textarea></label></section>';
    }

    echo '<div class="ps-tuiles">'
        . '<div class="ps-tuile"><span class="ps-etq">Comptes validés</span><b>' . $n['valide'] . '</b><small>coordonnées confirmées</small></div>'
        . '<div class="ps-tuile"><span class="ps-etq">En attente</span><b>' . $n['attente'] . '</b><small>mot de passe remis, pas encore validé</small></div>'
        . '<div class="ps-tuile"><span class="ps-etq">Sans mot de passe</span><b>' . $n['sans'] . '</b><small>pas encore ouverts</small></div>'
        . '<div class="ps-tuile"><span class="ps-etq">Suspendus</span><b>' . $n['suspendu'] . '</b><small>connexion refusée</small></div></div>';

    echo '<section class="ps-bloc"><div class="ps-titre"><h2>Maisons mères</h2></div><ul class="pc-table">';
    foreach ($annuaire as $id => $a) {
        if ($a['type'] === 'enseigne') {
            echo izr_console_ligne($id, $a, $comptes[$id] ?? [], $jeton, $retour);
        }
    }
    echo '</ul></section>';

    $vendeurs = izr_vendeurs_lire();
    echo '<section class="ps-bloc"><div class="ps-titre"><h2>Vendeurs de la marketplace (' . count($vendeurs) . ')</h2></div>'
        . '<form class="pc-recherche pc-ajout" method="post" action="' . $retour . '"><input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="action" value="vendeur_ajouter">'
        . '<label for="pc-vn">Nom du vendeur</label><input id="pc-vn" name="vendeur_nom" type="text" required maxlength="80" placeholder="Nom de la marque ou du magasin">'
        . '<label for="pc-ve">Adresse e-mail du vendeur</label><input id="pc-ve" name="vendeur_email" type="email" required maxlength="160" placeholder="Adresse e-mail">'
        . '<button class="pc-btn pc-btn-fort">Ouvrir un compte vendeur</button></form>'
        . '<p class="ps-note">Ouvrez un compte après avoir accepté une demande d\'agrément. Le mot de passe s\'affiche une seule fois ; le vendeur se connecte avec son adresse e-mail.</p><ul class="pc-table">';
    foreach ($vendeurs as $id => $a) {
        echo izr_console_ligne($id, $a, $comptes[$id] ?? [], $jeton, $retour);
    }
    echo '</ul>' . ($vendeurs ? '' : '<p class="ps-note">Aucun vendeur pour l\'instant.</p>') . '</section>';

    echo '<section class="ps-bloc"><div class="ps-titre"><h2>Magasins</h2>'
        . '<form class="pc-recherche" method="get" action="espace-pro.html" role="search"><input type="hidden" name="vue" value="comptes">'
        . ($vue !== '' ? '<input type="hidden" name="enseigne" value="' . izr_h($vue) . '">' : '')
        . '<label for="pc-q">Rechercher un magasin</label><input id="pc-q" name="q" type="search" value="' . izr_h($q) . '" placeholder="Ville ou département"><button class="pc-btn">Rechercher</button></form></div>';
    echo '<nav class="ps-groupe" aria-label="Enseigne">';
    foreach (array_merge([''], $enseignes) as $e) {
        echo '<a class="ps-choix"' . ($e === $vue ? ' aria-current="page"' : '') . ' href="espace-pro.html?' . izr_h(http_build_query(array_filter(['vue' => 'comptes', 'enseigne' => $e], 'strlen'))) . '">' . ($e === '' ? 'Toutes les enseignes' : izr_h($e)) . '</a>';
    }
    echo '</nav><div class="pc-lots">';
    foreach ($enseignes as $e) {
        if ($vue !== '' && $vue !== $e) {
            continue;
        }
        $manquants = 0;
        foreach ($annuaire as $id => $a) {
            if ($a['enseigne'] === $e && $a['type'] === 'magasin' && empty($comptes[$id]['empreinte'])) {
                $manquants++;
            }
        }
        if ($manquants > 0) {
            echo '<form method="post" action="' . $retour . '"><input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="enseigne" value="' . izr_h($e) . '">'
                . '<button class="pc-btn" name="action" value="generer_manquants">Générer les ' . $manquants . ' mots de passe manquants — ' . izr_h($e) . '</button></form>';
        }
    }
    echo '</div><ul class="pc-table">';
    $motif = mb_strtolower($q);
    $affiches = 0;
    foreach ($annuaire as $id => $a) {
        if ($a['type'] !== 'magasin' || ($vue !== '' && $a['enseigne'] !== $vue)) {
            continue;
        }
        if ($motif !== '' && !str_contains(mb_strtolower($a['dept'] . ' ' . $a['nom'] . ' ' . $id), $motif)) {
            continue;
        }
        echo izr_console_ligne($id, $a, $comptes[$id] ?? [], $jeton, $retour);
        $affiches++;
    }
    echo '</ul>' . ($affiches === 0 ? '<p class="ps-note">Aucun magasin ne correspond à cette recherche.</p>' : '') . '</section></div>';
}
