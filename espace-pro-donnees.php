<?php
/**
 * Conservation des données de l'espace pro : aucun scan ne doit être perdu, et une panne ne doit jamais être silencieuse.
 *
 *   - chaque scan est d'abord écrit dans un JOURNAL (une ligne par scan, ajoutée en fin de fichier), puis ajouté au
 *     compteur du jour ; le journal permet de reconstruire le compteur s'il est abîmé ;
 *   - une fois par jour, les fichiers de données sont copiés dans un dossier de sauvegardes daté, gardé 35 jours,
 *     et le compteur est rapproché du journal ;
 *   - tout échec est écrit dans un fichier d'erreurs et signalé par e-mail à la direction (au plus une fois
 *     toutes les six heures par type de panne).
 *
 * Le journal ne contient aucune donnée personnelle : la date, le magasin et la famille d'appareil (ios, android, autre).
 * Tous ces fichiers vivent au-dessus du dossier du site. Fichier interne : .htaccess répond 404 à cette adresse.
 */
if (!defined('IZR_PRO')) { http_response_code(404); exit; }

// Tout ce que le site signale (ventes de forfaits, alertes, échéances) arrive sur la boîte du support ;
// la direction en garde une copie.
const IZR_ALERTE_A = 'support@izenride.fr, direction@izenride.com';
const IZR_ALERTE_PAUSE = 21600;       // secondes entre deux e-mails pour une même panne
const IZR_SAUVEGARDES_JOURS = 35;     // durée de conservation des sauvegardes quotidiennes
const IZR_FICHIERS_DONNEES = ['espace-pro-scans.json', 'espace-pro-scans-journal.csv', 'espace-pro-ventes.sqlite', 'espace-pro-comptes.json', 'espace-pro-vendeurs.json', 'espace-pro-conseillers.json',
    'espace-pro-objectifs.json', 'espace-pro-rapports.json', 'espace-pro-releves.json', 'espace-pro-admin.json'];

function izr_fichier_journal(): string
{
    return dirname(__DIR__) . '/espace-pro-scans-journal.csv';
}

function izr_fichier_erreurs(): string
{
    return dirname(__DIR__) . '/espace-pro-erreurs.log';
}

function izr_dossier_sauvegardes(): string
{
    return dirname(__DIR__) . '/espace-pro-sauvegardes';
}

/** Consigne une panne et prévient la direction par e-mail, sans jamais interrompre la page en cours. */
function izr_alerte(string $cle, string $message): void
{
    $maintenant = new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    @file_put_contents(izr_fichier_erreurs(), $maintenant->format('Y-m-d H:i:s') . "\t" . $cle . "\t" . $message . "\n", FILE_APPEND | LOCK_EX);
    error_log('[izenride.fr] ' . $cle . ' : ' . $message);
    // L'état des alertes est tenu à deux endroits : si le dossier des données n'est plus inscriptible (la panne
    // la plus probable), celui du dossier temporaire empêche d'envoyer un e-mail à chaque scan.
    $etats = [dirname(__DIR__) . '/espace-pro-alertes.json', sys_get_temp_dir() . '/izr-alertes-' . substr(hash('sha256', __DIR__), 0, 12) . '.json'];
    $dernier = 0;
    foreach ($etats as $f) {
        $d = json_decode((string) @file_get_contents($f), true);
        $dernier = max($dernier, is_array($d) ? (int) ($d[$cle] ?? 0) : 0);
    }
    if (time() - $dernier < IZR_ALERTE_PAUSE) {
        return;
    }
    foreach ($etats as $f) {
        $d = json_decode((string) @file_get_contents($f), true);
        $d = is_array($d) ? $d : [];
        $d[$cle] = time();
        @file_put_contents($f, json_encode($d), LOCK_EX);
    }
    izr_courriel(IZR_ALERTE_A, 'Alerte izenride.fr : ' . $cle,
        "Bonjour,\n\nLe site izenride.fr signale un problème sur les données de l'espace pro.\n\n"
        . 'Quand : ' . $maintenant->format('d/m/Y à H:i') . " (heure de Paris)\nQuoi : " . $cle . "\nDétail : " . $message . "\n\n"
        . "Le détail de chaque occurrence est dans le fichier espace-pro-erreurs.log de l'hébergement.\n"
        . "Ce message n'est envoyé qu'une fois toutes les six heures pour une même panne.\n");
}

/** Les scans relus dans le journal : [jour][magasin] => nombre. */
function izr_scans_du_journal(): array
{
    $scans = [];
    $f = @fopen(izr_fichier_journal(), 'r');
    if ($f === false) {
        return $scans;
    }
    while (($ligne = fgets($f)) !== false) {
        $c = explode(';', rtrim($ligne, "\r\n"));
        if (count($c) >= 2 && preg_match('/^\d{4}-\d\d-\d\dT/', $c[0]) && preg_match('/^[a-z0-9-]+$/', $c[1])) {
            $jour = substr($c[0], 0, 10);
            $scans[$jour][$c[1]] = ($scans[$jour][$c[1]] ?? 0) + 1;
        }
    }
    fclose($f);
    return $scans;
}

