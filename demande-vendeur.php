<?php
/**
 * Espace vendeurs — réception d'une demande d'agrément (marketplace IzenRide).
 *
 * Le formulaire de espace-vendeurs.html poste ici. La demande est vérifiée puis envoyée par e-mail
 * à l'équipe IzenRide ; RIEN n'est conservé sur le site (pas de base, pas de fichier), hormis un
 * compteur anti-abus éphémère par adresse IP hachée (même procédé que l'Espace pro), supprimé une
 * heure après la dernière demande.
 *
 * Succès : redirection 303 vers espace-vendeurs-merci.html.
 * Erreur : page courte qui liste ce qu'il faut corriger.
 */
declare(strict_types=1);

const IZR_VD_DESTINATAIRE = 'support@izenride.fr, direction@izenride.com'; // le support reçoit, la direction garde une copie
const IZR_VD_CONTACT = 'support@izenride.fr'; // l'adresse montrée au public
/* Expéditeur sur izenride.fr, le domaine rattaché à l'hébergement : le relais d'OVH refuse tout autre domaine
   (« 550 5.7.1 Rejected by policy: From header domain does not align with authenticated domain », mesuré le
   2026-12-10 avec support@izenride.com). Les réponses partent vers le demandeur (Reply-To). */
const IZR_VD_EXPEDITEUR = 'IzenRide <site@izenride.fr>';
const IZR_VD_ESSAIS_MAX = 5;      // demandes acceptées par adresse IP…
const IZR_VD_FENETRE = 3600;      // …par heure

const IZR_VD_ACTIVITES = [
    'marque' => 'Marque ou fabricant',
    'magasin' => 'Magasin ou concession',
    'atelier' => 'Atelier',
    'autre' => 'Autre',
];
const IZR_VD_CATEGORIES = [
    'casques' => 'Casques', 'vestes' => 'Vestes', 'gants' => 'Gants', 'bottes' => 'Bottes',
    'accessoires' => 'Accessoires', 'pieces' => 'Pièces', 'services' => 'Services',
];

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /espace-vendeurs.html#demande', true, 303);
    exit;
}

/** Champ texte nettoyé : sans caractère de contrôle (retours à la ligne gardés si $lignes), tronqué. */
function izr_vd_champ(string $cle, int $max, bool $lignes = false): string
{
    $v = $_POST[$cle] ?? '';
    if (!is_string($v)) {
        return '';
    }
    $v = str_replace("\r\n", "\n", $v);
    $v = preg_replace($lignes ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $v) ?? '';
    return trim(mb_substr($v, 0, $max));
}

