<?php
/**
 * Page ouverte par le QR code d'un magasin : /m/<identifiant>-<année> (réécrit par .htaccess).
 * Un QR code imprimé ne peut pas expirer tout seul : c'est cette page qui applique sa validité.
 */
declare(strict_types=1);

const IZR_PRO = true;
require __DIR__ . '/espace-pro-lib.php';
require_once __DIR__ . '/espace-pro-conseillers.php';
const IZR_FUSEAU_QR = 'Europe/Paris'; // la validité s'entend à l'heure française, celle des magasins
// Campagnes : année du QR code => [premier jour, lendemain du dernier jour]
// Les QR codes 2027 sont ouverts depuis le 29 décembre 2026 (ouverture anticipée, à la demande de la direction)
// et valent jusqu'au 1er janvier 2028 inclus : ils expirent le 2 janvier 2028 à 0 h.
const IZR_QR_CAMPAGNES = ['2027' => ['2026-12-29', '2028-01-02']];

/*
 * Les forfaits Premium proposés après un scan (prix du contrat avec le groupe Maxxess · Moto Axxe).
 * 'lien' est le lien de paiement Stripe du compte IZENRIDE. TANT QU'UN LIEN EST VIDE, LES FORFAITS NE S'AFFICHENT PAS :
 * la page reste celle d'aujourd'hui. Ne remplir les liens que lorsque (1) le compte Stripe encaisse, (2) le Premium
 * est bien accordé au compte du client après paiement, (3) les CGV couvrent ces forfaits.
 * Le magasin est transmis à Stripe par client_reference_id : chaque vente porte l'identifiant du QR code scanné.
 */
const IZR_QR_FORFAITS = [
    'mensuel' => ['nom' => 'Mensuel', 'officiel' => '9,99 €', 'remise' => '-30&nbsp;%', 'prix' => '6,99 €', 'periode' => 'par mois', 'lien' => 'https://buy.stripe.com/3cIbIUcET3Ty5h4aT75J600',
        'detail' => '7 jours d\'essai gratuits, puis 6,99&nbsp;€ TTC par mois au lieu de 9,99&nbsp;€. Reconduit chaque mois, résiliable à tout moment.'],
    'annuel' => ['nom' => 'Annuel', 'officiel' => '79,99 €', 'remise' => '-25&nbsp;%', 'prix' => '59,99 €', 'periode' => 'par an', 'lien' => 'https://buy.stripe.com/aFa14g34jbm09xk4uJ5J601',
        'detail' => '59,99&nbsp;€ TTC par an au lieu de 79,99&nbsp;€. Reconduit chaque année, résiliable à tout moment.'],
];

