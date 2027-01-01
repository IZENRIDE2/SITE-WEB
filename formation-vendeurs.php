<?php
/**
 * La formation des vendeurs en magasin.
 *
 * Une seule page : huit modules à lire, puis un questionnaire de dix questions. Le vendeur choisit son magasin,
 * donne son prénom, son nom et son adresse e-mail. À partir de huit bonnes réponses, son code vendeur est créé
 * et envoyé à cette adresse (espace-pro-conseillers.php) : le code n'est jamais affiché ici, ce qui prouve au
 * passage que l'adresse est bien la sienne.
 *
 * Les bonnes réponses ne sont pas dans la page : la correction se fait sur le serveur.
 * Pas de JavaScript : la page fonctionne sur n'importe quel téléphone, y compris ancien.
 */
declare(strict_types=1);

define('IZR_PRO', true);
require __DIR__ . '/espace-pro-lib.php';
require_once __DIR__ . '/espace-pro-conseillers.php';
require_once __DIR__ . '/espace-pro-formations.php';

const IZR_FORMATION_SEUIL = 8;        // bonnes réponses exigées, sur dix
const IZR_FORMATION_ESSAIS_MAX = 8;   // envois acceptés par adresse IP…
const IZR_FORMATION_FENETRE = 3600;   // …par heure

/** Les dix questions. 'bonne' est l'indice de la bonne réponse ; il ne sort jamais du serveur. */
const IZR_FORMATION_QUIZ = [
    ['q' => 'Quel est le prix du forfait mensuel chez un magasin partenaire ?', 'bonne' => 1,
        'r' => ['9,99 € par mois, sans essai', '6,99 € par mois, après 7 jours d\'essai gratuit', '4,99 € par mois pendant un an', '6,99 € pour le premier mois seulement']],
    ['q' => 'Quel est le prix du forfait annuel chez un magasin partenaire ?', 'bonne' => 2,
        'r' => ['79,99 € par an', '69,99 € par an', '59,99 € par an, au lieu de 79,99 €', '59,99 € une seule fois, sans renouvellement']],
    ['q' => 'À quel moment le client saisit-il votre code vendeur ?', 'bonne' => 0,
        'r' => ['Sur la page ouverte par le QR code, avant de choisir son forfait', 'Dans l\'application, après avoir créé son compte', 'Par e-mail, dans les 14 jours qui suivent', 'Jamais : c\'est vous qui le saisissez sur votre téléphone']],
    ['q' => 'Un client a payé sans saisir votre code. Que se passe-t-il ?', 'bonne' => 3,
        'r' => ['Vous pouvez ajouter votre code depuis l\'espace pro', 'Le support l\'ajoute sur simple demande', 'La vente est annulée', 'La vente revient au magasin seul : le code ne peut pas être ajouté après le paiement']],
    ['q' => 'Quelle est votre rétrocommission ?', 'bonne' => 1,
        'r' => ['30 % de chaque vente, versés par IZEN RIDE', '5 % des montants encaissés avec votre code, remboursements déduits, versés par votre magasin', '5 € par forfait vendu, quel que soit le forfait', '5 % du premier paiement uniquement']],
    ['q' => 'Avec quelle adresse e-mail le client doit-il créer son compte dans l\'application ?', 'bonne' => 2,
        'r' => ['N\'importe laquelle', 'Celle du magasin', 'La même que celle utilisée pour le paiement', 'Celle du vendeur']],
    ['q' => 'Le guidage GPS virage par virage est-il réservé au Premium ?', 'bonne' => 0,
        'r' => ['Non : il est gratuit pour tous les membres', 'Oui : c\'est l\'avantage principal du Premium', 'Oui, mais seulement hors ligne', 'Il est gratuit pendant 7 jours, puis payant']],
    ['q' => 'Comment un client résilie-t-il son abonnement pris en magasin ?', 'bonne' => 3,
        'r' => ['Il doit revenir au magasin', 'Il ne peut pas résilier avant un an', 'Il doit envoyer une lettre recommandée', 'En ligne, à tout moment, depuis son espace client ; l\'accès reste ouvert jusqu\'à la fin de la période payée']],
    ['q' => 'Un client hésite à s\'engager. Quelle est la meilleure réponse ?', 'bonne' => 1,
        'r' => ['Insister jusqu\'à ce qu\'il accepte', 'Lui proposer le mensuel : 7 jours d\'essai gratuit, rien n\'est prélevé pendant l\'essai, et il résilie en ligne quand il veut', 'Lui dire que l\'offre s\'arrête ce soir', 'Payer à sa place pour lui faire essayer']],
    ['q' => 'Laquelle de ces pratiques est interdite ?', 'bonne' => 2,
        'r' => ['Présenter l\'application gratuite avant de parler du Premium', 'Donner votre code à chaque client', 'Saisir vous-même la carte bancaire du client ou payer à sa place', 'Rappeler au client qu\'il peut résilier en ligne']],
];

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$annuaire = izr_annuaire();
$magasins = array_filter($annuaire, fn (array $m): bool => $m['type'] === 'magasin');
uasort($magasins, fn (array $a, array $b): int => strcmp($a['enseigne'] . $a['nom'], $b['enseigne'] . $b['nom']));
$h = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$listeMagasins = function (string $choisi) use ($magasins, $h): void {
    $groupe = '';
    foreach ($magasins as $id => $m) {
        if ($m['enseigne'] !== $groupe) {
            echo ($groupe === '' ? '' : "</optgroup>\n") . '<optgroup label="' . $h($m['enseigne']) . "\">\n";
            $groupe = $m['enseigne'];
        }
        echo '<option value="' . $h((string) $id) . '"' . ($id === $choisi ? ' selected' : '') . '>' . $h($m['nom']) . ' (' . $h($m['dept']) . ")</option>\n";
    }
    echo "</optgroup>\n";
};