function izr_vd_page(string $titre, string $corps, int $code): void
{
    http_response_code($code);
    $t = htmlspecialchars($titre, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $t . ' | IzenRide</title>'
        . '<link rel="stylesheet" href="assets/css/fonts.css?v=20261020"><link rel="stylesheet" href="assets/css/site.css?v=20270102b">'
        . '<link rel="stylesheet" href="assets/css/page.css?v=20270102b"></head><body class="page">'
        . '<header class="top solid"><div class="wrap"><a class="brand" href="/" aria-label="IzenRide, accueil">'
        . '<img src="assets/img/logo.png" alt="" width="36" height="36"><span>Izen<b>Ride</b></span></a></div></header>'
        . '<main id="contenu" class="wrap" style="padding-block:8.75rem 5.625rem"><div class="prose"><h1 style="font-size:clamp(2rem,4vw,3rem);margin:0 0 1.125rem">'
        . $t . '</h1>' . $corps . '</div></main></body></html>';
    exit;
}

/* Pot de miel : un robot remplit ce champ caché ; on lui répond comme à un humain, sans rien envoyer. */
if (izr_vd_champ('site_web_bis', 200) !== '') {
    header('Location: /espace-vendeurs-merci.html', true, 303);
    exit;
}

/* Anti-abus : au plus IZR_VD_ESSAIS_MAX demandes par heure et par adresse IP (hachée, jamais écrite en clair).
   Les compteurs dont la dernière demande date de plus d'une heure sont supprimés à chaque passage. */
foreach (glob(sys_get_temp_dir() . '/izr-vendeur-*.json') ?: [] as $vieux) {
    if (time() - (int) @filemtime($vieux) > IZR_VD_FENETRE) {
        @unlink($vieux);
    }
}
$fichier =sys_get_temp_dir() . '/izr-vendeur-' . hash('sha256', 'izr-vd|' . ($_SERVER['REMOTE_ADDR'] ?? 'inconnu')) . '.json';
$essais = ['n' => 0, 't' => time()];
$brut = @file_get_contents($fichier);
$d = is_string($brut) ? json_decode($brut, true) : null;
if (is_array($d) && isset($d['n'], $d['t']) && (time() - (int) $d['t']) <= IZR_VD_FENETRE) {
    $essais = ['n' => (int) $d['n'], 't' => (int) $d['t']];
}
if ($essais['n'] >= IZR_VD_ESSAIS_MAX) {
    izr_vd_page('Trop de demandes', '<p>Plusieurs demandes ont déjà été envoyées depuis cette connexion. Réessayez dans une heure, '
        . 'ou écrivez-nous à <a href="mailto:' . IZR_VD_CONTACT . '">' . IZR_VD_CONTACT . '</a>.</p>', 429);
}

/* Lecture et contrôle des champs */
$raison = izr_vd_champ('raison_sociale', 120);
$siren = preg_replace('/\s+/', '', izr_vd_champ('siren', 30)) ?? '';
$activite = izr_vd_champ('activite', 20);
$site = izr_vd_champ('site', 200);
$contact = izr_vd_champ('contact', 100);
$email = izr_vd_champ('email', 160);
$tel = izr_vd_champ('telephone', 30);
$message = izr_vd_champ('message', 2000, true);
$categories = [];
foreach ((array) ($_POST['categories'] ?? []) as $c) {
    if (is_string($c) && isset(IZR_VD_CATEGORIES[$c])) {
        $categories[$c] = IZR_VD_CATEGORIES[$c];
    }
}

$erreurs = [];
if (mb_strlen($raison) < 2) { $erreurs[] = 'Indiquez la raison sociale de votre entreprise.'; }
if (!preg_match('/^(\d{9}|\d{14})$/', $siren)) { $erreurs[] = 'Le numéro SIREN compte 9 chiffres, le SIRET 14.'; }
if (!isset(IZR_VD_ACTIVITES[$activite])) { $erreurs[] = 'Choisissez votre type d\'activité.'; }
if ($site !== '' && !preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $site)) { $erreurs[] = 'L\'adresse du site web doit commencer par https://.'; }
if (mb_strlen($contact) < 2) { $erreurs[] = 'Indiquez le nom de la personne à contacter.'; }
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n,;<>]/', $email)) { $erreurs[] = 'L\'adresse e-mail n\'est pas valide.'; }
if ($tel !== '' && !preg_match('/^[0-9 +().-]{6,30}$/', $tel)) { $erreurs[] = 'Le numéro de téléphone n\'est pas valide.'; }
if (mb_strlen($message) < 20) { $erreurs[] = 'Présentez vos produits en quelques lignes (20 caractères au moins).'; }
if (($_POST['accord'] ?? '') !== 'oui') { $erreurs[] = 'Cochez la case qui autorise IzenRide à utiliser ces informations pour étudier votre demande.'; }

if ($erreurs) {
    $liste = '';
    foreach ($erreurs as $e) {
        $liste .= '<li>' . htmlspecialchars($e, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    izr_vd_page('Demande incomplète', '<p>Votre demande n\'a pas été envoyée. Corrigez ces points :</p><ul>' . $liste . '</ul>'
        . '<p style="margin-top:1.125rem">Le bouton Retour de votre navigateur vous ramène au formulaire avec vos réponses.</p>'
        . '<p><a class="more" href="/espace-vendeurs.html#demande">Revenir au formulaire</a></p>', 422);
}

/* Envoi */
$texte = "Nouvelle demande d'agrément pour la marketplace IzenRide\n"
    . "(envoyée depuis https://izenride.fr/espace-vendeurs.html)\n\n"
    . "Raison sociale : $raison\n"
    . "SIREN / SIRET : $siren\n"
    . 'Activité : ' . IZR_VD_ACTIVITES[$activite] . "\n"
    . 'Catégories : ' . ($categories ? implode(', ', $categories) : 'non précisées') . "\n"
    . 'Site web : ' . ($site !== '' ? $site : 'non précisé') . "\n\n"
    . "Contact : $contact\n"
    . "E-mail : $email\n"
    . 'Téléphone : ' . ($tel !== '' ? $tel : 'non précisé') . "\n\n"
    . "Présentation :\n$message\n\n"
    . 'Reçue le ' . (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('d/m/Y à H:i') . " (heure de Paris).\n"
    . "Répondre à ce message écrit directement à la personne qui a fait la demande.\n";

$objet = 'Demande d\'agrément vendeur : ' . $raison;
$entetes = 'From: ' . IZR_VD_EXPEDITEUR . "\r\n"
    . 'Reply-To: ' . $email . "\r\n"
    . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
$ok = @mail(IZR_VD_DESTINATAIRE, mb_encode_mimeheader($objet, 'UTF-8', 'B', "\r\n"), chunk_split(base64_encode($texte)), $entetes);

if (!$ok) {
    izr_vd_page('Envoi impossible', '<p>Votre demande n\'a pas pu être envoyée. Réessayez dans un instant, ou écrivez-nous à '
        . '<a href="mailto:' . IZR_VD_CONTACT . '">' . IZR_VD_CONTACT . '</a>.</p>', 503);
}

$essais['n']++;
@file_put_contents($fichier, json_encode($essais), LOCK_EX);
header('Location: /espace-vendeurs-merci.html', true, 303);
exit;