// L'espace client Stripe : le client y saisit son adresse e-mail et reçoit un lien pour résilier en ligne,
// changer de carte ou retrouver ses factures. La résiliation prend effet à la fin de la période payée.
const IZR_QR_ESPACE_CLIENT = 'https://billing.stripe.com/p/login/3cIbIUcET3Ty5h4aT75J600';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$annuaire = require __DIR__ . '/espace-pro-annuaire.php';
$code = (string) ($_GET['code'] ?? '');
$annee = substr($code, -4);
$id = substr($code, 0, -5);
$magasin = $annuaire[$id] ?? null;
if (!preg_match('/^[a-z0-9-]+-\d{4}$/', $code) || !isset(IZR_QR_CAMPAGNES[$annee]) || $magasin === null || $magasin['type'] !== 'magasin') {
    http_response_code(404);
    readfile(__DIR__ . '/404.html');
    exit;
}
$fuseau = new DateTimeZone(IZR_FUSEAU_QR);
$debut = new DateTimeImmutable(IZR_QR_CAMPAGNES[$annee][0], $fuseau);
$fin = new DateTimeImmutable(IZR_QR_CAMPAGNES[$annee][1], $fuseau);
$maintenant = new DateTimeImmutable('now', $fuseau);
$etat = $maintenant < $debut ? 'avant' : ($maintenant >= $fin ? 'apres' : 'valide');
$nom = htmlspecialchars($magasin['nom'], ENT_QUOTES, 'UTF-8');
$forfaitsOuverts = !in_array('', array_column(IZR_QR_FORFAITS, 'lien'), true);
// Le choix d'un forfait passe par cette page : elle contrôle le code vendeur, puis envoie le client vers le paiement.
// Le code voyage dans la référence du paiement (« magasin__CODE ») : Stripe la rend telle quelle au site.
$codeVendeurSaisi = '';
$erreurVendeur = '';
if ($etat === 'valide' && $forfaitsOuverts && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $formule = (string) ($_POST['formule'] ?? '');
    $codeVendeurSaisi = trim(substr((string) ($_POST['code_vendeur'] ?? ''), 0, 20));
    $codeVendeur = izr_code_vendeur_propre($codeVendeurSaisi);
    $sansCode = ($_POST['sans_code'] ?? '') === '1';
    if (!isset(IZR_QR_FORFAITS[$formule])) {
        $erreurVendeur = 'Choisissez un forfait.';
    } elseif ($codeVendeurSaisi === '' && !$sansCode) {
        $erreurVendeur = "Saisissez le code vendeur donné par votre vendeur, ou cochez «\u{00A0}Je n'ai pas de code vendeur\u{00A0}».";
    } elseif ($codeVendeurSaisi !== '' && ($codeVendeur === '' || !izr_code_vendeur_valide($codeVendeur, $id))) {
        $erreurVendeur = 'Ce code vendeur n\'est pas reconnu dans ce magasin. Vérifiez-le avec votre vendeur : six caractères, lettres et chiffres.';
    } else {
        $lien = IZR_QR_FORFAITS[$formule]['lien'];
        header('Cache-Control: no-store');
        header('Location: ' . $lien . (strpos($lien, '?') === false ? '?' : '&') . 'client_reference_id=' . rawurlencode($id . ($codeVendeurSaisi !== '' ? '__' . $codeVendeur : '')) . '&locale=fr', true, 303);
        exit;
    }
    http_response_code(422);
}
if ($etat !== 'valide') {
    http_response_code(410);
} else {
    // Un scan = une ouverture de la page pendant la validité, hors robots et préchargements.
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $prechargement = stripos(($_SERVER['HTTP_SEC_PURPOSE'] ?? '') . ($_SERVER['HTTP_PURPOSE'] ?? '') . ($_SERVER['HTTP_X_MOZ'] ?? ''), 'pre') !== false;
    $robot = $agent === '' || preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|curl|wget|python|monitor|headless/i', $agent) === 1;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !$prechargement && !$robot) {
        izr_scan_noter($id, preg_match('/iPhone|iPad|iPod/i', $agent) === 1 ? 'ios' : (stripos($agent, 'Android') !== false ? 'android' : 'autre'));
    }
}
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $nom ?> vous invite sur IzenRide</title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#000000">
<meta name="apple-itunes-app" content="app-id=6476877458">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<link rel="preload" href="/assets/fonts/barlow-latin-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/assets/css/fonts.css?v=20261020">
<link rel="stylesheet" href="/assets/css/site.css?v=20270102b">
<link rel="stylesheet" href="/assets/css/page.css?v=20270102b">
<style>
.qr-accueil{max-width:35rem;margin:calc(4.25rem + clamp(2.5rem,10vw,6rem)) auto clamp(3rem,10vw,7rem);padding:0 1.25rem;text-align:center}
.qr-accueil h1{font-family:var(--body);font-weight:700;font-size:clamp(2.2rem,6vw,3.2rem);line-height:1.05;letter-spacing:-.03em;margin:.875rem 0 1rem}
.qr-accueil .lede{color:var(--mute);margin:0 0 2rem}
.qr-accueil .btn{min-height:3.25rem;justify-content:center}
.qr-accueil .qr-note{margin:1.5rem 0 0;font-size:.95rem;color:var(--mute)}
.qr-note a{padding-block:.8125rem}
.qr-forfaits{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13.75rem),1fr));gap:.875rem;text-align:left}
.qr-forfait{display:flex;flex-direction:column;gap:.5rem;padding:1.25rem;border:1px solid var(--line);border-radius:1rem;background:var(--deck)}
.qr-forfait h2{margin:0;font-size:1.1rem;font-weight:600}
.qr-officiel{margin:0;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;color:var(--mute)}
.qr-officiel s{font-size:1.15rem}
.qr-remise{padding:2px .5rem;border:1px solid var(--line);border-radius:.5rem;font-size:.85rem;font-weight:600;color:var(--ink)}
.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.qr-prix{margin:0;color:var(--mute)}
.qr-prix b{font-size:2rem;font-weight:700;color:var(--ink)}
.qr-detail{margin:0 0 .5rem;font-size:.95rem;color:var(--mute);flex:1}
.qr-choix{display:grid;grid-template-columns:minmax(0,1fr);gap:.875rem;text-align:left}
.qr-vendeur{display:grid;grid-template-columns:minmax(0,1fr);gap:.375rem;padding:1.25rem;border:1px solid var(--line);border-radius:1rem;background:var(--deck)}
.qr-vendeur>label{font-weight:600;font-size:1.05rem}
.qr-aide{margin:0;font-size:.9rem;color:var(--mute)}
.qr-vendeur input[type=text]{width:100%;min-width:0;min-height:3.25rem;padding:0 .875rem;border:1px solid var(--line);border-radius:.75rem;background:#000;color:var(--ink);font:inherit;font-size:1.25rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase}
.qr-vendeur input[type=text]:focus-visible{outline:2px solid var(--glow,#6FA6FF);outline-offset:.1875rem}
.qr-vendeur input[aria-invalid=true]{border-color:#F04A4A}
.qr-sans{display:flex;align-items:center;gap:.625rem;min-height:2.75rem;font-size:.95rem;color:var(--mute)}
.qr-sans input{width:1.375rem;height:1.375rem;accent-color:#1F63E0}
.qr-erreur{margin:0;padding:.75rem .875rem;border:1px solid #F04A4A;border-radius:.75rem;color:#FFB4B4;font-size:.95rem}
.qr-forfait .btn{width:100%;cursor:pointer;font:inherit;font-weight:600}
</style>
</head>
<body class="page">
<a class="skip" href="#contenu">Aller au contenu</a>

<header class="top solid">
  <div class="wrap">
    <a class="brand" href="/" aria-label="IzenRide, accueil"><img src="/assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a>
    <nav class="nav" id="menu" popover aria-label="Navigation principale">
      <a href="/gps-moto-gratuit.html">GPS moto</a>
      <a href="/communaute-moto.html">Communauté</a>
      <a href="/sorties-moto.html">Sorties</a>
      <a href="/securite-moto.html">Sécurité</a>
      <a href="/balades-moto-provence.html">Balades</a>
      <a href="/espace-pro.html">Espace pro</a>
    </nav>
    <a class="btn btn-primary" href="/#telecharger">Télécharger</a>
    <button class="menu-b" type="button" popovertarget="menu" aria-label="Menu"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path class="ferme" d="M4 7h16M4 12h16M4 17h16"/><path class="ouvert" d="m6 6 12 12M18 6 6 18"/></svg></button>
  </div>
</header>

<main id="contenu">
  <section class="qr-accueil" aria-labelledby="page-title">
<?php if ($etat === 'valide') : ?>
    <span class="kicker">De la part de <?= $nom ?></span>
    <h1 id="page-title">Bienvenue sur IzenRide</h1>
    <p class="lede">Le GPS et la communauté des motards : itinéraires, sorties entre motards et sécurité sur la route.</p>
<?php if ($forfaitsOuverts) : ?>
    <form class="qr-choix" method="post" action="/m/<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>#forfaits" id="forfaits">
<?php if ($erreurVendeur !== '') : ?>
      <p class="qr-erreur" role="alert" id="erreur-vendeur"><?= htmlspecialchars($erreurVendeur, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
      <div class="qr-vendeur">
        <label for="code-vendeur">Code vendeur</label>
        <p class="qr-aide" id="aide-vendeur">Votre vendeur vous donne son code : six caractères, par exemple «&nbsp;K7M&nbsp;2QF&nbsp;».</p>
        <input id="code-vendeur" name="code_vendeur" type="text" inputmode="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="12" value="<?= htmlspecialchars($codeVendeurSaisi, ENT_QUOTES, 'UTF-8') ?>" aria-describedby="aide-vendeur<?= $erreurVendeur !== '' ? ' erreur-vendeur' : '' ?>"<?= $erreurVendeur !== '' ? ' aria-invalid="true"' : '' ?>>
        <label class="qr-sans"><input type="checkbox" name="sans_code" value="1"<?= ($_POST['sans_code'] ?? '') === '1' ? ' checked' : '' ?>> Je n'ai pas de code vendeur</label>
      </div>
      <div class="qr-forfaits" role="group" aria-label="Forfaits Premium">
<?php foreach (IZR_QR_FORFAITS as $cle => $forfait) : ?>
        <div class="qr-forfait">
          <h2><?= $forfait['nom'] ?></h2>
          <p class="qr-officiel"><span class="sr-only">Tarif officiel : </span><s><?= $forfait['officiel'] ?></s> <span class="qr-remise">Remise partenaire <?= $forfait['remise'] ?></span></p>
          <p class="qr-prix"><span class="sr-only">Prix chez votre magasin partenaire : </span><b><?= $forfait['prix'] ?></b> <?= $forfait['periode'] ?></p>
          <p class="qr-detail"><?= $forfait['detail'] ?></p>
          <button class="btn btn-primary" type="submit" name="formule" value="<?= $cle ?>">Choisir le forfait <?= mb_strtolower($forfait['nom']) ?></button>
        </div>
<?php endforeach; ?>
      </div>
    </form>
    <p class="qr-note">Paiement sécurisé par Stripe. Créez ensuite votre compte dans l'application avec la même adresse e-mail : votre Premium y est rattaché. <a href="/conditions-magasins-partenaires.html">Conditions de vente en magasin partenaire</a>.</p>
    <p class="qr-note">Déjà abonné ? <a href="<?= IZR_QR_ESPACE_CLIENT ?>" rel="noopener">Gérer ou résilier mon abonnement</a> : résiliation en ligne, moyen de paiement et factures.</p>
    <p class="qr-note"><a href="/#telecharger">Télécharger l'application sans forfait</a></p>
<?php else : ?>
    <a class="btn btn-primary" href="/#telecharger">Télécharger l'application</a>
<?php endif; ?>
<?php elseif ($etat === 'avant') : ?>
    <span class="kicker"><?= $nom ?></span>
    <h1 id="page-title">Ce QR code n'est pas encore actif</h1>
    <p class="lede">Il sera utilisable à partir du <?= $debut->format('d/m/Y') ?>.</p>
    <a class="btn btn-primary" href="/">Découvrir IzenRide</a>
<?php else : ?>
    <span class="kicker"><?= $nom ?></span>
    <h1 id="page-title">Ce QR code a expiré</h1>
    <p class="lede">Il était valable jusqu'au <?= $fin->modify('-1 day')->format('d/m/Y') ?>. Demandez le nouveau QR code à votre magasin.</p>
    <a class="btn btn-primary" href="/">Découvrir IzenRide</a>
<?php endif; ?>
  </section>
</main>
<footer>
  <div class="wrap">
    <div class="foot-row">
      <a class="brand" href="/"><img src="/assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a>
      <p class="motto">Pensé pour la route.</p>
      <div class="foot-links" aria-label="Réseaux sociaux">
        <a href="https://www.instagram.com/izenride/" rel="noopener">Instagram</a>
        <a href="https://www.tiktok.com/@IZENRIDE" rel="noopener">TikTok</a>
        <a href="https://www.youtube.com/@IZENRIDE" rel="noopener">YouTube</a>
      </div>
    </div>
    <nav class="foot-links foot-discover" aria-label="Découvrir IzenRide">
      <span class="lbl">Découvrir</span>
      <a href="/gps-moto-gratuit.html">GPS moto gratuit</a>
      <a href="/communaute-moto.html">Communauté moto</a>
      <a href="/sorties-moto.html">Sorties moto</a>
      <a href="/securite-moto.html">Sécurité à moto</a>
      <a href="/balades-moto-provence.html">Balades moto en Provence</a>
      <a href="/espace-pro.html">Espace pro</a>
    </nav>
    <nav class="foot-links" aria-label="Informations légales">
      <a href="/cgu.html">CGU</a>
      <a href="/cgv.html">CGV</a>
      <a href="/mentions-legales.html">Mentions légales</a>
      <a href="/confidentialite.html">Confidentialité</a>
      <a href="/suppression-compte.html">Supprimer mon compte</a>
      <a href="/support.html">Aide</a>
      <a href="mailto:support@izenride.fr">support@izenride.fr</a>
    </nav>
    <p>© 2026 IZEN RIDE SAS, 4 rue Massilie, 13420 Gémenos. RCS Marseille 981 848 922.</p>
  </div>
</footer>
</body>
</html>