$champ = function (string $cle, int $max): string {
    $v = $_POST[$cle] ?? '';
    return is_string($v) ? trim(mb_substr((string) preg_replace('/\p{C}/u', '', $v), 0, $max)) : '';
};

/** Compte les envois récents de cette adresse IP ; rend false si la limite est dépassée. */
function izr_formation_essai_permis(): bool
{
    $fichier = dirname(__DIR__) . '/espace-pro-formation-essais.json';
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return true; // ne bloque pas un vendeur pour une panne de fichier
    }
    try {
        $d = json_decode((string) @file_get_contents($fichier), true);
        $d = is_array($d) ? $d : [];
        $maintenant = time();
        $cle = hash('sha256', 'formation|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
        foreach ($d as $k => $instants) {
            $d[$k] = array_values(array_filter(is_array($instants) ? $instants : [], fn ($t): bool => is_int($t) && $t > $maintenant - IZR_FORMATION_FENETRE));
            if (!$d[$k]) {
                unset($d[$k]);
            }
        }
        if (count($d[$cle] ?? []) >= IZR_FORMATION_ESSAIS_MAX) {
            return false;
        }
        $d[$cle][] = $maintenant;
        @file_put_contents($fichier, json_encode($d));
        @chmod($fichier, 0600);
        return true;
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

$magasin = (string) ($_GET['magasin'] ?? '');
$magasin = isset($magasins[$magasin]) ? $magasin : '';
$prenom = $nom = $email = '';
$reponses = [];
$erreurs = [];
$note = null;
$fautes = [];
$reussi = false;
$envoye = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $magasin = $champ('magasin', 80);
    $prenom = $champ('prenom', 40);
    $nom = $champ('nom', 40);
    $email = strtolower($champ('email', 160));
    foreach (IZR_FORMATION_QUIZ as $i => $q) {
        $v = $_POST['q' . $i] ?? null;
        $reponses[$i] = is_string($v) && ctype_digit($v) && isset($q['r'][(int) $v]) ? (int) $v : null;
    }
    if ($champ('site_web', 50) !== '') { // champ piège : invisible, seul un robot le remplit
        http_response_code(400);
        exit;
    }
    if (!isset($magasins[$magasin])) {
        $erreurs[] = 'Choisissez votre magasin dans la liste.';
        $magasin = '';
    }
    if ($prenom === '' || $nom === '') {
        $erreurs[] = 'Indiquez votre prénom et votre nom.';
    }
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $erreurs[] = 'Indiquez une adresse e-mail valide : votre code vendeur y sera envoyé.';
    }
    if (in_array(null, $reponses, true)) {
        $erreurs[] = 'Répondez aux dix questions.';
    }
    if (($_POST['engagement'] ?? '') !== '1') {
        $erreurs[] = 'Cochez l\'engagement du vendeur pour valider votre formation.';
    }
    if (!$erreurs && !izr_formation_essai_permis()) {
        $erreurs[] = 'Trop d\'envois depuis cette connexion. Réessayez dans une heure.';
        http_response_code(429);
    }
    if (!$erreurs) {
        $note = 0;
        foreach (IZR_FORMATION_QUIZ as $i => $q) {
            if ($reponses[$i] === $q['bonne']) {
                $note++;
            } else {
                $fautes[] = $i;
            }
        }
        if ($note < IZR_FORMATION_SEUIL) {
            izr_formation_noter($magasin, $prenom, $nom, $email, $note, false, array_map(fn (int $i): int => $i + 1, $fautes));
        }
        if ($note >= IZR_FORMATION_SEUIL) {
            [$code, $erreur] = izr_conseiller_creer($magasin, $prenom . ' ' . $nom, $email, 'formation');
            if ($erreur !== '') {
                $erreurs[] = $erreur;
            } else {
                $reussi = true;
                izr_formation_noter($magasin, $prenom, $nom, $email, $note, true, array_map(fn (int $i): int => $i + 1, $fautes), $code);
                $envoye = izr_conseiller_envoyer_code($code);
                // Le magasin et la direction sont prévenus : un code créé par une personne étrangère à l'équipe se ferme en un geste.
                $destinataires = IZR_ALERTE_A;
                $compte = izr_comptes_lire()[$magasin] ?? [];
                if (($compte['valide'] ?? 0) && filter_var($compte['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    $destinataires .= ', ' . $compte['contact']['email'];
                }
                izr_courriel($destinataires, 'Nouveau vendeur formé : ' . $prenom . ' ' . $nom . ' (' . $magasins[$magasin]['nom'] . ')',
                    "Bonjour,\n\nUn vendeur vient de valider la formation IzenRide et de recevoir son code vendeur.\n\n"
                    . 'Vendeur : ' . $prenom . ' ' . $nom . "\n" . 'Adresse e-mail : ' . $email . "\n" . 'Magasin : ' . $magasins[$magasin]['nom'] . "\n"
                    . 'Résultat : ' . $note . " bonnes réponses sur 10\n\n"
                    . "Si cette personne ne fait pas partie de l'équipe du magasin, fermez son code dans l'espace pro, bloc « Vendeurs en magasin » : il ne sera plus accepté au paiement.\n\nL'équipe IzenRide\n");
                if (!$envoye) {
                    izr_alerte('code-vendeur-non-envoye', 'Un code vendeur a été créé en fin de formation, mais l\'e-mail au vendeur n\'est pas parti. Renvoyez-le depuis l\'espace pro, bloc « Vendeurs en magasin ».');
                }
            }
        }
    }
    if ($erreurs && http_response_code() === 200) {
        http_response_code(422);
    }
}
$retour = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Formation des vendeurs en magasin — IzenRide</title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#000000">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<link rel="stylesheet" href="/assets/css/fonts.css?v=20261020">
<link rel="stylesheet" href="/assets/css/site.css?v=20270102b">
<link rel="stylesheet" href="/assets/css/page.css?v=20270102b">
<style>
.fo{max-width:760px;margin:calc(68px + clamp(28px,7vw,64px)) auto clamp(48px,10vw,112px);padding:0 20px}
.fo h1{font-family:var(--body);font-weight:700;font-size:clamp(2rem,5.5vw,3rem);line-height:1.08;letter-spacing:-.03em;margin:12px 0 14px}
.fo h2{font-size:clamp(1.35rem,3.6vw,1.7rem);font-weight:700;line-height:1.2;margin:0 0 12px}
.fo h3{font-size:1.08rem;font-weight:600;margin:22px 0 6px}
.fo p,.fo li{color:#C9CED8}
.fo .lede{color:var(--mute);margin:0 0 22px}
.fo-faits{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 26px;padding:0;list-style:none}
.fo-faits li{padding:14px 16px;border:1px solid var(--line);border-radius:16px;background:var(--deck);color:var(--mute);font-size:.92rem}
.fo-faits b{display:block;color:var(--ink);font-size:1.35rem;font-weight:700;line-height:1.2}
.fo-som{padding:18px 20px;border:1px solid var(--line);border-radius:16px;background:var(--deck);margin:0 0 30px}
.fo-som ol{margin:8px 0 0;padding-left:1.3em;columns:2;column-gap:28px}
.fo-som li{margin:0 0 6px;break-inside:avoid}
.fo-som a{color:var(--glow)}
.fo-mod{padding:26px 0;border-top:1px solid var(--line)}
.fo-num{display:block;font-size:.8rem;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:var(--glow);margin:0 0 6px}
.fo ul,.fo ol{padding-left:1.25em}
.fo li{margin:0 0 6px}
.fo-carte{padding:16px 18px;border:1px solid var(--line);border-radius:16px;background:var(--deck);margin:14px 0}
.fo-carte>:first-child{margin-top:0}.fo-carte>:last-child{margin-bottom:0}
.fo-fort{border-color:#1F63E0;background:#07122B}
.fo-alerte{border-color:#D63030}
.fo-alerte b{color:#FF8A8A}
.fo table{width:100%;border-collapse:collapse;margin:12px 0;font-size:.97rem}
.fo th,.fo td{padding:10px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top;color:#C9CED8}
.fo th{color:var(--mute);font-weight:600;font-size:.82rem;letter-spacing:.06em;text-transform:uppercase}
.fo td b{color:var(--ink)}
.fo-defile{overflow-x:auto}
.fo-fig{margin:18px 0;display:grid;gap:8px;justify-items:center}
.fo-fig img{max-width:100%;height:auto;border:1px solid var(--line);border-radius:16px}
.fo-fig .fo-tel{max-width:300px;border-radius:28px}
.fo-fig figcaption{font-size:.9rem;color:var(--mute);text-align:center}
.fo-dial{display:grid;gap:8px;margin:12px 0}
.fo-dial p{margin:0;padding:12px 14px;border-radius:12px;background:var(--deck);border:1px solid var(--line)}
.fo-dial .c{border-left:3px solid var(--mute)}
.fo-dial .v{border-left:3px solid #2F7BFF}
.fo-dial b{color:var(--ink)}
.fo-quiz fieldset{margin:0 0 18px;padding:16px 18px;border:1px solid var(--line);border-radius:16px;background:var(--deck)}
.fo-quiz legend{padding:0 6px;font-weight:600;color:var(--ink)}
.fo-quiz .faux{border-color:#D63030}
.fo-quiz label.rep{display:flex;gap:12px;align-items:flex-start;min-height:44px;padding:8px 0;color:#C9CED8}
.fo-quiz input[type=radio],.fo-quiz input[type=checkbox]{flex:none;width:22px;height:22px;margin-top:2px;accent-color:#1F63E0}
.fo-champs{display:grid;grid-template-columns:minmax(0,1fr);gap:8px;margin:0 0 22px}
.fo-champs label{font-size:.95rem;color:var(--mute)}
.fo-champs input,.fo-champs select{min-height:48px;padding:0 12px;border:1px solid #2A2E38;border-radius:12px;background:#000;color:var(--ink);font:inherit;max-width:100%}
.fo-deux{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.fo-deux>div{display:grid;gap:8px}
.fo-msg{padding:14px 16px;border-radius:12px;margin:0 0 18px}
.fo-msg.err{border:1px solid #D63030;color:#FFB4B4}
.fo-msg.ok{border:1px solid #1F63E0;background:#07122B}
.fo-msg ul{margin:6px 0 0}
.fo-piege{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.fo .btn{min-height:52px;justify-content:center;cursor:pointer;font:inherit;font-weight:600;width:100%}
.fo ul.fo-faits{padding:0}.fo-champs input,.fo-champs select{width:100%;box-sizing:border-box;text-overflow:ellipsis}
@media (max-width:560px){.fo-som ol{columns:1}.fo-deux{grid-template-columns:1fr}}
</style>
</head>
<body class="page">
<a class="skip" href="#contenu">Aller au contenu</a>
<header class="top solid">
  <div class="wrap">
    <a class="brand" href="/" aria-label="IzenRide, accueil"><img src="/assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a>
    <a class="btn btn-primary" href="#validation">Passer le questionnaire</a>
  </div>
</header>
<main id="contenu">
<div class="fo">

<?php if ($reussi) : ?>
  <span class="kicker">Formation validée</span>
  <h1>Bravo <?= $h($prenom) ?>, vous êtes vendeur IzenRide</h1>
  <div class="fo-msg ok" role="status">
    <p><b><?= $note ?> bonnes réponses sur 10.</b>
<?php if ($envoye) : ?>
    Votre code vendeur vient d'être envoyé à <b><?= $h($email) ?></b>. Pensez à regarder dans les courriers indésirables s'il n'arrive pas dans les cinq minutes.</p>
<?php else : ?>
    Votre code vendeur est créé, mais l'e-mail n'a pas pu partir. Le responsable de votre magasin peut vous le renvoyer depuis son espace pro, ou écrivez à <a href="mailto:support@izenride.fr">support@izenride.fr</a>.</p>
<?php endif; ?>
  </div>
  <h2>Vos trois réflexes, dès aujourd'hui</h2>
  <ol>
    <li>Notez votre code dans votre téléphone : vous le donnerez à chaque client.</li>
    <li>Montrez le sticker IzenRide du comptoir, et laissez le client scanner et payer lui-même.</li>
    <li>Rappelez-lui de créer son compte avec la même adresse e-mail que celle du paiement.</li>
  </ol>
  <p>Votre magasin : <b><?= $h($magasins[$magasin]['nom']) ?></b>. Votre code ne fonctionne que sur le QR code de ce magasin.</p>
  <p><a class="btn btn-primary" href="/formation-vendeurs.php">Relire la formation</a></p>
<?php else : ?>

  <span class="kicker">Formation des vendeurs en magasin</span>
  <h1>Vendre IzenRide Premium en magasin</h1>
  <p class="lede">Vingt minutes pour tout savoir : l'application, l'offre réservée à vos clients, le parcours de paiement, votre code vendeur et votre rétrocommission. À la fin, un questionnaire de dix questions ; votre code vendeur vous est envoyé par e-mail dès que vous le réussissez.</p>
  <ul class="fo-faits">
    <li><b>20 min</b>de lecture</li>
    <li><b>8 modules</b>puis 10 questions</li>
    <li><b>8 sur 10</b>pour valider</li>
    <li><b>5 %</b>pour vous sur vos ventes</li>
  </ul>

<?php if ($retour && $erreurs) : ?>
  <div class="fo-msg err" role="alert"><b>Votre envoi n'a pas pu être validé.</b><ul><?php foreach ($erreurs as $e) : ?><li><?= $h($e) ?></li><?php endforeach; ?></ul><p><a href="#validation">Reprendre le questionnaire</a></p></div>
<?php elseif ($note !== null && !$reussi) : ?>
  <div class="fo-msg err" role="alert"><b><?= $note ?> bonnes réponses sur 10 : il en faut <?= IZR_FORMATION_SEUIL ?>.</b> Les questions à revoir sont encadrées en rouge dans le questionnaire. Relisez les modules concernés, puis réessayez : vous pouvez recommencer autant de fois que nécessaire. <a href="#validation">Reprendre le questionnaire</a></div>
<?php endif; ?>

<?php if ($magasin !== '') : ?>
  <div class="fo-carte fo-fort"><p><b>Votre magasin : <?= $h($magasins[$magasin]['nom']) ?>.</b> Il est déjà sélectionné pour votre questionnaire. <a href="/formation-vendeurs.php">Changer de magasin</a></p></div>
<?php else : ?>
  <form class="fo-carte fo-fort fo-quiz" method="get" action="/formation-vendeurs.php" id="choix-magasin">
    <div class="fo-champs" style="margin:0"><label for="fo-choix"><b style="color:var(--ink)">Commencez par choisir votre magasin</b></label>
      <select id="fo-choix" name="magasin" required><option value="">Choisir mon magasin</option>
<?php $listeMagasins(''); ?>
      </select>
      <button class="btn btn-primary" type="submit">Commencer la formation</button></div>
  </form>
<?php endif; ?>

  <nav class="fo-som" aria-label="Sommaire"><b>Sommaire</b>
    <ol>
      <li><a href="#m1">IzenRide en deux minutes</a></li>
      <li><a href="#m2">Gratuit ou Premium</a></li>
      <li><a href="#m3">L'offre réservée à vos clients</a></li>
      <li><a href="#m4">Le parcours du client, pas à pas</a></li>
      <li><a href="#m5">Votre code vendeur et vos 5 %</a></li>
      <li><a href="#m6">Bien vendre : la méthode</a></li>
      <li><a href="#m7">Répondre aux objections</a></li>
      <li><a href="#m8">Après la vente et règles du vendeur</a></li>
      <li><a href="#validation">Questionnaire et code vendeur</a></li>
    </ol>
  </nav>

  <section class="fo-mod" id="m1"><span class="fo-num">Module 1</span>
    <h2>IzenRide en deux minutes</h2>
    <p>IzenRide est l'application des motards : un GPS pensé pour la moto, une communauté pour rouler ensemble, et des outils de sécurité sur la route. Elle se télécharge gratuitement sur iPhone et sur Android.</p>
    <div class="fo-defile"><table>
      <thead><tr><th>Pilier</th><th>Ce que le motard y trouve</th></tr></thead>
      <tbody>
        <tr><td><b>GPS moto</b></td><td>Guidage vocal virage par virage, itinéraires à étapes et cartes hors ligne.</td></tr>
        <tr><td><b>Sorties et communauté</b></td><td>Balades et rassemblements près de chez lui, groupes et messagerie.</td></tr>
        <tr><td><b>Sécurité</b></td><td>Alerte SOS aux membres à proximité et partage de trajet en direct.</td></tr>
      </tbody>
    </table></div>
    <div class="fo-carte"><p><b>À retenir.</b> Votre client est déjà motard, il sort de votre magasin avec un casque ou une veste : IzenRide est la suite logique de son achat. Vous ne lui vendez pas un logiciel, vous lui proposez de mieux rouler.</p></div>
  </section>

  <section class="fo-mod" id="m2"><span class="fo-num">Module 2</span>
    <h2>Gratuit ou Premium : ce qui change vraiment</h2>
    <p>L'application est complète en version gratuite. Le Premium ajoute des avantages pour ceux qui veulent profiter à fond de la communauté.</p>
    <div class="fo-defile"><table>
      <thead><tr><th>Fonction</th><th>Gratuit</th><th>Premium</th></tr></thead>
      <tbody>
        <tr><td>Guidage GPS virage par virage</td><td><b>Inclus</b></td><td><b>Inclus</b></td></tr>
        <tr><td>Super-likes</td><td>1 par jour</td><td><b>5 par jour</b></td></tr>
        <tr><td>Filtres de recherche avancés</td><td>Non</td><td><b>Oui</b></td></tr>
        <tr><td>Voir les profils qui vous ont aimé</td><td>Non</td><td><b>Oui</b></td></tr>
        <tr><td>Voir les motards à proximité sur la carte</td><td>Non</td><td><b>Oui</b></td></tr>
        <tr><td>Historique de position</td><td>Limité</td><td><b>Jusqu'à 30 jours</b></td></tr>
      </tbody>
    </table></div>
    <div class="fo-carte fo-alerte"><p><b>Ne dites jamais que le GPS est payant.</b> Le guidage est gratuit pour tous les membres. Promettre le contraire, c'est un client déçu, un remboursement, et une rétrocommission qui disparaît.</p></div>
  </section>

  <section class="fo-mod" id="m3"><span class="fo-num">Module 3</span>
    <h2>L'offre réservée à vos clients</h2>
    <p>Vos clients bénéficient d'un tarif partenaire, qu'ils ne trouvent pas dans l'application. C'est votre meilleur argument.</p>
    <div class="fo-defile"><table>
      <thead><tr><th>Forfait</th><th>Tarif public</th><th>Chez vous</th><th>Remise</th></tr></thead>
      <tbody>
        <tr><td><b>Mensuel</b></td><td>9,99 € par mois</td><td><b>6,99 € par mois</b>, après 7 jours d'essai gratuit</td><td>-30 %</td></tr>
        <tr><td><b>Annuel</b></td><td>79,99 € par an</td><td><b>59,99 € par an</b>, soit 5,00 € par mois</td><td>-25 %</td></tr>
      </tbody>
    </table></div>
    <h3>Ce qu'il faut savoir dire</h3>
    <ul>
      <li><b>L'essai de 7 jours</b> ne concerne que le mensuel. Une carte est demandée, mais rien n'est prélevé pendant l'essai.</li>
      <li><b>Le tarif partenaire est conservé</b> à chaque renouvellement, tant que le client ne résilie pas.</li>
      <li><b>L'abonnement se renouvelle tout seul</b>, chaque mois ou chaque année. Dites-le clairement : un client prévenu ne se plaint pas.</li>
      <li><b>La résiliation se fait en ligne</b>, à tout moment. L'accès reste ouvert jusqu'à la fin de la période payée.</li>
      <li><b>Le client peut se rétracter pendant 14 jours</b> : il est alors remboursé.</li>
    </ul>
  </section>

  <section class="fo-mod" id="m4"><span class="fo-num">Module 4</span>
    <h2>Le parcours du client, pas à pas</h2>
    <p>Tout se passe sur le téléphone du client, en moins de deux minutes. Vous l'accompagnez, vous ne touchez pas à son téléphone.</p>
    <ol>
      <li><b>Il scanne le sticker IzenRide</b> du comptoir ou de l'affiche, avec l'appareil photo de son téléphone.</li>
      <li><b>La page de votre magasin s'ouvre</b> : elle affiche le nom du magasin et les deux forfaits, avec le tarif public barré.</li>
      <li><b>Il saisit votre code vendeur</b> dans le premier cadre. C'est le moment clé : dictez-lui votre code.</li>
      <li><b>Il choisit son forfait</b>, mensuel ou annuel.</li>
      <li><b>Il paie sur la page sécurisée de Stripe</b>, avec sa carte et son adresse e-mail.</li>
      <li><b>Il télécharge l'application et crée son compte</b> avec la même adresse e-mail : c'est elle qui rattache son Premium à son compte.</li>
    </ol>
    <figure class="fo-fig"><img class="fo-tel" src="/assets/img/formation/page-client.jpg" alt="La page ouverte par le QR code : un cadre « Code vendeur », puis les forfaits mensuel et annuel avec leur tarif public barré." width="390" height="1180" loading="lazy"><figcaption>Ce que voit le client après avoir scanné le QR code de votre magasin.</figcaption></figure>
    <div class="fo-carte fo-fort"><p><b>L'adresse e-mail est la clé.</b> Si le client paie avec une adresse et crée son compte avec une autre, son Premium ne s'active pas. Faites-lui répéter : « même adresse e-mail pour le paiement et pour le compte ».</p></div>
  </section>

  <section class="fo-mod" id="m5"><span class="fo-num">Module 5</span>
    <h2>Votre code vendeur et vos 5 %</h2>
    <p>Votre code est personnel : six caractères, lettres et chiffres, par exemple « K7M 2QF ». Vous le recevez par e-mail dès que vous réussissez le questionnaire en bas de cette page.</p>
    <h3>Les quatre règles du code</h3>
    <ul>
      <li><b>Il se donne à chaque client</b>, avant qu'il choisisse son forfait.</li>
      <li><b>Il ne peut pas être ajouté après le paiement.</b> Sans code, la vente revient au magasin seul.</li>
      <li><b>Il ne fonctionne que sur le QR code de votre magasin.</b></li>
      <li><b>Il ne se prête pas.</b> Chaque vendeur a le sien.</li>
    </ul>
    <h3>Votre rétrocommission</h3>
    <p>Vous recevez <b>5 % des montants encaissés avec votre code</b>, remboursements déduits. Elle vous est versée par votre magasin, à partir du relevé qu'il reçoit chaque mois et chaque année.</p>
    <div class="fo-defile"><table>
      <thead><tr><th>Vente</th><th>Encaissé</th><th>Pour vous</th></tr></thead>
      <tbody>
        <tr><td>Un forfait annuel</td><td>59,99 €</td><td><b>3,00 €</b></td></tr>
        <tr><td>Un forfait mensuel, chaque mois où le client reste abonné</td><td>6,99 € par mois</td><td><b>0,35 € par mois</b></td></tr>
        <tr><td>Un mensuel gardé un an</td><td>83,88 €</td><td><b>4,19 €</b></td></tr>
        <tr><td>Dix annuels et dix mensuels gardés un an</td><td>1 438,70 €</td><td><b>71,94 €</b></td></tr>
      </tbody>
    </table></div>
    <div class="fo-carte"><p><b>La qualité paie plus que la quantité.</b> Un mensuel ne vous rapporte que si le client reste abonné, et un remboursement retire votre part. Un client bien informé, qui sait ce qu'il achète, vaut plus que trois clients pressés. Votre magasin voit vos ventes, mais aussi vos résiliations.</p></div>
    <figure class="fo-fig"><img src="/assets/img/formation/suivi-vendeurs.jpg" alt="Le tableau « Vendeurs en magasin » de l'espace pro : pour chaque vendeur, son code, ses forfaits et le montant encaissé." width="750" height="475" loading="lazy"><figcaption>Le suivi que voit le responsable de votre magasin (exemple fictif).</figcaption></figure>
  </section>

  <section class="fo-mod" id="m6"><span class="fo-num">Module 6</span>
    <h2>Bien vendre : la méthode en quatre temps</h2>
    <h3>1. Repérer le bon moment</h3>
    <p>À l'encaissement, pendant l'essayage d'un casque, ou quand le client parle d'une balade, d'un voyage ou d'un nouveau permis. Jamais quand il est pressé.</p>
    <h3>2. Poser une question, pas réciter un argumentaire</h3>
    <ul>
      <li>« Vous roulez plutôt seul ou en groupe ? »</li>
      <li>« Vous utilisez quoi comme GPS sur la moto ? »</li>
      <li>« Vous connaissez les sorties organisées dans le coin ? »</li>
    </ul>
    <h3>3. Présenter en trente secondes</h3>
    <div class="fo-carte"><p>« IzenRide, c'est un GPS fait pour la moto, gratuit, avec les sorties et les motards autour de vous. Et en passant par notre magasin, vous avez le Premium à 6,99 € au lieu de 9,99 €, avec une semaine d'essai gratuite. Vous scannez le sticker, ça prend une minute. »</p></div>
    <h3>4. Accompagner jusqu'au bout</h3>
    <p>Montrez le sticker, donnez votre code, et restez à côté du client pendant qu'il paie. Terminez toujours par : « Créez votre compte avec la même adresse e-mail. »</p>
    <h3>Quel forfait conseiller ?</h3>
    <ul>
      <li><b>Le client veut essayer sans risque</b> : le mensuel, pour ses 7 jours d'essai.</li>
      <li><b>Le client roule toute l'année</b> : l'annuel, à 5,00 € par mois, le plus avantageux.</li>
    </ul>
  </section>

  <section class="fo-mod" id="m7"><span class="fo-num">Module 7</span>
    <h2>Répondre aux objections</h2>
    <div class="fo-dial"><p class="c"><b>Client :</b> « J'ai déjà un GPS sur mon téléphone. »</p><p class="v"><b>Vous :</b> « Celui-ci est fait pour la moto, et il est gratuit : vous pouvez garder les deux. Le Premium, c'est pour la communauté : voir les motards autour de vous et les sorties. »</p></div>
    <div class="fo-dial"><p class="c"><b>Client :</b> « Je ne veux pas d'un abonnement de plus. »</p><p class="v"><b>Vous :</b> « Je comprends. Vous avez sept jours d'essai gratuits sur le mensuel, et vous résiliez en ligne en deux clics, quand vous voulez. »</p></div>
    <div class="fo-dial"><p class="c"><b>Client :</b> « C'est trop cher. »</p><p class="v"><b>Vous :</b> « En passant par nous, c'est 6,99 € au lieu de 9,99 €. Et l'annuel revient à 5 € par mois. »</p></div>
    <div class="fo-dial"><p class="c"><b>Client :</b> « Je vais y réfléchir. »</p><p class="v"><b>Vous :</b> « Bien sûr. L'application est gratuite, téléchargez-la déjà. Le tarif partenaire reste disponible en scannant notre sticker, et je vous redonne mon code quand vous revenez. »</p></div>
    <div class="fo-dial"><p class="c"><b>Client :</b> « Je n'aime pas donner ma carte sur Internet. »</p><p class="v"><b>Vous :</b> « Le paiement passe par Stripe, un service de paiement sécurisé. Ni le magasin ni IzenRide ne voient votre carte. »</p></div>
    <div class="fo-dial"><p class="c"><b>Client :</b> « Et si ça ne me plaît pas ? »</p><p class="v"><b>Vous :</b> « Vous avez quatorze jours pour vous rétracter et être remboursé, et vous pouvez résilier à tout moment ensuite. »</p></div>
    <div class="fo-carte"><p><b>Un « non » reste un « non ».</b> N'insistez pas. Un client forcé résilie, se fait rembourser et garde un mauvais souvenir du magasin.</p></div>
  </section>

  <section class="fo-mod" id="m8"><span class="fo-num">Module 8</span>
    <h2>Après la vente, et les règles du vendeur</h2>
    <h3>Les questions qui reviennent</h3>
    <ul>
      <li><b>« Mon Premium n'apparaît pas. »</b> Vérifiez qu'il a créé son compte avec l'adresse e-mail du paiement. Sinon, il écrit à <a href="mailto:support@izenride.fr">support@izenride.fr</a> en indiquant cette adresse.</li>
      <li><b>« Comment je résilie ? »</b> Depuis son espace client : le lien « Gérer ou résilier mon abonnement » est sur la page du QR code et dans son e-mail de confirmation.</li>
      <li><b>« Où est ma facture ? »</b> Dans le même espace client, et dans le reçu envoyé par e-mail.</li>
      <li><b>« Je veux être remboursé. »</b> Pendant quatorze jours, il écrit à IZEN RIDE depuis l'adresse e-mail du paiement.</li>
    </ul>
    <h3>Ce que vous ne faites jamais</h3>
    <div class="fo-carte fo-alerte">
      <ul>
        <li><b>Saisir la carte bancaire d'un client</b>, ou payer à sa place.</li>
        <li><b>Prendre un forfait vous-même</b> pour faire monter vos ventes.</li>
        <li><b>Prêter votre code</b> ou utiliser celui d'un collègue.</li>
        <li><b>Diffuser le QR code ou votre code</b> sur Internet ou les réseaux sociaux : ils sont réservés aux clients présents en magasin.</li>
        <li><b>Promettre une fonction qui n'existe pas</b>, ou cacher que l'abonnement se renouvelle.</li>
      </ul>
    </div>
    <p>Un code utilisé en dehors de ces règles est fermé, et les ventes concernées ne donnent droit à aucune rétrocommission.</p>
  </section>

  <section class="fo-mod" id="validation"><span class="fo-num">Validation</span>
    <h2>Questionnaire et code vendeur</h2>
    <p>Dix questions, une seule bonne réponse à chaque fois. Il faut <?= IZR_FORMATION_SEUIL ?> bonnes réponses. Vous pouvez recommencer autant de fois que nécessaire.</p>
    <form class="fo-quiz" method="post" action="/formation-vendeurs.php#validation">
      <div class="fo-champs">
        <label for="fo-magasin">Votre magasin</label>
        <select id="fo-magasin" name="magasin" required>
          <option value="">Choisir mon magasin</option>
<?php $listeMagasins($magasin); ?>
        </select>
        <div class="fo-deux">
          <div><label for="fo-prenom">Votre prénom</label><input id="fo-prenom" name="prenom" type="text" required maxlength="40" autocomplete="given-name" value="<?= $h($prenom) ?>"></div>
          <div><label for="fo-nom">Votre nom</label><input id="fo-nom" name="nom" type="text" required maxlength="40" autocomplete="family-name" value="<?= $h($nom) ?>"></div>
        </div>
        <label for="fo-email">Votre adresse e-mail (votre code vendeur y sera envoyé)</label>
        <input id="fo-email" name="email" type="email" required maxlength="160" autocomplete="email" value="<?= $h($email) ?>">
        <div class="fo-piege" aria-hidden="true"><label for="fo-site">Ne pas remplir</label><input id="fo-site" name="site_web" type="text" tabindex="-1" autocomplete="off"></div>
      </div>
<?php foreach (IZR_FORMATION_QUIZ as $i => $q) : ?>
      <fieldset<?= in_array($i, $fautes, true) ? ' class="faux"' : '' ?>>
        <legend><?= $i + 1 ?>. <?= $h($q['q']) ?><?= in_array($i, $fautes, true) ? ' (à revoir)' : '' ?></legend>
<?php foreach ($q['r'] as $j => $r) : ?>
        <label class="rep"><input type="radio" name="q<?= $i ?>" value="<?= $j ?>" required<?= ($reponses[$i] ?? null) === $j ? ' checked' : '' ?>> <span><?= $h($r) ?></span></label>
<?php endforeach; ?>
      </fieldset>
<?php endforeach; ?>
      <fieldset>
        <legend>L'engagement du vendeur</legend>
        <label class="rep"><input type="checkbox" name="engagement" value="1" required<?= ($_POST['engagement'] ?? '') === '1' ? ' checked' : '' ?>> <span>Je m'engage à présenter l'offre honnêtement, à laisser le client payer lui-même, à ne pas prêter mon code et à ne l'utiliser que dans mon magasin.</span></label>
      </fieldset>
      <button class="btn btn-primary" type="submit">Valider ma formation et recevoir mon code vendeur</button>
      <p class="qr-note" style="margin-top:14px;font-size:.9rem;color:var(--mute)">Votre prénom, votre nom et votre adresse e-mail servent à créer votre code vendeur et sont visibles, avec la date et le résultat de votre formation, de votre magasin, de votre enseigne et d'IZEN RIDE. Un essai non réussi est effacé au bout de douze mois. <a href="/confidentialite.html">Confidentialité</a>.</p>
    </form>
  </section>
<?php endif; ?>

</div>
</main>
</body>
</html>
