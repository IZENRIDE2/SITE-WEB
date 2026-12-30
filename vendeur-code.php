<?php
/**
 * Fin de formation : crée le code vendeur d'un vendeur en magasin et le lui envoie par e-mail.
 *
 * Appelé par le site de formation au moment où un vendeur valide sa formation. Il n'y a rien à voir ici pour un
 * navigateur : POST uniquement, corps JSON {"magasin": "maxxess-nice", "prenom": "…", "nom": "…", "email": "…"},
 * signé par l'en-tête « X-Izr-Signature: t=<horodatage>,v1=<HMAC-SHA256 de "t.corps"> » avec la clé partagée.
 *
 * La clé vit hors du dépôt (public) : variable d'environnement IZR_FORMATION_CLE, ou fichier
 * /espace-pro-formation.php au-dessus du dossier du site, qui rend ['cle' => '…'] (32 caractères au moins).
 * Sans clé, la page répond 503 : rien n'est créé.
 *
 * Appeler deux fois pour le même vendeur (même adresse e-mail, même magasin) rend le même code.
 */
declare(strict_types=1);

define('IZR_PRO', true);
require __DIR__ . '/espace-pro-lib.php';
require_once __DIR__ . '/espace-pro-conseillers.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$repondre = function (int $code, array $corps): void {
    http_response_code($code);
    echo json_encode($corps, JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    exit;
}

$cle = (string) (getenv('IZR_FORMATION_CLE') ?: '');
if ($cle === '') {
    $fichier = dirname(__DIR__) . '/espace-pro-formation.php';
    $d = is_file($fichier) ? (include $fichier) : null;
    $cle = is_array($d) ? (string) ($d['cle'] ?? '') : '';
}
if (strlen($cle) < 32) {
    $repondre(503, ['ok' => false, 'erreur' => 'non configuré']);
}

$corps = (string) file_get_contents('php://input', false, null, 0, 4096);
$entete = (string) ($_SERVER['HTTP_X_IZR_SIGNATURE'] ?? '');
$t = preg_match('/(?:^|,)t=(\d{1,12})(?:,|$)/', $entete, $m) === 1 ? (int) $m[1] : 0;
$v1 = preg_match('/(?:^|,)v1=([0-9a-f]{64})(?:,|$)/', $entete, $m) === 1 ? $m[1] : '';
if ($t === 0 || $v1 === '' || abs(time() - $t) > 300 || !hash_equals(hash_hmac('sha256', $t . '.' . $corps, $cle), $v1)) {
    $repondre(400, ['ok' => false, 'erreur' => 'signature refusée']);
}

$d = json_decode($corps, true);
if (!is_array($d)) {
    $repondre(400, ['ok' => false, 'erreur' => 'corps illisible']);
}
// Le formulaire de la formation demande le magasin, le prénom, le nom et l'adresse e-mail du vendeur.
[$code, $erreur] = izr_conseiller_creer(strtolower(trim((string) ($d['magasin'] ?? ''))), trim((string) ($d['prenom'] ?? '') . ' ' . (string) ($d['nom'] ?? '')), (string) ($d['email'] ?? ''), 'formation');
if ($erreur !== '') {
    $repondre(422, ['ok' => false, 'erreur' => $erreur]);
}
$envoye = izr_conseiller_envoyer_code($code);
if (!$envoye) {
    izr_alerte('code-vendeur-non-envoye', 'Un code vendeur a été créé en fin de formation, mais l\'e-mail au vendeur n\'est pas parti. Renvoyez-le depuis l\'espace pro, bloc « Vendeurs en magasin ».');
}
$repondre(200, ['ok' => true, 'code' => $code, 'courriel_envoye' => $envoye]);
