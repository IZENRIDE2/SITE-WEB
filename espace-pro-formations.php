<?php
/**
 * Le registre des formations des vendeurs en magasin.
 *
 * Chaque questionnaire envoyé est une ligne de la table « formations », dans la même base SQLite que les ventes
 * (donc au-dessus de la racine web, et dans la même sauvegarde quotidienne) : qui, quel magasin, quand, quel
 * résultat, et le code vendeur obtenu. Un vendeur est reconnu par son magasin et son adresse e-mail.
 */
declare(strict_types=1);

defined('IZR_PRO') || exit;
require_once __DIR__ . '/espace-pro-ventes.php';

const IZR_FORMATION_VERSION = '2027-01b'; // à changer à chaque évolution du contenu : dit ce qu'un vendeur a réellement appris
const IZR_FORMATION_ECHECS_MOIS = 12; // les essais non réussis sont effacés au bout de douze mois

function izr_formations_base(bool $creer = false): ?PDO
{
    $pdo = izr_ventes_base($creer);
    $pdo?->exec('CREATE TABLE IF NOT EXISTS formations (n INTEGER PRIMARY KEY, instant TEXT NOT NULL, magasin TEXT NOT NULL, prenom TEXT NOT NULL, nom TEXT NOT NULL,
        email TEXT NOT NULL, note INTEGER NOT NULL, reussie INTEGER NOT NULL, a_revoir TEXT NOT NULL DEFAULT \'\', code TEXT NOT NULL DEFAULT \'\')');
    if ($pdo !== null && !in_array('version', array_column($pdo->query('PRAGMA table_info(formations)')->fetchAll(), 'name'), true)) {
        $pdo->exec('ALTER TABLE formations ADD COLUMN version TEXT NOT NULL DEFAULT \'2027-01\'');
    }
    $pdo?->exec('CREATE INDEX IF NOT EXISTS formations_vendeur ON formations (magasin, email)');
    return $pdo;
}

/** Enregistre un questionnaire envoyé. $fautes : numéros (à partir de 1) des questions manquées. Rend false si l'écriture a échoué. */
function izr_formation_noter(string $magasin, string $prenom, string $nom, string $email, int $note, bool $reussie, array $fautes, string $code = ''): bool
{
    try {
        $pdo = izr_formations_base(true);
        $pdo->prepare('INSERT INTO formations (instant, magasin, prenom, nom, email, note, reussie, a_revoir, code, version) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([gmdate('Y-m-d\TH:i:s\Z'), $magasin, $prenom, $nom, strtolower($email), $note, $reussie ? 1 : 0, implode(',', $fautes), $code, IZR_FORMATION_VERSION]);
        $pdo->prepare('DELETE FROM formations WHERE reussie = 0 AND instant < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', strtotime('-' . IZR_FORMATION_ECHECS_MOIS . ' months'))]);
        return true;
    } catch (RuntimeException | PDOException $e) {
        izr_alerte('formation-non-enregistree', 'Une formation de vendeur n\'a pas pu être enregistrée dans la base. Si le vendeur a réussi, son code a tout de même été créé et envoyé.');
        return false;
    }
}

