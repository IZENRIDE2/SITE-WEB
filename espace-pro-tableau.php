<?php
/**
 * Tableaux de bord de l'espace pro : magasin, maison mère, direction IzenRide et vendeur.
 *
 * Tout ce qui s'affiche vient des fichiers du site (scans des QR codes, comptes) : aucune valeur d'exemple.
 * Les inscriptions et les ventes vivent dans l'application et ne sont pas reliées au site.
 * Le cloisonnement se fait ici, côté serveur : un magasin ne reçoit des autres magasins de son enseigne
 * que des agrégats (moyenne, meilleur total, rang), jamais leur nom.
 * Fichier interne : .htaccess répond 404 à cette adresse.
 */
if (!defined('IZR_PRO')) { http_response_code(404); exit; }

const IZR_TB_PERIODES = [7 => '7 jours', 28 => '4 semaines', 84 => '12 semaines', 0 => 'Depuis le début'];
const IZR_TB_MOIS = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
const IZR_TB_JOURS = ['', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
const IZR_TB_QR = ['2026-12-29', '2028-01-01']; // validité des QR codes 2027, cf. qr.php

function izr_tb_periode(array $get): int
{
    $p = (int) ($get['periode'] ?? 28);
    return isset(IZR_TB_PERIODES[$p]) ? $p : 28;
}

function izr_tb_nf(float $v, int $decimales = 0): string
{
    return number_format($v, $decimales, ',', "\u{202F}");
}

function izr_tb_jour(DateTimeImmutable $d, bool $long = false): string
{
    $j = (int) $d->format('j');
    return ($long ? IZR_TB_JOURS[(int) $d->format('N')] . ' ' : '') . ($j === 1 ? '1er' : $j) . ' ' . IZR_TB_MOIS[(int) $d->format('n')];
}

function izr_tb_somme(array $t, int $a, int $b): int
{
    $s = 0;
    for ($i = max($a, 0); $i < $b; $i++) {
        $s += $t[$i] ?? 0;
    }
    return $s;
}

function izr_tb_evolution(int $total, ?int $avant): string
{
    if ($avant === null || $avant === 0) {
        return '';
    }
    $p = (int) round(($total - $avant) / $avant * 100);
    return ($p >= 0 ? '▲ +' : '▼ −') . abs($p) . "\u{00A0}%";
}

function izr_tb_scans(): array
{
    static $scans = null;
    if ($scans === null) {
        $brut = @file_get_contents(izr_fichier_scans());
        $d = is_string($brut) ? json_decode($brut, true) : null;
        $scans = [];
        foreach (is_array($d) ? $d : [] as $jour => $ligne) {
            if (is_string($jour) && preg_match('/^\d{4}-\d\d-\d\d$/', $jour) && is_array($ligne)) {
                $scans[$jour] = $ligne;
            }
        }
        ksort($scans);
    }
    return $scans;
}

/**
 * Les scans de ces magasins, jour par jour, sur un historique qui se termine aujourd'hui (heure française).
 * La période demandée occupe les $n derniers jours ; la période précédente, les $n jours d'avant.
 */
function izr_tb_calcul(array $ids, int $periode): array
{
    $fuseau = new DateTimeZone(IZR_FUSEAU_DAFFICHAGE);
    $auj = new DateTimeImmutable('today', $fuseau);
    $scans = izr_tb_scans();
    $n = $periode;
    if ($periode === 0) {
        $premier = $scans ? new DateTimeImmutable((string) array_key_first($scans), $fuseau) : $auj;
        $n = $premier > $auj ? 1 : max(1, min(731, (int) $premier->diff($auj)->days + 1));
    }
    $h = max(2 * $n, 91);
    $debut = $auj->modify('-' . ($h - 1) . ' days');
    $permis = array_flip($ids);
    $par = [];
    $dernier = [];
    foreach ($ids as $id) {
        $par[$id] = array_fill(0, $h, 0);
    }
    $jours = [];
    for ($i = 0; $i < $h; $i++) {
        $jours[] = $debut->modify('+' . $i . ' days');
    }
    $indice = array_flip(array_map(fn (DateTimeImmutable $d): string => $d->format('Y-m-d'), $jours));
    foreach ($scans as $jour => $ligne) {
        foreach ($ligne as $id => $v) {
            if (!isset($permis[$id]) || (int) $v <= 0) {
                continue;
            }
            if ($jour <= $auj->format('Y-m-d')) {
                $dernier[$id] = $jour; // les jours sont triés : le dernier vu est le plus récent
            }
            if (isset($indice[$jour])) {
                $par[$id][$indice[$jour]] = (int) $v;
            }
        }
    }
    $tous = array_fill(0, $h, 0);
    $totaux = [];
    $avants = [];
    foreach ($par as $id => $serie) {
        foreach ($serie as $i => $v) {
            $tous[$i] += $v;
        }
        $totaux[$id] = izr_tb_somme($serie, $h - $n, $h);
        $avants[$id] = $periode === 0 ? null : izr_tb_somme($serie, $h - 2 * $n, $h - $n);
    }
    return ['periode' => $periode, 'n' => $n, 'h' => $h, 'd' => $h - $n, 'jours' => $jours, 'par' => $par, 'tous' => $tous,
        'totaux' => $totaux, 'avants' => $avants, 'dernier' => $dernier, 'aujourdhui' => $auj,
        'total' => array_sum($totaux), 'avant' => $periode === 0 ? null : (int) array_sum($avants)];
}

/** Les barres du graphique : une par jour jusqu'à 4 semaines, une par semaine au-delà. $series : [nom => série]. */
function izr_tb_barres(array $c, array $series): array
{
    $pas = $c['n'] > 28 ? 7 : 1;
    $nb = (int) ceil($c['n'] / $pas);
    $barres = [];
    for ($b = 0; $b < $nb; $b++) {
        $a = $c['h'] - ($nb - $b) * $pas;
        $de = max($a, $c['d']);
        $valeurs = [];
        foreach ($series as $nom => $serie) {
            $valeurs[$nom] = izr_tb_somme($serie, $de, $a + $pas);
        }
        $etq = $pas === 7 ? izr_tb_jour($c['jours'][$de]) : ($c['n'] <= 7 || $b % 7 === 0 ? izr_tb_jour($c['jours'][$de]) : '');
        if ($pas === 7 && $nb > 13 && $b % (int) ceil($nb / 12) !== 0) {
            $etq = '';
        }
        $barres[] = ['nom' => $pas === 7 ? 'semaine du ' . izr_tb_jour($c['jours'][$de]) : izr_tb_jour($c['jours'][$de], true), 'axe' => $etq, 'v' => $valeurs, 'encours' => $b === $nb - 1];
    }
    return $barres;
}

function izr_tb_fichier_objectifs(): string
{
    return dirname(__DIR__) . '/espace-pro-objectifs.json';
}

function izr_tb_objectif(string $cle): int
{
    $brut = @file_get_contents(izr_tb_fichier_objectifs());
    $d = is_string($brut) ? json_decode($brut, true) : null;
    return is_array($d) ? max(0, (int) ($d[$cle] ?? 0)) : 0;
}

/** Enregistre l'objectif mensuel de scans de ce compte (0 le retire). Rend '' ou un message d'erreur. */
function izr_tb_objectif_enregistrer(string $cle, $saisie): string
{
    $n = filter_var($saisie, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    if ($n === false) {
        return 'Indiquez un objectif en nombre de scans, par exemple 150.';
    }
    $fichier = izr_tb_fichier_objectifs();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return 'L\'objectif n\'a pas pu être enregistré. Réessayez.';
    }
    try {
        $brut = @file_get_contents($fichier);
        $d = is_string($brut) ? json_decode($brut, true) : [];
        $d = is_array($d) ? $d : [];
        if ($n === 0) {
            unset($d[$cle]);
        } else {
            $d[$cle] = $n;
        }
        $json = json_encode($d);
        if ($json === false || @file_put_contents($fichier . '.tmp', $json) === false) {
            return 'L\'objectif n\'a pas pu être enregistré. Réessayez.';
        }
        @chmod($fichier . '.tmp', 0600);
        return @rename($fichier . '.tmp', $fichier) ? '' : 'L\'objectif n\'a pas pu être enregistré. Réessayez.';
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Envoie le fichier tableur (CSV lisible par Excel) des scans de ces magasins sur la période, puis s'arrête. */
function izr_tb_exporter(array $ids, int $periode, string $nomFichier): void
{
    $c = izr_tb_calcul($ids, $periode);
    $annuaire = izr_annuaire();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9-]/', '', $nomFichier) . '-' . $c['aujourdhui']->format('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $f = fopen('php://output', 'w');
    fwrite($f, "\u{FEFF}");
    fputcsv($f, ['Date', 'Enseigne', 'Magasin', 'Département', 'Scans du QR code'], ';');
    for ($i = $c['d']; $i < $c['h']; $i++) {
        foreach ($ids as $id) {
            fputcsv($f, [$c['jours'][$i]->format('d/m/Y'), $annuaire[$id]['enseigne'], $annuaire[$id]['nom'], $annuaire[$id]['dept'], $c['par'][$id][$i]], ';');
        }
    }
    fclose($f);
    exit;
}

/* ───────────────────────────── Morceaux d'affichage ───────────────────────────── */

function izr_tb_lien(int $periode, string $suite = ''): string
{
    return 'espace-pro.html?periode=' . $periode . $suite;
}

function izr_tb_tete(string $kicker, string $titre, array $c, string $ancres): void
{
    $texte = $c['periode'] === 0
        ? 'Depuis le ' . izr_tb_jour($c['jours'][$c['d']]) . ' ' . $c['jours'][$c['d']]->format('Y')
        : 'Du ' . izr_tb_jour($c['jours'][$c['d']]) . ' au ' . izr_tb_jour($c['aujourdhui']) . ' ' . $c['aujourdhui']->format('Y');
    echo '<div class="tb2-tete"><div><div class="tb2-kicker">' . izr_h($kicker) . '</div><h1>' . izr_h($titre) . '</h1><p class="tb2-sous">' . izr_h($texte) . ', aujourd\'hui compris.</p></div>'
        . '<div class="tb2-outils"><nav class="tb2-periodes" aria-label="Période">';
    foreach (IZR_TB_PERIODES as $p => $nom) {
        echo '<a href="' . izr_tb_lien($p) . '"' . ($p === $c['periode'] ? ' aria-current="true"' : '') . '>' . $nom . '</a>';
    }
    echo '</nav><a class="tb2-btn tb2-btn-plein" href="' . izr_tb_lien($c['periode'], '&amp;export=scans') . '">Exporter en tableur</a></div></div>';
    echo $ancres;
}

/** Les magasins de la période restés sans scan depuis 14 jours : [id => jour du dernier scan, ou ''] du plus ancien au plus récent. */
function izr_tb_dormants(array $c): array
{
    $limite = $c['aujourdhui']->modify('-13 days')->format('Y-m-d');
    $dormants = [];
    foreach (array_keys($c['totaux']) as $id) {
        $der = $c['dernier'][$id] ?? '';
        if ($der < $limite) {
            $dormants[$id] = $der;
        }
    }
    asort($dormants);
    return $dormants;
}

/**
 * En haut de chaque tableau de bord : ce qui demande un geste, avant les chiffres. Trois cartes au plus.
 * Chaque carte : [agir (bool), étiquette, titre, texte, lien ou ''] ; textes déjà échappés par l'appelant.
 */
function izr_tb_a_faire(array $cartes): void
{
    echo '<section class="tb2-afaire" aria-label="À faire">';
    foreach ($cartes as [$agir, $etiquette, $titre, $texte, $lien]) {
        $corps = '<span class="tb2-afaire-lab">' . $etiquette . '</span><b>' . $titre . '</b><span class="tb2-afaire-texte">' . $texte . '</span>';
        echo $lien !== ''
            ? '<a class="tb2-afaire-carte' . ($agir ? ' tb2-agir' : '') . '" href="' . $lien . '">' . $corps . '</a>'
            : '<div class="tb2-afaire-carte' . ($agir ? ' tb2-agir' : '') . '">' . $corps . '</div>';
    }
    echo '</section>';
}

function izr_tb_ancres(array $liens): string
{
    $h = '<nav class="tb2-ancres" aria-label="Rubriques du tableau de bord">';
    foreach ($liens as $ancre => $nom) {
        $h .= '<a href="#' . $ancre . '">' . izr_h($nom) . '</a>';
    }
    return $h . '</nav>';
}

function izr_tb_hero(string $etiquette, array $c): string
{
    $evo = izr_tb_evolution($c['total'], $c['avant']);
    $texte = $c['avant'] === null ? 'Total depuis le premier scan enregistré'
        : ($c['avant'] === 0 ? 'Aucun scan sur la période précédente' : 'contre ' . izr_tb_nf($c['avant']) . ' scans sur la période précédente');
    return '<div class="tb2-tuile tb2-hero"><div class="tb2-lab">' . izr_h($etiquette) . '</div><div class="tb2-hero-val"><b>' . izr_tb_nf($c['total']) . '</b>'
        . ($evo !== '' ? '<span>' . $evo . '</span>' : '') . '</div><div class="tb2-sous">' . $texte . '</div></div>';
}

function izr_tb_tuile(string $etiquette, string $valeur, string $sous, string $classe = ''): string
{
    return '<div class="tb2-tuile"><div class="tb2-lab">' . izr_h($etiquette) . '</div><div class="tb2-val ' . $classe . '">' . $valeur . '</div><div class="tb2-sous">' . $sous . '</div></div>';
}

/** Graphique en barres. $series : [nom => couleur] dans l'ordre d'empilement (bas en premier) ; $repere : valeur par barre ou null. */
function izr_tb_graphique(array $c, array $barres, array $couleurs, ?array $reperes, string $legende): void
{
    $max = 1;
    foreach ($barres as $i => $b) {
        $max = max($max, array_sum($b['v']), $reperes[$i] ?? 0);
    }
    $choisie = count($barres) - 1;
    $lecture = function (int $i) use ($barres, $reperes): array {
        $b = $barres[$i];
        $detail = '';
        if (count($b['v']) > 1) {
            $parts = [];
            foreach ($b['v'] as $nom => $v) {
                $parts[] = $nom . ' ' . izr_tb_nf($v);
            }
            $detail = implode(', ', $parts);
        } elseif ($reperes !== null) {
            $detail = 'moyenne de l\'enseigne ' . izr_tb_nf($reperes[$i], 1);
        }
        return [izr_tb_nf(array_sum($b['v'])), $b['nom'] . (!empty($b['encours']) ? ' (en cours)' : ''), $detail];
    };
    [$v0, $n0, $d0] = $lecture($choisie);
    echo '<section class="tb2-carte tb2-graph" id="scans" aria-label="Scans dans le temps"><div class="tb2-carte-tete"><h2>' . ($c['n'] > 28 ? 'Scans par semaine' : 'Scans par jour') . '</h2><div class="tb2-legende">' . $legende . '</div></div>'
        . '<p class="tb2-lecture" aria-live="polite"><b data-tb2="valeur">' . $v0 . '</b> scans · <span data-tb2="nom">' . izr_h($n0) . '</span><span data-tb2="detail">' . ($d0 !== '' ? ' · ' . izr_h($d0) : '') . '</span></p>'
        . '<div class="tb2-barres' . (count($barres) > 14 ? ' tb2-serre' : '') . '">';
    foreach ($barres as $i => $b) {
        [$v, $nom, $detail] = $lecture($i);
        echo '<button type="button" class="tb2-barre' . (!empty($b['encours']) ? ' tb2-encours' : '') . '"' . ($i === $choisie ? ' aria-pressed="true"' : ' aria-pressed="false"') . ' aria-label="' . izr_h($nom . ' : ' . $v . ' scans') . '" title="' . izr_h($nom . ' : ' . $v . ' scans') . '"'
            . ' data-valeur="' . izr_h($v) . '" data-nom="' . izr_h($nom) . '" data-detail="' . izr_h($detail) . '"><span class="tb2-pile">';
        foreach (array_reverse($b['v'], true) as $nomSerie => $val) {
            echo '<span class="tb2-seg ' . $couleurs[$nomSerie] . '" style="height:' . round($val / $max * 96, 2) . '%"></span>';
        }
        echo '</span>';
        if ($reperes !== null) {
            echo '<span class="tb2-repere" style="bottom:' . round($reperes[$i] / $max * 96, 2) . '%"></span>';
        }
        echo '</button>';
    }
    echo '</div><div class="tb2-axe' . (count($barres) > 14 ? ' tb2-serre' : '') . '" aria-hidden="true">';
    foreach ($barres as $b) {
        echo '<span>' . izr_h($b['axe']) . '</span>';
    }
    echo '</div><p class="tb2-note">' . ($c['total'] === 0 ? 'Aucun scan enregistré sur cette période.' : 'Cliquez sur une barre pour lire sa valeur. La dernière, hachurée, est ' . ($c['n'] > 28 ? 'la semaine' : 'la journée') . ' en cours : elle n\'est pas terminée.') . '</p></section>';
}

function izr_tb_legende(string $classe, string $nom): string
{
    return '<span><i class="' . $classe . '" aria-hidden="true"></i>' . izr_h($nom) . '</span>';
}

function izr_tb_semaine(array $c, array $serie, string $titre): void
{
    $sem = array_fill(1, 7, 0);
    for ($i = $c['d']; $i < $c['h']; $i++) {
        $sem[(int) $c['jours'][$i]->format('N')] += $serie[$i];
    }
    $max = max(1, max($sem));
    $fort = array_search(max($sem), $sem, true);
    echo '<section class="tb2-carte" aria-label="Jours de la semaine"><h2>' . $titre . '</h2><div class="tb2-lignes">';
    foreach ($sem as $j => $v) {
        echo '<div class="tb2-ligne"><span>' . ucfirst(IZR_TB_JOURS[$j]) . '</span><span class="tb2-piste" aria-hidden="true"><span class="' . ($j === $fort && $v > 0 ? 'tb2-clair' : 'tb2-bleu') . '" style="width:' . round($v / $max * 100) . '%"></span></span><b>' . izr_tb_nf($v) . '</b></div>';
    }
    $total = array_sum($sem);
    echo '</div><p class="tb2-note">' . ($total > 0 ? 'Le ' . IZR_TB_JOURS[$fort] . ' concentre ' . round($sem[$fort] / $total * 100) . "\u{00A0}% des scans de la période." : 'Les jours les plus actifs apparaîtront ici dès les premiers scans.') . '</p></section>';
}

/** Objectif du mois en cours : $ids pour le réalisé, $cle pour l'objectif enregistré. */
function izr_tb_objectif_bloc(array $ids, string $cle, string $jeton, string $erreur): void
{
    $fuseau = new DateTimeZone(IZR_FUSEAU_DAFFICHAGE);
    $auj = new DateTimeImmutable('today', $fuseau);
    $mois = $auj->format('Y-m-');
    $permis = array_flip($ids);
    $fait = 0;
    foreach (izr_tb_scans() as $jour => $ligne) {
        if (strncmp($jour, $mois, 8) === 0 && $jour <= $auj->format('Y-m-d')) {
            $fait += array_sum(array_intersect_key($ligne, $permis));
        }
    }
    $but = izr_tb_objectif($cle);
    $nomMois = IZR_TB_MOIS[(int) $auj->format('n')];
    $de = in_array($nomMois[0], ['a', 'o'], true) ? 'd\'' : 'de ';
    echo '<section class="tb2-carte" id="objectif" aria-label="Objectif du mois"><h2>Objectif ' . $de . $nomMois . '</h2>';
    if ($erreur !== '') {
        echo '<p class="pro-alerte" role="alert">' . izr_h($erreur) . '</p>';
    }
    if ($but > 0) {
        $proj = (int) round($fait / (int) $auj->format('j') * (int) $auj->format('t'));
        echo '<div class="tb2-objectif"><b>' . izr_tb_nf($fait) . '</b><span>sur ' . izr_tb_nf($but) . ' scans</span></div>'
            . '<div class="tb2-jauge" role="img" aria-label="' . izr_tb_nf($fait) . ' scans sur ' . izr_tb_nf($but) . '"><span style="width:' . min(100, round($fait / $but * 100)) . '%"></span></div>'
            . '<p class="tb2-texte">' . ($fait >= $but ? 'Objectif atteint.' : 'À ce rythme, environ ' . izr_tb_nf($proj) . ' scans à la fin du mois' . ($proj >= $but ? ' : l\'objectif serait atteint.' : ' : il en manquerait ' . izr_tb_nf($but - $proj) . '.')) . '</p>';
    } else {
        echo '<div class="tb2-objectif"><b>' . izr_tb_nf($fait) . '</b><span>scans ce mois-ci</span></div><p class="tb2-texte">Fixez un objectif mensuel de scans pour suivre votre progression.</p>';
    }
    echo '<details class="tb2-details"' . ($erreur !== '' ? ' open' : '') . '><summary>' . ($but > 0 ? 'Modifier l\'objectif' : 'Fixer un objectif') . '</summary>'
        . '<form method="post" action="espace-pro.html#objectif"><input type="hidden" name="jeton" value="' . $jeton . '"><input type="hidden" name="action" value="objectif">'
        . '<label for="tb2-objectif">Scans visés par mois (0 pour retirer l\'objectif)</label><div class="tb2-form-rang"><input id="tb2-objectif" name="objectif" type="number" min="0" max="1000000" step="1" inputmode="numeric" required value="' . ($but > 0 ? $but : '') . '"><button class="tb2-btn tb2-btn-plein" type="submit">Enregistrer</button></div></form></details></section>';
}

function izr_tb_avenir(string $titre, string $texte): void
{
    echo '<section class="tb2-carte tb2-avenir" aria-label="Bientôt"><h2>' . $titre . '</h2><p class="tb2-texte">' . $texte . '</p><p class="tb2-texte">Une question : <a href="mailto:support@izenride.fr">support@izenride.fr</a></p></section>';
}

function izr_tb_carte(array $c, array $ids, array $classes, string $titre, string $legende): void
{
    $carte = require __DIR__ . '/espace-pro-carte.php';
    $annuaire = izr_annuaire();
    $tri = $c['totaux'];
    arsort($tri);
    $max = max(1, (int) reset($tri));
    $tete = array_slice(array_keys(array_filter($tri)), 0, 5);
    echo '<section class="tb2-carte" id="carte" aria-label="Carte de France"><h2>' . $titre . '</h2><div class="tb2-france"><svg viewBox="0 0 600 620" aria-hidden="true"><path d="' . $carte['france'] . '"/></svg>';
    foreach (array_reverse(array_keys($tri)) as $id) { // les plus actifs dessinés en dernier, donc au-dessus
        if (!isset($carte['positions'][$id])) {
            continue;
        }
        $v = $tri[$id];
        $t = $v === 0 ? 7 : round(9 + $v / $max * 15);
        echo '<span class="tb2-point ' . ($v === 0 ? 'tb2-gris' : $classes[$annuaire[$id]['enseigne']]) . (in_array($id, $tete, true) ? ' tb2-tete5' : '') . '" title="' . izr_h($annuaire[$id]['nom'] . ' : ' . izr_tb_nf($v) . ' scans') . '"'
            . ' style="left:' . $carte['positions'][$id][0] . '%;top:' . $carte['positions'][$id][1] . '%;width:' . $t . 'px;height:' . $t . 'px"></span>';
    }
    echo '</div><div class="tb2-legende">' . $legende . izr_tb_legende('tb2-gris', 'Aucun scan') . '</div>'
        . '<p class="tb2-note">La taille d\'un point suit ses scans ; les cinq premiers magasins sont cerclés de blanc. Survolez un point pour lire son nom.</p></section>';
}

/** Adresse d'un support imprimable du magasin : affiche.pdf, qr.pdf ou qr.png (QR code habillé du logo). */
function izr_tb_support(string $id, string $fichier): string
{
    return 'assets/partenaires/2027/' . izr_h($id) . '-' . $fichier . '?v=20261225b';
}

/** Les supports imprimables de ces magasins, repliés : une ligne par magasin. */
function izr_tb_supports(array $ids): void
{
    $annuaire = izr_annuaire();
    echo '<section class="tb2-carte" id="supports" aria-label="QR codes et affiches"><h2>QR codes et affiches des magasins</h2>'
        . '<p class="tb2-texte">Une affiche A4 et un QR code habillé du logo IzenRide par magasin, prêts à imprimer. La seconde page de l\'affiche est la fiche réservée à l\'équipe du magasin.</p>'
        . '<details class="tb2-details"><summary>Afficher les ' . count($ids) . ' magasins</summary><div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col" class="tb2-g">Magasin</th><th scope="col">Affiche</th><th scope="col" colspan="2">QR code avec logo</th></tr></thead><tbody>';
    foreach ($ids as $id) {
        echo '<tr><th scope="row" class="tb2-g">' . izr_h($annuaire[$id]['nom']) . '</th><td><a href="' . izr_tb_support($id, 'affiche.pdf') . '" download>Affiche PDF</a></td>'
            . '<td><a href="' . izr_tb_support($id, 'qr.pdf') . '" download>PDF</a></td><td><a href="' . izr_tb_support($id, 'qr.png') . '" download>Image</a></td></tr>';
    }
    echo '</tbody></table></div></details></section>';
}

/** L'état d'un compte, en un mot, pour la direction et la maison mère. */
function izr_tb_etat_compte(array $cpt): array
{
    if (empty($cpt['empreinte'])) {
        return ['Sans mot de passe', 'tb2-e-sans'];
    }
    if (empty($cpt['actif'])) {
        return ['Suspendu', 'tb2-e-suspendu'];
    }
    return !empty($cpt['valide']) ? ['Validé', 'tb2-e-valide'] : ['En attente', 'tb2-e-attente'];
}

function izr_tb_classement(array $c, bool $avecEnseigne, string $titre): void
{
    $annuaire = izr_annuaire();
    $comptes = izr_comptes_lire();
    $enseignes = [];
    foreach (array_keys($c['totaux']) as $id) {
        $enseignes[$annuaire[$id]['enseigne']] = true;
    }
    $tri = $c['totaux'];
    arsort($tri);
    $max = max(1, (int) reset($tri));
    $nb = count($tri);
    echo '<section class="tb2-carte" id="classement" aria-label="Classement"><div class="tb2-carte-tete"><h2>' . $titre . '</h2>'
        . ($nb > 10 ? '<button type="button" class="tb2-btn" data-tb2-bascule data-tout="Afficher les ' . $nb . ' magasins" data-moins="Afficher les 10 premiers" hidden></button>' : '') . '</div>';
    if ($nb > 10) { // sans script, ces champs restent cachés et le tableau complet
        echo '<div class="tb2-filtres" data-tb2-filtres hidden><label>Chercher un magasin<input type="search" data-tb2-cherche placeholder="Ville ou nom" autocomplete="off"></label>';
        if ($avecEnseigne && count($enseignes) > 1) {
            echo '<label>Enseigne<select data-tb2-enseigne><option value="">Toutes</option>';
            foreach (array_keys($enseignes) as $e) {
                echo '<option value="' . izr_h($e) . '">' . izr_h($e) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<label>Compte<select data-tb2-compte><option value="">Tous</option><option>Validé</option><option>En attente</option><option>Sans mot de passe</option><option>Suspendu</option></select></label>'
            . '<p class="tb2-note" data-tb2-nombre aria-live="polite"></p></div>';
    }
    echo '<div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col">Rang</th><th scope="col" class="tb2-g">Magasin</th><th scope="col"' . ($avecEnseigne ? ' class="tb2-g">Enseigne' : '>Dép.') . '</th><th scope="col" class="tb2-g">Compte</th>'
        . '<th scope="col">Scans</th><th scope="col">Période préc.</th><th scope="col">Évolution</th><th scope="col" class="tb2-g">Part du premier</th></tr></thead><tbody>';
    $rang = 0;
    foreach ($tri as $id => $v) {
        $rang++;
        $avant = $c['avants'][$id];
        [$etatCompte, $classeCompte] = izr_tb_etat_compte($comptes[$id] ?? []);
        echo '<tr' . ($rang > 10 ? ' class="tb2-suite"' : '') . ' data-enseigne="' . izr_h($annuaire[$id]['enseigne']) . '" data-compte="' . $etatCompte . '"><td class="tb2-pale">' . $rang . '</td><th scope="row" class="tb2-g">' . izr_h($annuaire[$id]['nom']) . '</th>'
            . '<td class="tb2-pale' . ($avecEnseigne ? ' tb2-g">' . izr_h($annuaire[$id]['enseigne']) : '">' . izr_h($annuaire[$id]['dept'])) . '</td>'
            . '<td class="tb2-g"><span class="tb2-etiquette ' . $classeCompte . '">' . $etatCompte . '</span></td>'
            . '<td><b>' . izr_tb_nf($v) . '</b></td><td class="tb2-pale">' . ($avant === null ? '—' : izr_tb_nf($avant)) . '</td><td class="tb2-evo">' . (izr_tb_evolution($v, $avant) ?: '—') . '</td>'
            . '<td class="tb2-g"><span class="tb2-piste" aria-hidden="true"><span class="tb2-bleu" style="width:' . round($v / $max * 100) . '%"></span></span></td></tr>';
    }
    echo '</tbody></table></div></section>';
}

function izr_tb_relance(array $c): void
{
    $annuaire = izr_annuaire();
    $dormants = izr_tb_dormants($c);
    if (!$c['dernier']) { // aucun scan nulle part : rien à relancer, les QR codes n'ont pas encore servi
        echo '<section class="tb2-carte" id="relance" aria-label="Magasins à relancer"><h2>Magasins à relancer</h2><p class="tb2-texte">Aucun scan n\'est encore enregistré. Les magasins restés sans scan pendant 14 jours apparaîtront ici.</p></section>';
        return;
    }
    echo '<section class="tb2-carte" id="relance" aria-label="Magasins à relancer"><div class="tb2-carte-tete"><h2>Magasins à relancer</h2><b class="tb2-compte">' . count($dormants) . '</b></div><p class="tb2-note">Aucun scan depuis 14 jours ou plus.</p><div class="tb2-liste' . (count($dormants) > 6 ? ' tb2-liste-longue' : '') . '">';
    foreach ($dormants as $id => $der) {
        echo '<div><span>' . izr_h($annuaire[$id]['nom']) . '</span><span class="tb2-pale">' . ($der === '' ? 'Aucun scan depuis le début' : 'Dernier scan le ' . izr_tb_jour(new DateTimeImmutable($der))) . '</span></div>';
    }
    echo ($dormants ? '' : '<p class="tb2-texte">Tous vos magasins ont été scannés ces 14 derniers jours.</p>') . '</div></section>';
}

function izr_tb_prochain_rapport(DateTimeImmutable $auj): string
{
    $maintenant = new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $lundi = $auj->format('N') === '1' && (int) $maintenant->format('G') < 9 ? $auj : $auj->modify('next monday');
    return 'lundi ' . izr_tb_jour($lundi) . ', 9 h';
}

function izr_tb_etat_qr(DateTimeImmutable $auj): array
{
    $fuseau = new DateTimeZone(IZR_FUSEAU_DAFFICHAGE);
    $debut = new DateTimeImmutable(IZR_TB_QR[0], $fuseau);
    $fin = new DateTimeImmutable(IZR_TB_QR[1], $fuseau);
    if ($auj < $debut) {
        return ['Actif le 1er janvier 2027', 'Dans ' . $auj->diff($debut)->days . ' jours. Valable jusqu\'au 1er janvier 2028 inclus.', false];
    }
    if ($auj > $fin) {
        return ['Expiré', 'Ce QR code n\'était valable que jusqu\'au 1er janvier 2028.', false];
    }
    return ['Actif', 'Valable jusqu\'au 1er janvier 2028 inclus, encore ' . $auj->diff($fin)->days . ' jours.', true];
}

/** Santé des données, pour la direction : rien n'est perdu, chaque magasin a son QR code, les sauvegardes tournent. */
function izr_tb_sante(): void
{
    $s = izr_donnees_sante();
    $ligne = function (string $nom, string $valeur, bool $ok): string {
        return '<div><span class="tb2-pale">' . $nom . '</span><span><b class="tb2-etat' . ($ok ? ' tb2-actif' : ' tb2-alerte') . '">' . $valeur . '</b></span></div>';
    };
    $qrOk = $s['magasins'] === $s['uniques'] && !$s['sans_fichier'] && !$s['inconnus'];
    $scansOk = $s['manquants'] === 0 && !$s['illisible'];
    echo '<section class="tb2-carte" id="sante" aria-label="Santé des données"><h2>Santé des données</h2><div class="tb2-liste">'
        . $ligne('QR codes', $qrOk ? $s['uniques'] . ' magasins, un QR code chacun' : 'À contrôler : ' . count($s['sans_fichier']) . ' magasin(s) sans fichier, ' . count($s['inconnus']) . ' scan(s) d\'origine inconnue', $qrOk)
        . $ligne('Scans', $s['illisible'] ? 'Compteur illisible' : ($s['manquants'] > 0 ? $s['manquants'] . ' scan(s) à rattraper' : izr_tb_nf($s['au_journal']) . ' au journal, tous comptés'), $scansOk)
        . $ligne('Dernière sauvegarde', $s['derniere_sauvegarde'] !== '' ? izr_tb_jour(new DateTimeImmutable($s['derniere_sauvegarde'])) . ' (' . $s['sauvegardes'] . ' conservées)' : 'Aucune pour l\'instant', $s['derniere_sauvegarde'] !== '' || $s['au_journal'] === 0)
        . $ligne('Écriture des données', $s['inscriptible'] ? 'Possible' : 'IMPOSSIBLE', $s['inscriptible'])
        . $ligne('Alertes sur 7 jours', $s['erreurs_7j'] === 0 ? 'Aucune' : (string) $s['erreurs_7j'], $s['erreurs_7j'] === 0)
        . '</div><p class="tb2-note">' . ($s['derniere_erreur'] !== '' ? 'Dernière alerte : ' . izr_h(str_replace("\t", ' · ', $s['derniere_erreur'])) : 'Chaque scan est écrit dans un journal puis compté ; les fichiers sont copiés une fois par jour et gardés 35 jours. Toute panne vous est signalée par e-mail.') . '</p></section>';
}

/* ───────────────────────────── Les quatre tableaux de bord ───────────────────────────── */

function izr_tb_magasin(string $id, array $a, array $get, string $jeton, string $erreurObjectif): void
{
    $freres = [];
    foreach (izr_annuaire() as $i => $m) {
        if ($m['type'] === 'magasin' && $m['enseigne'] === $a['enseigne']) {
            $freres[] = $i;
        }
    }
    if (!in_array($id, $freres, true)) {
        $freres = [$id];
    }
    $c = izr_tb_calcul($freres, izr_tb_periode($get));
    $nb = count($freres);
    $serie = $c['par'][$id];
    $moi = ['periode' => $c['periode'], 'total' => $c['totaux'][$id], 'avant' => $c['avants'][$id]];
    $actifs = 0;
    $meilleur = $c['d'];
    for ($i = $c['d']; $i < $c['h']; $i++) {
        $actifs += $serie[$i] > 0 ? 1 : 0;
        $meilleur = $serie[$i] > $serie[$meilleur] ? $i : $meilleur;
    }
    $rang = 1;
    foreach ($c['totaux'] as $v) {
        $rang += $v > $moi['total'] ? 1 : 0;
    }
    $moyennes = array_map(fn (int $v): float => $v / $nb, $c['tous']);
    $barres = izr_tb_barres($c, ['magasin' => $serie]);
    $reperes = array_map(fn (array $b): float => $b['v']['enseigne'] / $nb, izr_tb_barres($c, ['enseigne' => $c['tous']]));
    $e = izr_h($a['enseigne']);

    echo '<div class="tb2">';
    izr_tb_tete('Tableau de bord · magasin', $a['nom'], $c, izr_tb_ancres(['scans' => 'Scans du QR code', 'objectif' => 'Objectif du mois', 'qr' => 'QR code et affiche', 'forfaits' => 'Forfaits et commission', 'vendeurs' => 'Vendeurs', 'formations' => 'Formations', 'comparaison' => 'Comparaison', 'journal' => 'Journal']));
    [$etatQr, $detailQr, $qrActif] = izr_tb_etat_qr($c['aujourdhui']);
    izr_tb_a_faire([
        [!$qrActif, 'À imprimer', 'Votre affiche et votre QR code', 'Placez l\'affiche A4 près de la caisse et à l\'atelier. Télécharger l\'affiche →', izr_tb_support($id, 'affiche.pdf')],
        [false, 'QR code 2027', izr_h($etatQr), izr_h($detailQr), '#qr'],
        [false, 'Chaque lundi, 9 h', 'Votre rapport par e-mail', 'Prochain envoi : ' . izr_tb_prochain_rapport($c['aujourdhui']) . '.', ''],
    ]);
    echo '<section class="tb2-kpis" aria-label="Chiffres clés">' . izr_tb_hero('Scans du QR code', $moi)
        . izr_tb_tuile('Moyenne par jour', izr_tb_nf($moi['total'] / $c['n'], 1), $actifs . ' jour' . ($actifs > 1 ? 's' : '') . ' avec au moins un scan sur ' . $c['n'])
        . izr_tb_tuile('Meilleure journée', $serie[$meilleur] > 0 ? izr_tb_nf($serie[$meilleur]) . ' scans' : '—', $serie[$meilleur] > 0 ? izr_tb_jour($c['jours'][$meilleur], true) : 'Pas encore de scan sur la période')
        . izr_tb_tuile('Rang dans l\'enseigne', $moi['total'] > 0 ? $rang . ($rang === 1 ? 'er' : 'e') . '<small> sur ' . $nb . '</small>' : '—', 'Magasins ' . $e . ', même période') . '</section>';

    echo '<div class="tb2-rang tb2-rang-31">';
    izr_tb_graphique(['n' => $c['n'], 'total' => $moi['total']], $barres, ['magasin' => 'tb2-bleu'], $reperes, izr_tb_legende('tb2-bleu', $a['nom']) . '<span><i class="tb2-trait" aria-hidden="true"></i>Moyenne des magasins ' . $e . '</span>');
    echo '<div class="tb2-colonne">';
    izr_tb_objectif_bloc([$id], $id, $jeton, $erreurObjectif);
    [$etat, $detail, $actif] = izr_tb_etat_qr($c['aujourdhui']);
    $der = $c['dernier'][$id] ?? '';
    echo '<section class="tb2-carte" id="qr" aria-label="QR code et affiche"><h2>QR code et affiche 2027</h2><div class="tb2-qr"><img src="assets/qr/2027/' . izr_h($id) . '.svg" alt="QR code 2027 de ' . izr_h($a['nom']) . '" width="112" height="112">'
        . '<div><b class="tb2-etat' . ($actif ? ' tb2-actif' : '') . '">' . $etat . '</b><p class="tb2-texte">' . $detail . '</p><p class="tb2-note">' . ($der === '' ? 'Pas encore de scan.' : 'Dernier scan : ' . izr_tb_jour(new DateTimeImmutable($der), true)) . '</p></div></div>'
        . '<div class="tb2-boutons"><a class="tb2-btn tb2-btn-plein tb2-large" href="' . izr_tb_support($id, 'affiche.pdf') . '" download>Affiche à imprimer (PDF)</a>'
        . '<a class="tb2-btn" href="' . izr_tb_support($id, 'qr.pdf') . '" download>QR code avec logo (PDF)</a><a class="tb2-btn" href="' . izr_tb_support($id, 'qr.png') . '" download>QR code avec logo (image)</a>'
        . '<a class="tb2-btn" href="assets/qr/2027/' . izr_h($id) . '.png" download>QR code seul (PNG)</a><a class="tb2-btn" href="assets/qr/2027/' . izr_h($id) . '.svg" download>QR code seul (SVG)</a></div>'
        . '<p class="tb2-note">L\'affiche tient sur une page A4 ; sa seconde page est la fiche réservée à votre équipe.</p></section>';
    echo '</div></div>';
    izr_tb_ventes([$id], $c, 'magasin');
    izr_tb_vendeurs([$id], $c, 'magasin', $jeton, $GLOBALS['izrVendeursRetour'] ?? []);
    izr_tb_formations([$id], $c, 'magasin');

    echo '<div class="tb2-grille" id="comparaison">';
    izr_tb_semaine($c, $serie, 'Vos meilleurs jours');
    $moyenne = $c['total'] / $nb;
    $premier = max($c['totaux']);
    $maxF = max(1, $premier);
    echo '<section class="tb2-carte" aria-label="Face à l\'enseigne"><h2>Face aux magasins ' . $e . '</h2><div class="tb2-lignes">';
    foreach ([[$a['nom'], $moi['total'], 'tb2-clair', 0], ['Moyenne des ' . $nb . ' magasins', $moyenne, 'tb2-bleu', 1], ['Premier magasin de l\'enseigne', $premier, 'tb2-fonce', 0]] as [$nom, $v, $classe, $dec]) {
        echo '<div class="tb2-face"><div><span>' . izr_h($nom) . '</span><b>' . izr_tb_nf($v, $dec) . '</b></div><span class="tb2-piste" aria-hidden="true"><span class="' . $classe . '" style="width:' . round($v / $maxF * 100) . '%"></span></span></div>';
    }
    echo '</div><p class="tb2-note">' . ($c['total'] === 0 ? 'La comparaison apparaîtra dès les premiers scans.' : 'Vous êtes ' . ($moi['total'] >= $moyenne ? 'au-dessus' : 'en dessous') . ' de la moyenne de l\'enseigne.') . ' Les autres magasins ne sont jamais nommés.</p></section>';

    $lundi = $c['aujourdhui']->modify('monday this week')->modify('-11 weeks');
    $maxC = max(1, max(array_slice($serie, -84)));
    echo '<section class="tb2-carte" aria-label="Calendrier d\'activité"><h2>Activité des 12 dernières semaines</h2><div class="tb2-cal" role="img" aria-label="Calendrier : une case par jour, du lundi au dimanche, plus claire quand les scans sont nombreux">';
    $decalage = (int) $lundi->diff($c['jours'][0])->days * ($lundi < $c['jours'][0] ? -1 : 1);
    for ($k = 0; $k < 84; $k++) {
        $i = $k - $decalage;
        if ($i >= $c['h'] || $i < 0) {
            echo '<span class="tb2-futur"></span>';
            continue;
        }
        $v = $serie[$i];
        echo '<span class="tb2-n' . ($v === 0 ? 0 : (int) ceil($v / $maxC * 4)) . '" title="' . izr_h(izr_tb_jour($c['jours'][$i], true) . ' : ' . $v . ' scan' . ($v > 1 ? 's' : '')) . '"></span>';
    }
    echo '</div><div class="tb2-echelle" aria-hidden="true"><span>Aucun scan</span><i class="tb2-n0"></i><i class="tb2-n1"></i><i class="tb2-n2"></i><i class="tb2-n3"></i><i class="tb2-n4"></i><span>Le plus actif</span></div></section></div>';

    echo '<div class="tb2-rang tb2-rang-31"><section class="tb2-carte" id="journal" aria-label="Journal"><div class="tb2-carte-tete"><h2>Journal des 7 derniers jours</h2><a href="' . izr_tb_lien($c['periode'], '&amp;export=scans') . '">Télécharger la période</a></div>'
        . '<div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col" class="tb2-g">Jour</th><th scope="col">Scans</th><th scope="col">Moyenne ' . $e . '</th><th scope="col">Écart</th></tr></thead><tbody>';
    for ($i = $c['h'] - 1; $i >= $c['h'] - 7; $i--) {
        $ecart = $serie[$i] - $moyennes[$i];
        echo '<tr><th scope="row" class="tb2-g">' . izr_tb_jour($c['jours'][$i], true) . '</th><td><b>' . $serie[$i] . '</b></td><td class="tb2-pale">' . izr_tb_nf($moyennes[$i], 1) . '</td><td class="tb2-evo">' . ($ecart >= 0 ? '+' : '−') . izr_tb_nf(abs($ecart), 1) . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
    izr_tb_avenir('Bientôt dans votre espace', 'Les inscriptions et les ventes du pass issues de votre QR code s\'afficheront ici dès qu\'elles seront reliées à l\'application. Aujourd\'hui, seuls les scans sont comptés.');
    echo '</div></div>';
}

function izr_tb_enseigne(string $id, array $a, array $get, string $jeton, string $erreurObjectif): void
{
    $ids = izr_magasins_du_compte($id);
    $c = izr_tb_calcul($ids, izr_tb_periode($get));
    $annuaire = izr_annuaire();
    $nb = count($ids);
    $actifs = count(array_filter($c['totaux']));
    $tri = $c['totaux'];
    arsort($tri);
    $tete = (string) array_key_first($tri);
    $e = $a['enseigne'];

    echo '<div class="tb2">';
    izr_tb_tete('Tableau de bord · maison mère', $e, $c, izr_tb_ancres(['scans' => 'Scans du réseau', 'carte' => 'Carte des magasins', 'classement' => 'Classement', 'forfaits' => 'Forfaits et commission', 'vendeurs' => 'Vendeurs', 'formations' => 'Formations', 'supports' => 'QR codes et affiches', 'relance' => 'Magasins à relancer', 'objectif' => 'Objectif du mois']));
    $dormants = $c['dernier'] ? count(izr_tb_dormants($c)) : 0;
    [$etatQr, $detailQr] = izr_tb_etat_qr($c['aujourdhui']);
    izr_tb_a_faire([
        $dormants > 0
            ? [true, 'À faire', $dormants . ' magasin' . ($dormants > 1 ? 's' : '') . ' à relancer', 'Aucun scan depuis 14 jours ou plus. Voir lesquels →', '#relance']
            : [false, 'Réseau', $c['dernier'] ? 'Tous vos magasins sont actifs' : 'Pas encore de scan', $c['dernier'] ? 'Chacun a été scanné ces 14 derniers jours.' : 'Les magasins sans scan pendant 14 jours apparaîtront ici.', '#relance'],
        [false, 'Supports prêts', $nb . ' affiches et QR codes à imprimer', 'Une affiche A4 et un QR code par magasin. ' . izr_h($etatQr) . '. Ouvrir la liste →', '#supports'],
        [false, 'Chaque lundi, 9 h', 'Votre rapport complet par e-mail', 'Prochain envoi : ' . izr_tb_prochain_rapport($c['aujourdhui']) . '.', ''],
    ]);
    echo '<section class="tb2-kpis" aria-label="Chiffres clés">' . izr_tb_hero('Scans des QR codes du réseau', $c)
        . izr_tb_tuile('Magasins actifs', $actifs . '<small> sur ' . $nb . '</small>', 'Au moins un scan sur la période')
        . izr_tb_tuile('Moyenne par magasin', izr_tb_nf($c['total'] / max(1, $nb), 1), 'Scans par magasin sur la période')
        . izr_tb_tuile('Magasin en tête', $c['total'] > 0 ? izr_h($annuaire[$tete]['nom']) : '—', $c['total'] > 0 ? izr_tb_nf($tri[$tete]) . ' scans sur la période' : 'Pas encore de scan sur la période', 'tb2-val-texte') . '</section>';
    echo '<div class="tb2-rang tb2-rang-32">';
    izr_tb_graphique($c, izr_tb_barres($c, [$e => $c['tous']]), [$e => 'tb2-bleu'], null, izr_tb_legende('tb2-bleu', 'Tous les magasins ' . $e));
    izr_tb_carte($c, $ids, [$e => 'tb2-bleu'], 'Vos magasins sur la carte', izr_tb_legende('tb2-bleu', 'Magasin scanné'));
    echo '</div>';
    izr_tb_classement($c, false, 'Classement de vos magasins');
    izr_tb_ventes($ids, $c, 'enseigne');
    izr_tb_vendeurs($ids, $c, 'enseigne', $jeton, $GLOBALS['izrVendeursRetour'] ?? []);
    izr_tb_formations($ids, $c, 'enseigne');
    izr_tb_supports($ids);
    echo '<div class="tb2-grille">';
    izr_tb_relance($c);
    izr_tb_semaine($c, $c['tous'], 'Les meilleurs jours');
    izr_tb_objectif_bloc($ids, $id, $jeton, $erreurObjectif);
    echo '</div><div class="tb2-rang tb2-rang-21"><section class="tb2-carte" aria-label="Rapport hebdomadaire"><h2>Rapport du lundi</h2><p class="tb2-texte">Chaque lundi à 9 h, vous recevez par e-mail le rapport complet de vos ' . $nb . ' magasins, avec le fichier tableur en pièce jointe. Chaque magasin au compte validé reçoit le sien.</p>'
        . '<p class="tb2-texte"><span class="tb2-pale">Prochain envoi : </span>' . izr_tb_prochain_rapport($c['aujourdhui']) . '</p></section>';
    izr_tb_avenir('Bientôt dans votre espace', 'Les inscriptions et les ventes du pass issues de vos QR codes s\'afficheront ici dès qu\'elles seront reliées à l\'application. Aujourd\'hui, seuls les scans sont comptés.');
    echo '</div></div>';
}

function izr_tb_direction(array $get, string $jeton, string $erreurObjectif): void
{
    $annuaire = izr_annuaire();
    $ids = [];
    $parEnseigne = [];
    foreach ($annuaire as $id => $m) {
        if ($m['type'] === 'magasin') {
            $ids[] = $id;
            $parEnseigne[$m['enseigne']][] = $id;
        }
    }
    $c = izr_tb_calcul($ids, izr_tb_periode($get));
    $classes = [];
    $series = [];
    foreach (array_keys($parEnseigne) as $k => $e) {
        $classes[$e] = $k === 0 ? 'tb2-bleu' : 'tb2-clair';
        $series[$e] = array_fill(0, $c['h'], 0);
        foreach ($parEnseigne[$e] as $id) {
            foreach ($c['par'][$id] as $i => $v) {
                $series[$e][$i] += $v;
            }
        }
    }
    $comptes = izr_comptes_lire();
    $n = ['valide' => 0, 'attente' => 0, 'sans' => 0, 'suspendu' => 0];
    foreach ($annuaire as $id => $m) {
        $cpt = $comptes[$id] ?? [];
        $n[empty($cpt['empreinte']) ? 'sans' : (empty($cpt['actif']) ? 'suspendu' : (!empty($cpt['valide']) ? 'valide' : 'attente'))]++;
    }
    $tri = $c['totaux'];
    arsort($tri);
    $tete = (string) array_key_first($tri);
    $legende = '';
    foreach ($classes as $e => $classe) {
        $legende .= izr_tb_legende($classe, $e);
    }

    echo '<div class="tb2">';
    izr_tb_tete('Tableau de bord · direction', 'Réseau partenaires', $c, izr_tb_ancres(['scans' => 'Scans du réseau', 'carte' => 'Carte de France', 'enseignes' => 'Enseignes', 'classement' => 'Classement', 'forfaits' => 'Forfaits et commission', 'vendeurs' => 'Vendeurs', 'formations' => 'Formations', 'supports' => 'QR codes et affiches', 'comptes' => 'Comptes', 'relance' => 'Magasins à relancer', 'sante' => 'Santé des données']));
    [$etatQr, $detailQr] = izr_tb_etat_qr($c['aujourdhui']);
    $aValider = $n['sans'] + $n['attente'];
    izr_tb_a_faire([
        $n['sans'] > 0
            ? [true, 'À faire', $n['sans'] . ' compte' . ($n['sans'] > 1 ? 's' : '') . ' sans mot de passe', 'Ces partenaires ne peuvent pas encore se connecter. Ouvrir la console des comptes →', 'espace-pro.html?vue=comptes']
            : ($n['attente'] > 0
                ? [true, 'À faire', $n['attente'] . ' compte' . ($n['attente'] > 1 ? 's' : '') . ' en attente de validation', 'Le mot de passe est créé, le partenaire ne s\'est pas encore connecté. Ouvrir la console →', 'espace-pro.html?vue=comptes']
                : [false, 'Comptes', 'Tous les comptes sont validés', $n['valide'] . ' partenaires peuvent se connecter.', 'espace-pro.html?vue=comptes']),
        [false, 'QR codes 2027', izr_h($etatQr), izr_h($detailQr) . ' ' . count($ids) . ' magasins, un QR code chacun.', '#supports'],
        [$n['valide'] === 0, 'Rapport du ' . izr_tb_prochain_rapport($c['aujourdhui']), $n['valide'] . ' destinataire' . ($n['valide'] > 1 ? 's' : ''), 'Le rapport ne part qu\'aux comptes validés.' . ($aValider > 0 ? ' ' . $aValider . ' compte' . ($aValider > 1 ? 's restent' : ' reste') . ' à valider.' : ''), ''],
    ]);
    echo '<section class="tb2-kpis" aria-label="Chiffres clés">' . izr_tb_hero('Scans des QR codes, toutes enseignes', $c)
        . izr_tb_tuile('Magasins actifs', count(array_filter($c['totaux'])) . '<small> sur ' . count($ids) . '</small>', 'Au moins un scan sur la période')
        . izr_tb_tuile('Comptes validés', $n['valide'] . '<small> sur ' . count($annuaire) . '</small>', count($ids) . ' magasins et ' . count($parEnseigne) . ' maisons mères')
        . izr_tb_tuile('Scans par magasin', izr_tb_nf($c['total'] / max(1, count($ids)), 1), $c['total'] > 0 ? 'En tête : ' . izr_h($annuaire[$tete]['nom']) . ', ' . izr_tb_nf($tri[$tete]) . ' scans' : 'Pas encore de scan sur la période') . '</section>';
    echo '<div class="tb2-rang tb2-rang-32">';
    izr_tb_graphique($c, izr_tb_barres($c, $series), $classes, null, $legende);
    izr_tb_carte($c, $ids, $classes, 'Les ' . count($ids) . ' magasins', $legende);
    echo '</div><section class="tb2-grille tb2-grille-2" id="enseignes" aria-label="Enseignes">';
    foreach ($parEnseigne as $e => $liste) {
        $t = izr_tb_somme($series[$e], $c['d'], $c['h']);
        $avant = $c['periode'] === 0 ? null : izr_tb_somme($series[$e], $c['h'] - 2 * $c['n'], $c['d']);
        $part = $c['total'] > 0 ? (int) round($t / $c['total'] * 100) : 0;
        $act = count(array_filter(array_intersect_key($c['totaux'], array_flip($liste))));
        echo '<div class="tb2-carte"><div class="tb2-carte-tete"><h2><i class="tb2-pastille ' . $classes[$e] . '" aria-hidden="true"></i>' . izr_h($e) . '</h2><b class="tb2-evo">' . izr_tb_evolution($t, $avant) . '</b></div>'
            . '<div class="tb2-objectif"><b>' . izr_tb_nf($t) . '</b><span>scans, soit ' . $part . "\u{00A0}% du réseau</span></div>"
            . '<span class="tb2-piste" aria-hidden="true"><span class="' . $classes[$e] . '" style="width:' . $part . '%"></span></span>'
            . '<p class="tb2-texte"><span class="tb2-pale">Magasins actifs : </span>' . $act . ' sur ' . count($liste) . ' · <span class="tb2-pale">Moyenne par magasin : </span>' . izr_tb_nf($t / count($liste), 1) . '</p></div>';
    }
    echo '</section>';
    izr_tb_classement($c, true, 'Classement des magasins');
    izr_tb_ventes($ids, $c, 'direction');
    izr_tb_vendeurs($ids, $c, 'direction', $jeton, $GLOBALS['izrVendeursRetour'] ?? []);
    izr_tb_formations($ids, $c, 'direction');
    izr_tb_supports($ids);
    $total = max(1, count($annuaire));
    echo '<div class="tb2-grille"><section class="tb2-carte" id="comptes" aria-label="Comptes"><div class="tb2-carte-tete"><h2>État des ' . count($annuaire) . ' comptes</h2><a href="espace-pro.html?vue=comptes">Ouvrir la console</a></div><div class="tb2-lignes">';
    foreach ([['Validés', $n['valide'], 'tb2-clair'], ['En attente de validation', $n['attente'], 'tb2-bleu'], ['Sans mot de passe', $n['sans'], 'tb2-fonce'], ['Suspendus', $n['suspendu'], 'tb2-gris']] as [$nom, $v, $classe]) {
        echo '<div class="tb2-face"><div><span>' . $nom . '</span><b>' . $v . '</b></div><span class="tb2-piste" aria-hidden="true"><span class="' . $classe . '" style="width:' . round($v / $total * 100) . '%"></span></span></div>';
    }
    $vendeurs = count(izr_vendeurs_lire());
    echo '</div><p class="tb2-note">Vendeurs de la marketplace : ' . $vendeurs . ' compte' . ($vendeurs > 1 ? 's' : '') . ' ouvert' . ($vendeurs > 1 ? 's' : '') . '.</p></section>';
    izr_tb_relance($c);
    izr_tb_semaine($c, $c['tous'], 'Les meilleurs jours');
    echo '</div><div class="tb2-grille">';
    izr_tb_objectif_bloc($ids, 'direction', $jeton, $erreurObjectif);
    [$etat, $detail] = izr_tb_etat_qr($c['aujourdhui']);
    echo '<section class="tb2-carte" aria-label="Suivi"><h2>Suivi automatique</h2><div class="tb2-liste"><div><span class="tb2-pale">Prochain rapport aux partenaires</span><span>' . izr_tb_prochain_rapport($c['aujourdhui']) . '</span></div>'
        . '<div><span class="tb2-pale">QR codes 2027</span><span>' . $etat . '</span></div><div><span class="tb2-pale">Validité</span><span>du 1er janvier 2027 au 1er janvier 2028</span></div></div><p class="tb2-note">' . $detail . '</p></section>';
    izr_tb_sante();
    izr_tb_avenir('Bientôt : inscriptions et chiffre d\'affaires', 'Les inscriptions, les pass vendus et le chiffre d\'affaires TTC et HT par magasin s\'afficheront ici dès que les ventes de l\'application seront reliées au site. Aujourd\'hui, seuls les scans sont comptés.');
    echo '</div></div>';
}

function izr_tb_vendeur(string $id, array $a, array $compte): void
{
    $actif = !empty($compte['actif']);
    $etape = function (int $n, string $titre, string $texte, bool $fait): string {
        return '<li' . ($fait ? ' class="tb2-fait"' : '') . '><span aria-hidden="true">' . $n . '</span><div><b>' . $titre . '</b><p class="tb2-note">' . $texte . '</p></div></li>';
    };
    $vide = function (string $titre, string $texte, array $points): string {
        return '<section class="tb2-carte tb2-avenir" aria-label="' . $titre . '"><div class="tb2-carte-tete"><h2>' . $titre . '</h2><span class="tb2-lab">À venir</span></div><p class="tb2-texte">' . $texte . '</p><ul class="tb2-points"><li>' . implode('</li><li>', $points) . '</li></ul></section>';
    };
    $connexion = (int) ($compte['derniere_connexion'] ?? 0);
    echo '<div class="tb2"><div class="tb2-tete"><div><div class="tb2-kicker">Tableau de bord · vendeur</div><h1>' . izr_h($a['nom']) . '</h1><p class="tb2-sous">Votre compte vendeur de la marketplace IzenRide.</p></div></div>'
        . izr_tb_ancres(['parcours' => 'Mon parcours', 'compte' => 'Mon compte', 'annonces' => 'Annonces et ventes', 'aide' => 'Aide']);
    echo '<section class="tb2-kpis" aria-label="Chiffres clés"><div class="tb2-tuile tb2-hero"><div class="tb2-lab">Statut du compte</div><div class="tb2-hero-val"><b class="tb2-statut' . ($actif ? ' tb2-actif' : '') . '">' . ($actif ? 'Ouvert' : 'Suspendu') . '</b></div>'
        . '<div class="tb2-sous">' . ($a['cree'] ? 'Agrément accordé par IzenRide le ' . izr_h(substr(izr_date($a['cree']), 0, 10)) : 'Vendeur agréé par IzenRide') . '</div></div>'
        . izr_tb_tuile('Dernière connexion', $connexion ? izr_h(izr_date($connexion)) : '—', 'Heure de Paris', 'tb2-val-texte')
        . izr_tb_tuile('Annonces en ligne', '—', 'Disponible dès la liaison avec l\'application')
        . izr_tb_tuile('Ventes du mois', '—', 'Disponible dès la liaison avec l\'application') . '</section>';
    echo '<div class="tb2-rang tb2-rang-21"><section class="tb2-carte" id="parcours" aria-label="Votre parcours"><h2>Votre parcours vendeur</h2><ol class="tb2-etapes">'
        . $etape(1, 'Agrément accordé', 'Votre demande a été acceptée par IzenRide.', true)
        . $etape(2, 'Compte ouvert', !empty($compte['genere']) ? 'Identifiants créés le ' . izr_h(izr_date((int) $compte['genere'])) . '.' : 'Vos identifiants ont été créés par IzenRide.', true)
        . $etape(3, 'Première connexion', 'Vous êtes connecté à votre espace vendeurs.', true)
        . $etape(4, 'Première annonce publiée', 'À faire depuis l\'application IzenRide, rubrique marketplace.', false) . '</ol></section>'
        . '<section class="tb2-carte" id="compte" aria-label="Mon compte"><h2>Mon compte</h2><div class="tb2-liste"><div><span class="tb2-pale">Raison sociale</span><span>' . izr_h($a['nom']) . '</span></div>'
        . '<div><span class="tb2-pale">E-mail de connexion</span><span>' . izr_h($a['email'] !== '' ? $a['email'] : '—') . '</span></div>'
        . '<div><span class="tb2-pale">Identifiant</span><span>' . izr_h($id) . '</span></div></div><p class="tb2-note">Pour modifier ces informations ou votre mot de passe, écrivez à <a href="mailto:support@izenride.fr">support@izenride.fr</a>.</p></section></div>';
    echo '<div class="tb2-grille" id="annonces">'
        . $vide('Mes annonces', 'Vos annonces publiées dans l\'application apparaîtront ici.', ['Annonces en ligne, en attente et vendues', 'Vues et mises en favori par annonce', 'Annonces à mettre à jour'])
        . $vide('Mes ventes', 'Vos ventes réalisées dans l\'application apparaîtront ici.', ['Ventes par semaine et par mois', 'Montants TTC et HT', 'Relevé à télécharger en tableur'])
        . $vide('Mon audience', 'Les motards qui consultent vos annonces apparaîtront ici.', ['Visites de votre boutique', 'Régions où vos annonces sont vues', 'Messages reçus et délai de réponse']) . '</div>';
    echo '<section class="tb2-carte" id="aide" aria-label="Aide"><h2>Une question sur votre compte</h2><p class="tb2-texte">Écrivez-nous à <a href="mailto:support@izenride.fr">support@izenride.fr</a>.</p></section></div>';
}
