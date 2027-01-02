<?php
// Contenu réservé : servi uniquement par espace-pro.php après connexion.
if (!defined('IZR_PRO_OK')) { http_response_code(404); exit; }
$izrTitres = ['stats' => 'Statistiques', 'comptes' => 'Comptes', 'compte' => 'Mon compte', 'apercu' => 'Tableaux de bord', 'accueil' => 'Votre espace'];
$izrJeton = izr_h($_SESSION['jeton']);
$izrEstVendeur = $izrVue === 'accueil' && ($izrPartenaire['type'] ?? '') === 'vendeur';
if ($izrEstVendeur) {
    $izrTitres['accueil'] = 'Votre espace vendeur';
}
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $izrTitres[$izrVue] ?> — <?= $izrEstVendeur ? 'Espace vendeurs' : 'Espace pro' ?> IzenRide</title>
<link rel="canonical" href="https://izenride.fr/espace-pro.html">
<meta name="description" content="L'espace pro IzenRide pour les enseignes et les magasins moto : un QR code par magasin, un accès par enseigne et le suivi des inscriptions. Ouverture prochaine.">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#000000">
<meta property="og:type" content="website">
<meta property="og:title" content="Espace pro pour les enseignes et magasins moto — IzenRide">
<meta property="og:description" content="L'espace pro IzenRide pour les enseignes et les magasins moto : un QR code par magasin, un accès par enseigne et le suivi des inscriptions. Ouverture prochaine.">
<meta property="og:url" content="https://izenride.fr/espace-pro.html">
<meta property="og:site_name" content="IzenRide">
<meta property="og:locale" content="fr_FR">
<meta property="og:image" content="https://izenride.fr/assets/img/og-izenride.jpg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="IzenRide, l'application GPS et communauté moto">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Espace pro pour les enseignes et magasins moto — IzenRide">
<meta name="twitter:description" content="L'espace pro IzenRide pour les enseignes et les magasins moto : un QR code par magasin, un accès par enseigne et le suivi des inscriptions. Ouverture prochaine.">
<meta name="twitter:image" content="https://izenride.fr/assets/img/og-izenride.jpg">
<meta name="apple-itunes-app" content="app-id=6476877458">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="assets/img/favicon-32.png">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
<link rel="preload" href="assets/fonts/barlow-latin-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/css/fonts.css?v=20261020">
<link rel="stylesheet" href="assets/css/site.css?v=20270102b">
<link rel="stylesheet" href="assets/css/page.css?v=20270102b">
<script type="application/ld+json">{"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [{"@type": "ListItem", "position": 1, "name": "IzenRide", "item": "https://izenride.fr/"}, {"@type": "ListItem", "position": 2, "name": "Espace pro", "item": "https://izenride.fr/espace-pro.html"}]}</script>
<style>
.pro-acces{max-width:28.75rem;margin:clamp(2.5rem,8vw,6rem) auto;padding:0 1.25rem}
.pro-acces h1{font-family:var(--body);font-weight:700;font-size:clamp(2rem,4vw,2.8rem);line-height:1.05;letter-spacing:-.03em;margin:.875rem 0 .75rem}
.pro-acces .lede{color:var(--mute);margin:0 0 1.75rem}
.pro-carte{background:var(--deck);border:1px solid var(--line);border-radius:var(--r-lg);padding:1.75rem;display:flex;flex-direction:column;gap:1.125rem}
.pro-champ{display:flex;flex-direction:column;gap:.375rem}
.pro-champ label{font-size:.95rem;font-weight:500}
.pro-champ input{min-height:3rem;box-sizing:border-box;padding:0 .875rem;border:1px solid #5A6375;border-radius:.625rem;background:var(--asphalt);color:var(--ink);font:inherit}
.pro-champ input:focus{outline:2px solid var(--glow);outline-offset:2px}
.pro-carte .btn{min-height:3.125rem;justify-content:center;border:0;cursor:pointer;font:inherit;font-weight:600}
.pro-alerte{margin:0;padding:.75rem .875rem;border:1px solid var(--sos);border-radius:.625rem;background:#1A0F10;color:var(--ink);font-size:.95rem}
.pro-note{margin:0;font-size:.9rem;color:var(--mute)}
.pro-barre{border-bottom:1px solid var(--line);background:var(--deck)}
.pro-barre .wrap{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5rem 1.5rem;padding-block:.625rem;font-size:.95rem;color:var(--mute)}
.pro-barre form{margin:0}
.pro-validation{max-width:32.5rem}
.pro-validation .btn{background:var(--action);color:white}
.pro-validation h2{font-family:var(--body);font-size:1.5rem;font-weight:600;margin:0;text-transform:none;letter-spacing:-.01em}
.pro-validation h2::before{content:none}
.pro-case{display:flex;gap:.625rem;align-items:flex-start;font-size:.95rem}
.pro-case input{width:1.25rem;height:1.25rem;flex:none;margin-top:2px;accent-color:var(--action)}
.pro-vues{display:flex;flex-wrap:wrap;gap:.25rem}
.pro-vues a{display:inline-flex;align-items:center;min-height:2.75rem;padding:0 .875rem;border-radius:.625rem;color:var(--mute);font-weight:600;text-decoration:none}
.pro-vues a:hover{color:var(--ink)}
.pro-vues a[aria-current="page"]{color:var(--ink);background:var(--asphalt);box-shadow:inset 0 0 0 1px var(--line)}
.pro-vues .pro-special{color:var(--ink);box-shadow:inset 0 0 0 1px var(--signal)}
.pro-vues .pro-special:hover{background:var(--action)}
#relier{scroll-margin-top:5.25rem}
.pro-barre button{min-height:2.75rem;padding:0 1rem;border:1px solid var(--line);border-radius:.625rem;background:transparent;color:var(--ink);font:inherit;font-weight:600;cursor:pointer}
</style>
<link rel="stylesheet" href="assets/css/espace-pro.css?v=20270102b">
<script defer src="assets/js/fiches.js?v=20270102b"></script>
<?php if ($izrVue === 'apercu') : ?>
<link rel="stylesheet" href="assets/css/tableaux-de-bord.css?v=20270102b">
<script defer src="assets/js/tableaux-de-bord.js?v=20270102b"></script>
<?php endif; ?>
<?php if ($izrVue === 'stats' || $izrVue === 'accueil') : ?>
<link rel="stylesheet" href="assets/css/tableau-de-bord-2.css?v=20270102b">
<script defer src="assets/js/tableau-de-bord-2.js?v=20261227a"></script>
<?php endif; ?>
</head>
<body class="page">
<a class="skip" href="#contenu">Aller au contenu</a>

<header class="top solid">
  <div class="wrap">
    <a class="brand" href="/" aria-label="IzenRide, accueil"><img src="assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a>
    <nav class="nav" id="menu" popover aria-label="Navigation principale">
      <a href="gps-moto-gratuit.html">GPS moto</a>
      <a href="communaute-moto.html">Communauté</a>
      <a href="sorties-moto.html">Sorties</a>
      <a href="securite-moto.html">Sécurité</a>
      <a href="balades-moto-provence.html">Balades</a>
      <a href="espace-pro.html"<?= $izrEstVendeur ? '' : ' aria-current="page"' ?>>Espace pro</a>
      <a href="espace-vendeurs.html"<?= $izrEstVendeur ? ' aria-current="page"' : '' ?>>Espace vendeurs</a>
    </nav>
    <a class="btn btn-primary" href="/#telecharger">Télécharger</a>
    <button class="menu-b" type="button" popovertarget="menu" aria-label="Menu"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path class="ferme" d="M4 7h16M4 12h16M4 17h16"/><path class="ouvert" d="m6 6 12 12M18 6 6 18"/></svg></button>
  </div>
</header>


<main id="contenu">
<div class="pro-barre">
  <div class="wrap">
<?php if ($izrVue === 'accueil') : ?>
    <span>Connecté à l'espace <?= $izrEstVendeur ? 'vendeurs' : 'pro' ?> : <?= izr_h($izrPartenaire['nom']) ?>.</span>
<?php else : ?>
    <nav class="pro-vues" aria-label="Administration">
      <a href="espace-pro.html"<?= $izrVue === 'stats' ? ' aria-current="page"' : '' ?>>Statistiques</a>
      <a href="espace-pro.html?vue=comptes"<?= $izrVue === 'comptes' ? ' aria-current="page"' : '' ?>>Comptes</a>
      <a href="espace-pro.html?vue=apercu"<?= $izrVue === 'apercu' ? ' aria-current="page"' : '' ?>>Tableaux de bord</a>
      <a href="espace-pro.html?vue=compte"<?= $izrVue === 'compte' ? ' aria-current="page"' : '' ?>>Mon compte</a>
      <a class="pro-special" href="espace-pro.html?vue=commandement">Centre de commandement</a>
    </nav>
<?php endif; ?>
    <form method="post" action="espace-pro.html">
      <input type="hidden" name="jeton" value="<?= $izrJeton ?>">
      <input type="hidden" name="action" value="deconnexion">
      <button type="submit">Se déconnecter</button>
    </form>
  </div>
</div>
<?php if ($izrVue === 'stats') : ?>
<?php izr_tb_direction($_GET, $izrJeton, $izrErreurObjectif); ?>
<?php elseif ($izrVue === 'apercu') : ?>
  <nav class="tb-ecrans" aria-label="Écrans de démonstration">
<?php foreach (['enseigne' => 'Enseigne', 'magasin' => 'Magasin', 'vendeur' => 'Vendeur', 'campagne' => 'Mise en avant'] as $izrCle => $izrNom) : ?>
    <a href="espace-pro.html?vue=apercu&amp;ecran=<?= $izrCle ?>"<?= $izrEcran === $izrCle ? ' aria-current="page"' : '' ?>><?= $izrNom ?></a>
<?php endforeach; ?>
  </nav>
  <div class="tb">
<?php require __DIR__ . '/espace-pro-apercu-' . $izrEcran . '.php'; ?>
  </div>
<?php elseif ($izrVue === 'compte') : ?>
  <div class="ps">
    <div><span class="kicker">Administration IzenRide</span><h1>Mon compte</h1><p class="lede">Compte administrateur de l'espace pro</p></div>
    <form class="pro-carte pro-validation" method="post" action="espace-pro.html?vue=compte" autocomplete="off">
      <input type="hidden" name="jeton" value="<?= $izrJeton ?>">
      <input type="hidden" name="action" value="changer_mot_de_passe">
      <h2>Changer le mot de passe</h2>
      <p class="pro-note">Seule l'empreinte du nouveau mot de passe est conservée. Vous serez déconnecté et devrez vous reconnecter.</p>
<?php if ($izrErreurCompte !== '') : ?>
      <p class="pro-alerte" role="alert"><?= izr_h($izrErreurCompte) ?></p>
<?php endif; ?>
      <div class="pro-champ">
        <label for="actuel">Mot de passe actuel</label>
        <input id="actuel" name="actuel" type="password" required autocomplete="current-password">
      </div>
      <div class="pro-champ">
        <label for="nouveau">Nouveau mot de passe (14 caractères au moins)</label>
        <input id="nouveau" name="nouveau" type="password" required minlength="14" autocomplete="new-password">
      </div>
      <div class="pro-champ">
        <label for="confirmation">Nouveau mot de passe, une seconde fois</label>
        <input id="confirmation" name="confirmation" type="password" required minlength="14" autocomplete="new-password">
      </div>
      <button class="btn btn-primary" type="submit">Changer le mot de passe</button>
    </form>
<?php $izrRelie = izr_commandement_lire() !== ''; ?>
    <form class="pro-carte pro-validation" id="relier" method="post" action="espace-pro.html?vue=compte#relier" autocomplete="off">
      <input type="hidden" name="jeton" value="<?= $izrJeton ?>">
      <input type="hidden" name="action" value="relier_commandement">
      <h2>Centre de commandement</h2>
<?php if ($izrErreurCommandement !== '') : ?>
      <p class="pro-alerte" role="alert"><?= izr_h($izrErreurCommandement) ?></p>
<?php elseif ($izrRelie) : ?>
      <p class="pro-note"<?= ($_GET['relie'] ?? '') === '1' ? ' role="status"' : '' ?>><strong>L'onglet est relié.</strong> Pour en changer, collez une autre adresse privée.</p>
<?php else : ?>
      <p class="pro-note">L'onglet n'est pas encore relié. Collez l'adresse privée du centre de commandement.</p>
<?php endif; ?>
      <div class="pro-champ">
        <label for="adresse">Adresse privée</label>
        <input id="adresse" name="adresse" type="text" required maxlength="200" inputmode="url" autocapitalize="none" spellcheck="false" autocomplete="off">
      </div>
      <button class="btn btn-primary" type="submit"><?= $izrRelie ? 'Changer l\'adresse' : 'Relier l\'onglet' ?></button>
      <p class="pro-note">Cette adresse est gardée sur l'hébergement, hors du site, et ne se réaffiche pas ici.</p>
    </form>
  </div>
<?php elseif ($izrVue === 'comptes') : ?>
<?php izr_console_afficher($izrConsole, $izrJeton, $_GET); ?>
<?php elseif ($izrEstVendeur) : ?>
<?php izr_tb_vendeur($izrIdPartenaire, $izrPartenaire, $izrCompte); ?>
<?php else : ?>
  <div class="ps">
    <div><span class="kicker">Espace pro</span><h1>Bienvenue</h1><p class="lede"><?= izr_h($izrPartenaire['nom']) ?></p></div>
<?php if (!empty($izrCompte['valide'])) : ?>
    <p class="ps-note" role="status"><strong>Votre compte est validé</strong> depuis le <?= izr_date($izrCompte['valide']) ?>. <?= empty($izrCompte['envoye']) ? 'IzenRide vous enverra vos informations' : 'Vos informations vous ont été envoyées' ?> (accès, QR code, mode d'emploi) à l'adresse <?= izr_h($izrCompte['contact']['email'] ?? '') ?>.<?= empty($izrCompte['envoye']) ? '' : ' Pensez à vérifier vos courriers indésirables.' ?></p>
    <p class="lede">Contact : <?= izr_h(($izrCompte['contact']['nom'] ?? '') . (($izrCompte['contact']['telephone'] ?? '') !== '' ? ' · ' . $izrCompte['contact']['telephone'] : '')) ?>. Pour modifier ces coordonnées, écrivez à <a href="mailto:support@izenride.fr">support@izenride.fr</a>.</p>
<?php else : ?>
    <form class="pro-carte pro-validation" method="post" action="espace-pro.html">
      <input type="hidden" name="jeton" value="<?= $izrJeton ?>">
      <input type="hidden" name="action" value="valider">
      <h2>Validez votre compte</h2>
      <p class="pro-note">Confirmez vos coordonnées : vos informations (accès, QR code, mode d'emploi) vous seront envoyées aussitôt par e-mail.</p>
<?php if ($izrErreurValidation !== '') : ?>
      <p class="pro-alerte" role="alert"><?= izr_h($izrErreurValidation) ?></p>
<?php endif; ?>
      <div class="pro-champ">
        <label for="contact_nom">Nom de la personne à contacter</label>
        <input id="contact_nom" name="contact_nom" type="text" required maxlength="80" autocomplete="name" value="<?= izr_h((string) ($_POST['contact_nom'] ?? '')) ?>">
      </div>
      <div class="pro-champ">
        <label for="contact_email">Adresse e-mail</label>
        <input id="contact_email" name="contact_email" type="email" required maxlength="160" autocomplete="email" value="<?= izr_h((string) ($_POST['contact_email'] ?? '')) ?>">
      </div>
      <div class="pro-champ">
        <label for="contact_telephone">Téléphone (facultatif)</label>
        <input id="contact_telephone" name="contact_telephone" type="tel" maxlength="30" autocomplete="tel" value="<?= izr_h((string) ($_POST['contact_telephone'] ?? '')) ?>">
      </div>
      <label class="pro-case"><input type="checkbox" name="confirmation" value="oui" required> Je confirme que ces coordonnées sont celles de <?= izr_h($izrPartenaire['nom']) ?>.</label>
      <button class="btn btn-primary" type="submit">Je valide mon compte</button>
      <p class="pro-note">Ces coordonnées servent uniquement à la gestion de votre compte partenaire. Voir notre <a href="confidentialite.html">politique de confidentialité</a>.</p>
    </form>
<?php endif; ?>
  </div>
<?php if ($izrPartenaire['type'] === 'magasin') { izr_tb_magasin($izrIdPartenaire, $izrPartenaire, $_GET, $izrJeton, $izrErreurObjectif); } else { izr_tb_enseigne($izrIdPartenaire, $izrPartenaire, $_GET, $izrJeton, $izrErreurObjectif); } ?>
<?php endif; ?>
</main>

<footer>
  <div class="wrap">
    <div class="foot-row">
      <a class="brand" href="/"><img src="assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a>
      <p class="motto">Pensé pour la route.</p>
      <div class="foot-links" aria-label="Réseaux sociaux">
        <a href="https://www.instagram.com/izenride/" rel="noopener">Instagram</a>
        <a href="https://www.tiktok.com/@IZENRIDE" rel="noopener">TikTok</a>
        <a href="https://www.youtube.com/@IZENRIDE" rel="noopener">YouTube</a>
      </div>
    </div>
    <nav class="foot-links foot-discover" aria-label="Découvrir IzenRide">
      <span class="lbl">Découvrir</span>
      <a href="gps-moto-gratuit.html">GPS moto gratuit</a>
      <a href="communaute-moto.html">Communauté moto</a>
      <a href="sorties-moto.html">Sorties moto</a>
      <a href="securite-moto.html">Sécurité à moto</a>
      <a href="balades-moto-provence.html">Balades moto en Provence</a>
      <a href="espace-pro.html">Espace pro</a>
      <a href="espace-vendeurs.html">Espace vendeurs</a>
    </nav>
    <nav class="foot-links" aria-label="Informations légales">
      <a href="cgu.html">CGU</a>
      <a href="cgv.html">CGV</a>
      <a href="mentions-legales.html">Mentions légales</a>
      <a href="confidentialite.html">Confidentialité</a>
      <a href="suppression-compte.html">Supprimer mon compte</a>
      <a href="support.html">Aide</a>
      <a href="mailto:support@izenride.fr">support@izenride.fr</a>
    </nav>
    <p>© 2026 IZEN RIDE SAS, 4 rue Massilie, 13420 Gémenos. RCS Marseille 981 848 922.</p>
  </div>
</footer>
</body>
</html>