/**
 * Modifie le compteur des scans sous verrou. Rend true, ou la raison de l'échec.
 * Un compteur illisible est mis de côté (jamais effacé) et reconstruit à partir du journal ; $modifier reçoit alors
 * true en second argument, car le journal contient déjà le scan en cours.
 */
function izr_scans_modifier(callable $modifier)
{
    $fichier = izr_fichier_scans();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return 'Le verrou du compteur de scans n\'a pas pu être pris.';
    }
    try {
        $brut = @file_get_contents($fichier);
        $scans = is_string($brut) ? json_decode($brut, true) : null;
        $reconstruit = false;
        if (!is_array($scans)) {
            $scans = [];
            if (is_string($brut) && $brut !== '') {
                $cote = $fichier . '.illisible-' . date('Ymd-His');
                @rename($fichier, $cote);
                $scans = izr_scans_du_journal();
                $reconstruit = true;
                izr_alerte('compteur-illisible', 'Le compteur de scans était illisible. Il a été mis de côté (' . basename($cote) . ') et reconstruit à partir du journal.');
            }
        }
        $modifier($scans, $reconstruit);
        ksort($scans);
        $json = json_encode($scans);
        if ($json === false || @file_put_contents($fichier . '.tmp', $json) !== strlen($json)) {
            return 'Le compteur de scans n\'a pas pu être écrit (disque plein ou dossier protégé ?).';
        }
        @chmod($fichier . '.tmp', 0600);
        return @rename($fichier . '.tmp', $fichier) ? true : 'Le compteur de scans n\'a pas pu être remplacé.';
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Enregistre un scan : journal d'abord, compteur ensuite. $appareil : ios, android ou autre. */
function izr_scan_noter(string $id, string $appareil = 'autre'): void
{
    $maintenant = new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $ligne = $maintenant->format('Y-m-d\TH:i:sP') . ';' . $id . ';' . (in_array($appareil, ['ios', 'android'], true) ? $appareil : 'autre') . "\n";
    $journal = @file_put_contents(izr_fichier_journal(), $ligne, FILE_APPEND | LOCK_EX) === strlen($ligne);
    if (!$journal) {
        izr_alerte('journal-des-scans', 'Un scan de ' . $id . ' n\'a pas pu être écrit dans le journal.');
    }
    $jour = $maintenant->format('Y-m-d');
    $resultat = izr_scans_modifier(function (array &$scans, bool $reconstruit) use ($jour, $id, $journal): void {
        if (!($reconstruit && $journal)) { // reconstruit depuis le journal : ce scan y est déjà compté
            $scans[$jour][$id] = (int) ($scans[$jour][$id] ?? 0) + 1;
        }
    });
    if ($resultat !== true) {
        izr_alerte('compteur-de-scans', $resultat . ($journal ? ' Le scan de ' . $id . ' est conservé dans le journal et sera rattrapé.' : ' LE SCAN DE ' . $id . ' EST PERDU.'));
    }
    izr_entretien_quotidien($maintenant);
}

/** Rapproche le compteur du journal : un scan présent au journal et absent du compteur y est ajouté. Rend le nombre rattrapé. */
function izr_scans_rapprocher(): int
{
    $journal = izr_scans_du_journal();
    $rattrapes = 0;
    if (!$journal) {
        return 0;
    }
    $resultat = izr_scans_modifier(function (array &$scans, bool $reconstruit) use ($journal, &$rattrapes): void {
        foreach ($journal as $jour => $ligne) {
            foreach ($ligne as $id => $n) {
                $actuel = (int) ($scans[$jour][$id] ?? 0);
                if ($actuel < $n) {
                    $rattrapes += $n - $actuel;
                    $scans[$jour][$id] = $n;
                }
            }
        }
    });
    if ($resultat !== true) {
        izr_alerte('rapprochement', $resultat);
        return 0;
    }
    if ($rattrapes > 0) {
        izr_alerte('scans-rattrapes', $rattrapes . ' scan(s) présents au journal manquaient au compteur : ils y ont été ajoutés.');
    }
    return $rattrapes;
}

/** Une fois par jour (au premier scan ou au premier passage de la tâche planifiée) : rapprochement et sauvegarde. */
function izr_entretien_quotidien(?DateTimeImmutable $maintenant = null): void
{
    $maintenant = $maintenant ?? new DateTimeImmutable('now', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $jour = $maintenant->format('Y-m-d');
    $temoin = dirname(__DIR__) . '/espace-pro-entretien.txt';
    $f = @fopen($temoin, 'c+');
    if ($f === false) {
        izr_alerte('entretien', 'Le témoin de l\'entretien quotidien n\'a pas pu être ouvert : la sauvegarde du jour n\'est pas faite.');
        return;
    }
    try {
        if (!flock($f, LOCK_EX | LOCK_NB) || trim((string) stream_get_contents($f)) === $jour) {
            return; // déjà fait aujourd'hui, ou en cours dans une autre requête
        }
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, $jour);
        fflush($f);
        izr_scans_rapprocher();
        izr_sauvegarder($jour);
        izr_echeance_qr($maintenant);
        izr_releves_envoyer($maintenant);
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

/**
 * Relance avant la fin de validité des QR codes 2027 (dernier jour : 1er janvier 2028, cf. qr.php).
 * Trois e-mails à la direction : le 15 décembre 2027, le 25 décembre 2027 et le 1er janvier 2028. Chacun ne part
 * qu'une fois ; si l'entretien n'a pas tourné le jour dit, il part au passage suivant, jusqu'au 8 janvier 2028.
 */
const IZR_QR_RELANCES = ['2027-12-15', '2027-12-25', '2028-01-01'];
const IZR_QR_DERNIER_JOUR = '2028-01-01';

function izr_echeance_qr(DateTimeImmutable $maintenant): void
{
    $jour = $maintenant->format('Y-m-d');
    if ($jour < IZR_QR_RELANCES[0] || $jour > '2028-01-08') {
        return;
    }
    $fichier = dirname(__DIR__) . '/espace-pro-alertes.json';
    $etat = json_decode((string) @file_get_contents($fichier), true);
    $etat = is_array($etat) ? $etat : [];
    $due = null;
    foreach (IZR_QR_RELANCES as $palier) {
        if ($palier <= $jour) {
            $due = $palier;
        }
    }
    if ($due === null || isset($etat['qr-echeance-' . $due])) {
        return;
    }
    foreach (IZR_QR_RELANCES as $palier) { // les paliers dépassés sont soldés : un seul e-mail, le plus récent
        if ($palier <= $due) {
            $etat['qr-echeance-' . $palier] = $etat['qr-echeance-' . $palier] ?? time();
        }
    }
    if (@file_put_contents($fichier, json_encode($etat), LOCK_EX) === false) {
        izr_alerte('qr-echeance', 'La relance de fin de validité des QR codes n\'a pas pu être notée : elle n\'est pas envoyée, pour ne pas partir en boucle.');
        return;
    }
    $fin = new DateTimeImmutable(IZR_QR_DERNIER_JOUR, new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));
    $reste = (int) $maintenant->setTime(0, 0)->diff($fin)->format('%r%a');
    $quand = $reste > 0 ? 'dans ' . $reste . ' jour' . ($reste > 1 ? 's' : '') : ($reste === 0 ? 'ce soir à minuit' : 'depuis ' . -$reste . ' jour' . ($reste < -1 ? 's' : ''));
    izr_courriel(IZR_ALERTE_A, 'QR codes des magasins : fin de validité ' . $quand,
        "Bonjour,\n\nLes QR codes 2027 des magasins partenaires cessent de fonctionner " . $quand . " (dernier jour : 1er janvier 2028).\n\n"
        . "Le contrat des enseignes est d'un an avec tacite reconduction. Si le partenariat continue, il faut prolonger la validité avant cette date : "
        . "les QR codes déjà imprimés restent les mêmes, seule la date de fin change sur le site (fichiers qr.php et espace-pro-tableau.php).\n\n"
        . "Sans prolongation, un client qui scanne verra « ce QR code n'est plus valable ».\n\n"
        . "Relances prévues : 15 décembre 2027, 25 décembre 2027, 1er janvier 2028.\n");
}

/** Copie les fichiers de données dans le dossier de sauvegardes du jour, vérifie chaque copie, purge les anciennes. */
function izr_sauvegarder(string $jour): void
{
    $racine = izr_dossier_sauvegardes();
    $dossier = $racine . '/' . $jour;
    if (!is_dir($dossier) && !@mkdir($dossier, 0700, true)) {
        izr_alerte('sauvegarde', 'Le dossier de sauvegarde du ' . $jour . ' n\'a pas pu être créé.');
        return;
    }
    $rates = [];
    foreach (IZR_FICHIERS_DONNEES as $nom) {
        $source = dirname(__DIR__) . '/' . $nom;
        if (!is_file($source)) {
            continue;
        }
        // La base des ventes se copie sous verrou : une copie prise au milieu d'une écriture serait illisible.
        $verrou = null;
        if (substr($nom, -7) === '.sqlite' && function_exists('izr_ventes_base')) {
            try {
                $verrou = izr_ventes_base();
                $verrou?->exec('BEGIN IMMEDIATE');
            } catch (Throwable $e) {
                $verrou = null;
            }
        }
        $copie = @copy($source, $dossier . '/' . $nom);
        if ($verrou !== null) {
            try {
                $verrou->exec('ROLLBACK');
            } catch (Throwable $e) {
            }
        }
        if (!$copie || @filesize($dossier . '/' . $nom) < @filesize($source)) {
            $rates[] = $nom;
        } else {
            @chmod($dossier . '/' . $nom, 0600);
        }
    }
    if ($rates) {
        izr_alerte('sauvegarde', 'Sauvegarde du ' . $jour . ' incomplète : ' . implode(', ', $rates) . '.');
    }
    $limite = (new DateTimeImmutable($jour))->modify('-' . IZR_SAUVEGARDES_JOURS . ' days')->format('Y-m-d');
    // La base des ventes peut peser plusieurs centaines de Mo en fin d'année : ses copies ne sont gardées que 7 jours.
    $limiteBase = (new DateTimeImmutable($jour))->modify('-7 days')->format('Y-m-d');
    foreach ((array) @scandir($racine) as $nom) {
        if (is_string($nom) && preg_match('/^\d{4}-\d\d-\d\d$/', $nom) && $nom < $limiteBase) {
            @unlink($racine . '/' . $nom . '/espace-pro-ventes.sqlite');
        }
        if (is_string($nom) && preg_match('/^\d{4}-\d\d-\d\d$/', $nom) && $nom < $limite) {
            foreach ((array) @scandir($racine . '/' . $nom) as $fichier) {
                if (is_string($fichier) && in_array($fichier, IZR_FICHIERS_DONNEES, true)) {
                    @unlink($racine . '/' . $nom . '/' . $fichier);
                }
            }
            @rmdir($racine . '/' . $nom);
        }
    }
}

/** L'état des données, pour le tableau de bord de la direction. */
function izr_donnees_sante(): array
{
    $annuaire = izr_annuaire();
    $magasins = array_keys(array_filter($annuaire, fn (array $m): bool => $m['type'] === 'magasin'));
    $journal = izr_scans_du_journal();
    $brut = @file_get_contents(izr_fichier_scans());
    $compteur = is_string($brut) ? json_decode($brut, true) : [];
    $illisible = is_string($brut) && $brut !== '' && !is_array($compteur);
    $compteur = is_array($compteur) ? $compteur : [];
    $auJournal = 0;
    $manquants = 0;
    $inconnus = [];
    foreach ($journal as $jour => $ligne) {
        foreach ($ligne as $id => $n) {
            $auJournal += $n;
            $manquants += max(0, $n - (int) ($compteur[$jour][$id] ?? 0));
            if (!in_array($id, $magasins, true)) {
                $inconnus[$id] = true;
            }
        }
    }
    $auCompteur = 0;
    foreach ($compteur as $ligne) {
        $auCompteur += is_array($ligne) ? array_sum($ligne) : 0;
    }
    $sauvegardes = array_values(array_filter((array) @scandir(izr_dossier_sauvegardes()), fn ($n): bool => is_string($n) && preg_match('/^\d{4}-\d\d-\d\d$/', $n) === 1));
    $il7 = (new DateTimeImmutable('-7 days', new DateTimeZone(IZR_FUSEAU_DAFFICHAGE)))->format('Y-m-d');
    $erreurs = 0;
    $derniere = '';
    foreach ((array) @file(izr_fichier_erreurs(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ligne) {
        if (is_string($ligne) && substr($ligne, 0, 10) >= $il7) {
            $erreurs++;
            $derniere = $ligne;
        }
    }
    $sansFichier = [];
    foreach ($magasins as $id) {
        foreach (['assets/qr/2027/' . $id . '.svg', 'assets/qr/2027/' . $id . '.png', 'assets/partenaires/2027/' . $id . '-affiche.pdf', 'assets/partenaires/2027/' . $id . '-qr.pdf'] as $f) {
            if (!is_file(__DIR__ . '/' . $f)) {
                $sansFichier[$id] = true;
            }
        }
    }
    $dernier = '';
    if ($journal) {
        $jours = array_keys($journal);
        $dernier = (string) end($jours);
    }
    return ['magasins' => count($magasins), 'uniques' => count(array_unique($magasins)), 'sans_fichier' => array_keys($sansFichier),
        'au_journal' => $auJournal, 'au_compteur' => $auCompteur, 'manquants' => $manquants, 'inconnus' => array_keys($inconnus), 'illisible' => $illisible,
        'dernier_jour' => $dernier, 'sauvegardes' => count($sauvegardes), 'derniere_sauvegarde' => $sauvegardes ? (string) end($sauvegardes) : '',
        'erreurs_7j' => $erreurs, 'derniere_erreur' => $derniere, 'inscriptible' => is_writable(dirname(__DIR__))];
}