/** Une ligne par vendeur des magasins donnés, la plus récente d'abord : essais, meilleur résultat, date de réussite. */
function izr_formations_lire(array $ids): array
{
    try {
        $pdo = izr_formations_base();
        if ($pdo === null || !$ids) {
            return [];
        }
        $permis = array_flip($ids);
        $lignes = $pdo->query('SELECT magasin, email, COUNT(*) AS essais, MAX(note) AS meilleure, MAX(reussie) AS reussie, MIN(CASE WHEN reussie = 1 THEN instant END) AS reussie_le, MAX(instant) AS dernier,
            (SELECT f2.prenom || \' \' || f2.nom FROM formations f2 WHERE f2.magasin = f.magasin AND f2.email = f.email ORDER BY f2.n DESC LIMIT 1) AS vendeur,
            MAX(code) AS code, MAX(CASE WHEN reussie = 1 THEN version END) AS version FROM formations f GROUP BY magasin, email ORDER BY dernier DESC')->fetchAll();
        return array_values(array_filter($lignes, fn (array $l): bool => isset($permis[$l['magasin']])));
    } catch (RuntimeException | PDOException $e) {
        return [];
    }
}

function izr_formation_date(?string $instant): string
{
    return $instant ? (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y à H:i') : '';
}

/** Le bloc « Formations des vendeurs » du tableau de bord. */
function izr_tb_formations(array $ids, array $c, string $role): void
{
    $annuaire = izr_annuaire();
    $lignes = izr_formations_lire($ids);
    $formes = array_filter($lignes, fn (array $l): bool => (bool) $l['reussie']);
    echo '<section class="tb2-carte" id="formations" aria-label="Formations des vendeurs"><div class="tb2-carte-tete"><h2>Formations des vendeurs</h2>'
        . ($lignes ? '<a href="' . izr_tb_lien($c['periode'], '&amp;export=formations') . '">Exporter en tableur</a>' : '') . '</div>';
    if (!$lignes) {
        echo '<p class="tb2-note">Aucun vendeur n\'a encore suivi la formation. Le lien à lui transmettre est dans le bloc « Vendeurs en magasin ».</p></section>';
        return;
    }
    $n = count($formes);
    echo '<p class="tb2-note"><b>' . izr_tb_nf($n) . ' vendeur' . ($n > 1 ? 's' : '') . ' formé' . ($n > 1 ? 's' : '') . '</b>'
        . ($role === 'magasin' ? '' : ', dans ' . izr_tb_nf(count(array_unique(array_column($formes, 'magasin')))) . ' magasin(s) sur ' . izr_tb_nf(count($ids))) . '.</p>'
        . '<div class="tb2-defile"><table class="tb2-t"><thead><tr><th scope="col" class="tb2-g">Vendeur</th>' . ($role === 'magasin' ? '' : '<th scope="col" class="tb2-g">Magasin</th>')
        . '<th scope="col">Meilleur résultat</th><th scope="col">Essais</th><th scope="col" class="tb2-g">État</th></tr></thead><tbody>';
    foreach (array_slice($lignes, 0, 200) as $l) {
        echo '<tr><td class="tb2-g">' . izr_h($l['vendeur']) . '<br><small>' . izr_h($l['email']) . '</small></td>' . ($role === 'magasin' ? '' : '<td class="tb2-g">' . izr_h($annuaire[$l['magasin']]['nom']) . '</td>')
            . '<td>' . (int) $l['meilleure'] . ' sur 10</td><td>' . (int) $l['essais'] . '</td><td class="tb2-g">' . ($l['reussie'] ? 'Formé le ' . izr_formation_date($l['reussie_le']) : 'À refaire, dernier essai le ' . izr_formation_date($l['dernier'])) . '</td></tr>';
    }
    echo '</tbody></table></div>' . (count($lignes) > 200 ? '<p class="tb2-note">Les 200 plus récents sont affichés ; l\'export contient tout.</p>' : '') . '</section>';
}

/** Le registre des formations du périmètre, en tableur : une ligne par vendeur. */
function izr_formations_exporter(array $ids, string $nomFichier): void
{
    $annuaire = izr_annuaire();
    $sur = fn (string $s): string => preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s; // un tableur n'exécute pas une saisie
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9-]/', '', $nomFichier) . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $f = fopen('php://output', 'w');
    fwrite($f, "\u{FEFF}");
    fputcsv($f, ['Enseigne', 'Magasin', 'Vendeur', 'Adresse e-mail', 'Meilleur résultat sur 10', 'Essais', 'Formation réussie', 'Réussie le', 'Dernier essai', 'Code vendeur', 'Version de la formation'], ';', '"', '');
    foreach (izr_formations_lire($ids) as $l) {
        fputcsv($f, [$annuaire[$l['magasin']]['enseigne'], $annuaire[$l['magasin']]['nom'], $sur($l['vendeur']), $sur($l['email']), $l['meilleure'], $l['essais'], $l['reussie'] ? 'Oui' : 'Non',
            izr_formation_date($l['reussie_le']), izr_formation_date($l['dernier']), $l['code'], (string) $l['version']], ';', '"', '');
    }
    fclose($f);
    exit;
}
